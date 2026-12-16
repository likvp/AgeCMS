<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, Http, ModuleSettings};
use PDO;

/** Настройки модуля («Система», «Настройки» у модуля). */
final class Conf
{
    public static function str(string $key): string
    {
        return trim((string)ModuleSettings::get('shop_b2b', $key, ''));
    }

    public static function int(string $key): int
    {
        return (int)ModuleSettings::get('shop_b2b', $key, 0);
    }

    public static function on(string $key): bool
    {
        return ModuleSettings::get('shop_b2b', $key, false) === true;
    }

    /** Строки вида «слева = справа». @return list<array{0:string,1:string}> */
    public static function pairs(string $key): array
    {
        $out = [];
        foreach (explode("\n", self::str($key)) as $line) {
            if (trim($line) !== '') {
                [$left, $right] = array_pad(explode('=', $line, 2), 2, '');
                $out[] = [trim($left), trim($right)];
            }
        }
        return $out;
    }

    /**
     * Куда писать цену типа, который прислали 1С или МойСклад: '' розница, иначе группа цен, null не брать.
     * Без таблицы соответствия розницей считается тип с «рознич» в названии или единственный тип.
     */
    public static function priceGroup(string $type, int $typesTotal): ?string
    {
        $pairs = self::pairs('price_types');
        foreach ($pairs as [$name, $group]) {
            if (mb_strtolower($name) === mb_strtolower(trim($type))) {
                $group = mb_strtolower($group);
                return in_array($group, ['', 'розница', 'retail'], true) ? '' : (Catalog::groupValid($group) ? $group : null);
            }
        }
        return $pairs === [] && ($typesTotal === 1 || str_contains(mb_strtolower($type), 'рознич')) ? '' : null;
    }
}

/** Запросы к чужим API. В тестах $fake заменяет сеть. */
final class Net
{
    /** @var null|callable(string,string,list<string>,?string):?array{status:int,body:string} */
    public static $fake = null;

    /** @param list<string> $headers @return array{status:int,body:string} status 0: ответа нет */
    public static function send(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 8): array
    {
        $r = self::$fake !== null ? (self::$fake)($method, $url, $headers, $body) : Http::send($method, $url, $headers, $body, $timeout, 33554432);
        return $r ?? ['status' => 0, 'body' => ''];
    }

    /** @param list<string> $headers @param array<mixed>|null $data @return array{status:int,data:array<mixed>} */
    public static function json(string $method, string $url, array $headers = [], ?array $data = null, int $timeout = 8): array
    {
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $r = self::send($method, $url, $headers, $data === null ? null : (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $timeout);
        $json = json_decode($r['body'], true);
        return ['status' => $r['status'], 'data' => is_array($json) ? $json : []];
    }
}

/** Короткая память модуля: расчёты доставки, токены служб, место остановки обмена. */
final class State
{
    public static function get(string $key): mixed
    {
        $v = Database::value('SELECT value FROM mod_shop_b2b_state WHERE key = ? AND (expires_at = 0 OR expires_at > ?)', [$key, time()]);
        return is_string($v) ? json_decode($v, true) : null;
    }

    /** $ttl 0: без срока. */
    public static function set(string $key, mixed $value, int $ttl = 0): void
    {
        Database::write(static function (PDO $pdo) use ($key, $value, $ttl): void {
            $pdo->prepare('DELETE FROM mod_shop_b2b_state WHERE expires_at > 0 AND expires_at < ?')->execute([time()]);
            $pdo->prepare('INSERT OR REPLACE INTO mod_shop_b2b_state (key, value, expires_at) VALUES (?, ?, ?)')
                ->execute([$key, (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $ttl === 0 ? 0 : time() + $ttl]);
        });
    }

    public static function forget(string $key): void
    {
        Database::write(static fn(PDO $pdo) => $pdo->prepare('DELETE FROM mod_shop_b2b_state WHERE key = ?')->execute([$key]));
    }
}
