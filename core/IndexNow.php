<?php
declare(strict_types=1);

namespace AgeCMS;

use Throwable;

/**
 * IndexNow (https://www.indexnow.org): tells search engines that an address appeared, changed or is gone, so they come at once and
 * not "some day". One request reaches every engine of the protocol: Yandex, Bing, Naver, Seznam, Yep. Google is not one of them.
 *
 * A save only writes the address to data/queue/ping; the request goes out after the response (Background), all waiting addresses
 * together. While an engine does not answer, the addresses wait and are sent later, with growing pauses. What happened last is in
 * data/queue/ping/state/indexnow.json, the admin shows it in «Система».
 */
final class IndexNow
{
    /** The first that answers is enough: the engines pass addresses on to each other. The second is for servers that cannot reach the first. */
    private const ENDPOINTS = ['https://api.indexnow.org/indexnow', 'https://yandex.com/indexnow'];
    private const BATCH = 1000;
    /** Seconds to wait after the first, second... failure in a row. */
    private const PAUSES = [300, 900, 3600, 21600, 86400];
    /** An address nobody took for this long is dropped: by then the engines have come by themselves. */
    private const KEEP = 7 * 86400;
    private const ALL_EVERY = 600;

    public static function enabled(): bool
    {
        return (bool)Config::get('indexnow', true) && self::key() !== '' && self::reachable();
    }

    /** A search engine can open this site: https and a real domain. */
    public static function reachable(): bool
    {
        $site = Seo::siteUrl();
        $host = strtolower((string)parse_url($site, PHP_URL_HOST));
        return str_starts_with($site, 'https://')
            && str_contains($host, '.')
            && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false
            && preg_match('/\.(localhost|test|local|internal|example|invalid)$/', $host) !== 1;
    }

    public static function key(): string
    {
        return (string)Config::get('indexnow_key', '');
    }

    /** Address of the file that proves the site is ours; Router serves it, there is no file on the disk. */
    public static function keyUrl(): string
    {
        return Seo::siteUrl() . '/' . self::key() . '.txt';
    }

    public static function switch(bool $on): void
    {
        if ($on && self::key() === '') {
            Config::set('indexnow_key', bin2hex(random_bytes(16)));
        }
        Config::set('indexnow', $on);
        if (!$on) {
            array_map(static fn(string $f): bool => @unlink($f), self::files());
        }
        self::remember(['retry_at' => 0, 'fails' => 0]);
    }

