<?php
declare(strict_types=1);

namespace AgeCMS;

/**
 * Proxies for requests to api.telegram.org: some hosters block it. The list lives in data/config.php,
 * secrets.telegram_proxies, in the order of use («Система», «Прокси для Telegram», or bin/config.php). Http takes the
 * first one that connects, the direct way is the last resort. Requests to every other host never use them.
 */
final class TelegramProxies
{
    public const KEY = 'secrets.telegram_proxies';
    public const HOST = 'api.telegram.org';
    public const MAX = 20;
    private const SCHEMES = ['socks5h', 'socks5', 'http', 'https'];

    /** @return list<string> addresses in the order of use, entries that cannot work are left out */
    public static function all(): array
    {
        return self::parse(Config::get(self::KEY, []))['proxies'];
    }

    /** @return list<string> proxies for a host: empty for everything except Telegram */
    public static function forHost(string $host): array
    {
        return strtolower($host) === self::HOST ? self::all() : [];
    }

    /**
     * A list, or text with one proxy per line (spaces and commas work too).
     *
     * @return array{proxies:list<string>,invalid:list<string>}
     */
    public static function parse(mixed $value): array
    {
        $items = is_array($value) ? $value : (preg_split('/[\s,]+/u', is_string($value) ? $value : '') ?: []);
        $out = ['proxies' => [], 'invalid' => []];
        foreach ($items as $item) {
            $item = is_string($item) ? trim($item) : '?';
            if ($item === '') {
                continue;
            }
            $proxy = self::normalize($item);
            if ($proxy === null) {
                $out['invalid'][] = $item;
            } elseif (!in_array($proxy, $out['proxies'], true)) {
                $out['proxies'][] = $proxy;
            }
        }
        return $out;
    }

    /**
     * socks5h://user:password@host:port, also socks5, http, https; without a scheme it is socks5h. The form of proxy
     * sellers host:port:user:password is understood too. Null when it is not a proxy address.
     */
    public static function normalize(string $value): ?string
    {
        if (strlen($value) > 500 || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            return null;
        }
        $scheme = 'socks5h';
        $plain = !str_contains($value, '://');
        if (preg_match('~^([a-z0-9]+)://(.*)$~i', $value, $m) === 1) {
            [$scheme, $value] = [strtolower($m[1]), $m[2]];
        }
        $value = $plain ? $value : rtrim($value, '/');
        $user = $pass = null;
        $at = strrpos($value, '@');
        // host:port:user:password as is, the password may hold @ and :
        if (($plain || $at === false) && preg_match('~^([^:@\[\]]+:\d+):([^:]+):(.+)$~', $value, $m) === 1) {
            [$value, $user, $pass] = [$m[1], $m[2], $m[3]];
        } elseif ($at !== false) {
            [$user, $pass] = array_pad(explode(':', substr($value, 0, $at), 2), 2, '');
            [$user, $pass] = [rawurldecode($user), rawurldecode($pass)];
            $value = substr($value, $at + 1);
        }
        if (!in_array($scheme, self::SCHEMES, true) || preg_match('~^(.+):(\d{1,5})$~', $value, $m) !== 1 || (int)$m[2] < 1 || (int)$m[2] > 65535 || $user === '') {
            return null;
        }
        $host = strtolower($m[1]);
        $isHost = preg_match('/^\[(.+)\]$/', $host, $v6) === 1
            ? filter_var($v6[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        if (!$isHost) {
            return null;
        }
        $auth = $user === null ? '' : rawurlencode($user) . ($pass === '' ? '' : ':' . rawurlencode((string)$pass)) . '@';
        return "{$scheme}://{$auth}{$host}:" . (int)$m[2];
    }

    /** The address without the login and password: for pages, logs and the audit. */
    public static function label(string $proxy): string
    {
        return (string)preg_replace('~^([a-z0-9]+://)(?:[^@]*@)?~i', '$1', $proxy);
    }

    /** Short id of an entry for the buttons of the admin page, does not give away the password. */
    public static function id(string $proxy): string
    {
        return substr(hash_hmac('sha256', $proxy, (string)Config::get('secret', '')), 0, 16);
    }

    /** @param list<string> $proxies */
    public static function save(array $proxies): void
    {
        if (count($proxies) > self::MAX) {
            throw new AgeCMSException('Прокси может быть не больше ' . self::MAX);
        }
        Config::set(self::KEY, array_values($proxies));
    }

    /** Adds the entries of the text to the end of the list. @return list<string> the added ones */
    public static function add(string $text): array
    {
        $parsed = self::parse($text);
        if ($parsed['invalid'] !== []) {
            // The entry may hold a password, so only its number is named.
            $n = count($parsed['invalid']);
            throw new AgeCMSException("Не принято записей: {$n}. Нужен адрес вида socks5h://логин:пароль@хост:порт или хост:порт:логин:пароль, по одному в строке");
        }
        $now = self::all();
        $new = array_values(array_diff($parsed['proxies'], $now));
        if ($new === []) {
            throw new AgeCMSException($parsed['proxies'] === [] ? 'Впишите адрес прокси' : 'Такой прокси уже есть в списке');
        }
        self::save(array_merge($now, $new));
        return $new;
    }

    public static function remove(string $id): string
    {
        $proxies = self::all();
        $at = self::position($proxies, $id);
        $label = self::label($proxies[$at]);
        unset($proxies[$at]);
        self::save(array_values($proxies));
        return $label;
    }

    /** Moves an entry one step up. */
    public static function raise(string $id): string
    {
        $proxies = self::all();
        $at = self::position($proxies, $id);
        if ($at > 0) {
            [$proxies[$at - 1], $proxies[$at]] = [$proxies[$at], $proxies[$at - 1]];
            self::save($proxies);
        }
        return self::label($proxies[max(0, $at - 1)]);
    }

    /** Asks Telegram through every proxy. @return array<string,array{ok:bool,ms:int,error:string}> by id */
    public static function check(): array
    {
        $out = [];
        foreach (self::all() as $proxy) {
            $out[self::id($proxy)] = Http::probe('https://' . self::HOST . '/', $proxy);
        }
        return $out;
    }

    /** @param list<string> $proxies */
    private static function position(array $proxies, string $id): int
    {
        foreach ($proxies as $i => $proxy) {
            if (hash_equals(self::id($proxy), $id)) {
                return $i;
            }
        }
        throw new AgeCMSException('Такого прокси в списке уже нет, обновите страницу');
    }
}