    /** Remembers an address of this site for the next request. The same address waiting twice is sent once. */
    public static function queue(string $url): void
    {
        if (!self::enabled() || !str_starts_with($url, Seo::siteUrl() . '/')) {
            return;
        }
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        @file_put_contents($dir . '/' . sha1($url) . '.json', json_encode(['url' => $url, 'at' => microtime(true)], JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    public static function waiting(): int
    {
        return count(self::files());
    }

    /** There is something to send and the pause after a failure is over. */
    public static function due(): bool
    {
        return self::files() !== [] && (int)self::state()['retry_at'] <= time();
    }

    /**
     * Sends what waits.
     *
     * @param (callable(string,array<string,mixed>):(array{status:int,body:string}|null))|null $post for tests
     * @return int addresses the search engines took
     */
    public static function flush(?callable $post = null, ?int $now = null): int
    {
        $now ??= time();
        if (self::files() === []) {
            return 0;
        }
        if (!self::enabled()) {
            array_map(static fn(string $f): bool => @unlink($f), self::files());
            return 0;
        }
        $lock = @fopen(self::dir() . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return 0;
        }
        try {
            if ((int)self::state()['retry_at'] > $now) {
                return 0;
            }
            // One request in the life of a visit, the rest with the next one; a very large site is told in a few visits.
            [$urls, $taken] = self::take($now);
            if ($urls === []) {
                return 0;
            }
            $result = self::post($urls, $post ?? static fn(string $to, array $body): ?array => Http::postJson($to, $body));
            $ok = in_array($result['status'], [200, 202], true);
            // 400 and 422: the list itself is refused, the same list will be refused again.
            $refused = in_array($result['status'], [400, 422], true);
            if ($ok || $refused) {
                foreach ($taken as $file => $content) {
                    // A page saved again while the request was on its way has a newer file: it stays for the next one.
                    if (@file_get_contents($file) === $content) {
                        @unlink($file);
                    }
                }
            }
            $sent = $ok ? count($urls) : 0;
            $state = self::state();
            $fails = $ok || $refused ? 0 : (int)$state['fails'] + 1;
            $entry = ['at' => $now, 'status' => $result['status'], 'count' => count($urls), 'via' => $result['via'], 'urls' => array_slice($urls, 0, 5)];
            self::remember([
                'fails' => $fails,
                'retry_at' => $fails === 0 ? 0 : $now + self::PAUSES[min($fails, count(self::PAUSES)) - 1],
                'total' => (int)$state['total'] + $sent,
                'last' => $entry,
                'ok_at' => $ok ? $now : $state['ok_at'],
                'log' => array_slice([$entry, ...$state['log']], 0, 10),
            ]);
            if (!$ok) {
                Logger::log('warning', 'indexnow.failed', ['status' => $result['status'], 'urls' => count($urls), 'kept' => !$refused]);
            }
            return $sent;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Queues every address of the sitemap: after the site moved to its domain, or when IndexNow is switched on for an old site.
     *
     * @return int addresses queued
     */
    public static function queueAll(?int $now = null): int
    {
        $now ??= time();
        if (!self::enabled()) {
            throw new AgeCMSException(self::reachable() ? 'IndexNow выключен' : 'Поисковики не откроют этот адрес: нужен сайт на домене и по https');
        }
        $wait = (int)self::state()['all_at'] + self::ALL_EVERY - $now;
        if ($wait > 0) {
            throw new AgeCMSException('Весь сайт уже отправлен недавно. Повторить можно через ' . max(1, (int)ceil($wait / 60)) . ' мин: частые повторы поисковики считают спамом');
        }
        $urls = [];
        foreach (Database::rows('SELECT slug FROM pages WHERE is_published = 1 AND is_noindex = 0 ORDER BY sort_order, slug') as $row) {
            $urls[Seo::url((string)$row['slug'])] = true;
        }
        foreach (ModuleSitemap::entries() as $entry) {
            $urls[$entry['loc']] = true;
        }
        $urls = array_slice(array_keys($urls), 0, 10000);
        array_map(self::queue(...), $urls);
        self::remember(['all_at' => $now, 'retry_at' => 0]);
        return count($urls);
    }

    /** Asks the site for its own key file the way a search engine will. Returns '' when all is well, else what is wrong. */
    public static function checkKey(): string
    {
        $r = Http::get(self::keyUrl(), 8, 4096);
        return match (true) {
            $r === null => 'файл ключа не открылся: сайт не ответил самому себе',
            $r['status'] !== 200 => 'файл ключа отвечает кодом ' . $r['status'] . ' вместо 200',
            trim($r['body']) !== self::key() => 'по адресу файла ключа отдаётся другой текст: проверьте, что веб-сервер передаёт его в index.php',
            default => '',
        };
    }

    /** What the answer means, for a person. */
    public static function explain(int $status): string
    {
        return match (true) {
            $status === 200 => 'принято',
            $status === 202 => 'принято, ключ проверяется',
            $status === 0 => 'нет ответа',
            $status === 403 => 'ключ не подтверждён: файл ключа не открылся у поисковика',
            $status === 400, $status === 422 => 'список адресов не принят',
            $status === 429 => 'слишком часто, повторим позже',
            default => 'ошибка на стороне поисковика, код ' . $status,
        };
    }

    /** @return array{fails:int,retry_at:int,total:int,ok_at:int,all_at:int,last:?array<string,mixed>,log:list<array<string,mixed>>} */
    public static function state(): array
    {
        $saved = json_decode((string)@file_get_contents(self::stateFile()), true);
        $state = array_replace(['fails' => 0, 'retry_at' => 0, 'total' => 0, 'ok_at' => 0, 'all_at' => 0, 'last' => null, 'log' => []], is_array($saved) ? $saved : []);
        $state['log'] = is_array($state['log']) ? array_values($state['log']) : [];
        return $state;
    }

    /**
     * @param list<string> $urls
     * @return array{status:int,via:string} status 0: nobody answered
     */
    private static function post(array $urls, callable $post): array
    {
        $body = ['host' => (string)parse_url(Seo::siteUrl(), PHP_URL_HOST), 'key' => self::key(), 'keyLocation' => self::keyUrl(), 'urlList' => $urls];
        $answer = ['status' => 0, 'via' => ''];
        foreach (self::ENDPOINTS as $endpoint) {
            $r = null;
            try {
                $r = $post($endpoint, $body);
            } catch (Throwable $e) {
                Logger::log('warning', 'indexnow.error', ['error' => $e->getMessage()]);
            }
            if ($r !== null) {
                $answer = ['status' => (int)$r['status'], 'via' => (string)parse_url($endpoint, PHP_URL_HOST)];
                if ($answer['status'] < 500) {
                    return $answer;
                }
            }
        }
        return $answer;
    }

    /** @return array{0:list<string>,1:array<string,string>} addresses and the files they came from (name => content) */
    private static function take(int $now): array
    {
        $urls = [];
        $taken = [];
        foreach (array_slice(self::files(), 0, self::BATCH) as $file) {
            $content = (string)@file_get_contents($file);
            $data = json_decode($content, true);
            $url = is_array($data) ? (string)($data['url'] ?? '') : '';
            // The domain may have changed since: the key proves only the present one.
            if (!str_starts_with($url, Seo::siteUrl() . '/') || (int)($data['at'] ?? $now) < $now - self::KEEP) {
                @unlink($file);
                continue;
            }
            $urls[$url] = true;
            $taken[$file] = $content;
        }
        return [array_map(strval(...), array_keys($urls)), $taken];
    }

    /** @param array<string,mixed> $change */
    private static function remember(array $change): void
    {
        $file = self::stateFile();
        if (is_dir(dirname($file)) || @mkdir(dirname($file), 0700, true)) {
            $tmp = $file . '.' . bin2hex(random_bytes(3)) . '.tmp';
            if (@file_put_contents($tmp, json_encode(array_replace(self::state(), $change), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
                @rename($tmp, $file);
            }
        }
    }

    /** @return list<string> */
    private static function files(): array
    {
        return glob(self::dir() . '/*.json') ?: [];
    }

    private static function dir(): string
    {
        return Queue::dir() . '/ping';
    }

    /** Not in data/queue itself: every *.json there is a job. */
    private static function stateFile(): string
    {
        return self::dir() . '/state/indexnow.json';
    }
}
