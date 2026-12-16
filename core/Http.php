<?php
declare(strict_types=1);

namespace AgeCMS;

/** Request helpers and an outbound HTTP client that refuses to talk to private networks (SSRF guard). */
final class Http
{
    public static function clientIp(): string
    {
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $proxies = (array)Config::get('trusted_proxies', []);
        if ($proxies !== [] && in_array($remote, $proxies, true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $first = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }
        return $remote;
    }

    public static function bearer(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+([A-Za-z0-9_\-\.~+\/=]{20,200})$/', (string)$header, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /** @param array<string,mixed>|list<mixed> $data */
    public static function json(array $data, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }

    /** Sends the response to the client and keeps running (for pings and logging). */
    public static function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip = substr($ip, 7);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            // CGNAT 100.64.0.0/10 and benchmarking 198.18.0.0/15 are not covered by the PHP flags.
            if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xFFFE0000) === 0xC6120000) {
                return false;
            }
        }
        return true;
    }

    /** Returns a public IP for the host (an IP literal is checked as is), or null. */
    public static function resolvePublic(string $host): ?string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host) ? $host : null;
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A) ?: [] as $r) {
            $ips[] = $r['ip'];
        }
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ipv6'];
        }
        if ($ips === []) {
            return null;
        }
        // Every address must be public, otherwise a mixed answer could be used to reach an internal host.
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }
        return $ips[0];
    }

    /** @return array{host:string,port:int,ip:string,url:string}|null */
    public static function guard(string $url, bool $allowHttp = false): ?array
    {
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'https' && !($allowHttp && $scheme === 'http')) {
            return null;
        }
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) {
            return null;
        }
        $ip = self::resolvePublic($p['host']);
        return $ip === null ? null : ['host' => trim($p['host'], '[]'), 'port' => $port, 'ip' => $ip, 'url' => $url];
    }

    /**
     * @param array<string,mixed> $body
     * @param list<string> $headers
     * @return array{status:int,body:string}|null null when the URL is refused or the request failed
     */
    public static function postJson(string $url, array $body, array $headers = [], int $timeout = 3): ?array
    {
        return self::request($url, 'POST', json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), array_merge(['Content-Type: application/json'], $headers), $timeout, 1048576);
    }

    /**
     * @param array<string,mixed> $fields may contain CURLFile values
     * @return array{status:int,body:string}|null
     */
    public static function postForm(string $url, array $fields, int $timeout = 30): ?array
    {
        return self::request($url, 'POST', $fields, [], $timeout, 1048576);
    }

    /**
     * GET of a public address. $allowHttp also lets plain http through (pictures of an old site), $redirects is how many
     * redirects to follow; every hop is checked by guard() again, so a redirect cannot lead into the local network.
     *
     * @return array{status:int,body:string}|null
     */
    public static function get(string $url, int $timeout = 5, int $maxBytes = 10485760, bool $allowHttp = false, int $redirects = 0): ?array
    {
        for ($hop = 0; ; $hop++) {
            $response = self::request($url, 'GET', null, [], $timeout, $maxBytes, $allowHttp);
            $location = $response['location'] ?? '';
            if ($response === null || $hop >= $redirects || $location === '' || !in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                return $response === null ? null : ['status' => $response['status'], 'body' => $response['body']];
            }
            $url = self::resolve($url, $location);
        }
    }

    /**
     * A request to an API of another service: any method, your own headers (a key, a token), a ready body. https only, public
     * addresses only, no redirects. A compressed answer is unpacked ("Accept-Encoding: gzip" is always sent, some services insist).
     *
     *   Http::send('GET', 'https://api.example.com/v1/orders/5', ['Authorization: Bearer ' . $key]);
     *   Http::send('POST', $url, ['Content-Type: application/json', 'Authorization: Basic ' . $pair], json_encode($data), 10);
     *
     * @param list<string> $headers "Name: value", a line break in one refuses the request
     * @return array{status:int,body:string}|null null when the address is refused or there was no answer: then it is unknown
     *                                            whether the service did the work, so send the same idempotency key again
     */
    public static function send(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10, int $maxBytes = 10485760): ?array
    {
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) || preg_grep('/[\r\n\0]/', $headers) !== []) {
            Logger::log('warning', 'http.refused', ['host' => (string)parse_url($url, PHP_URL_HOST)]);
            return null;
        }
        $r = self::request($url, $method, $body, $headers, $timeout, $maxBytes, false, true);
        return $r === null ? null : ['status' => $r['status'], 'body' => $r['body']];
    }

    /** Absolute address of a Location header relative to the address that answered with it. */
    public static function resolve(string $base, string $location): string
    {
        if (preg_match('~^https?://~i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        $origin = strtolower((string)($p['scheme'] ?? 'https')) . '://' . (string)($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return strtolower((string)($p['scheme'] ?? 'https')) . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = (string)($p['path'] ?? '/');
        $dir = substr($dir, 0, (int)strrpos($dir, '/') + 1);
        return $origin . ($dir === '' ? '/' : $dir) . $location;
    }

    /**
     * Asks an address through one proxy and tells whether it answered: the check button of the admin.
     *
     * @return array{ok:bool,ms:int,error:string}
     */
    public static function probe(string $url, string $proxy, int $timeout = 8): array
    {
        $target = self::guard($url);
        if ($target === null || !function_exists('curl_init')) {
            return ['ok' => false, 'ms' => 0, 'error' => 'the address is refused or cURL is missing'];
        }
        $start = microtime(true);
        $r = self::attempt($target, 'GET', null, [], $timeout, 65536, false, $proxy);
        return ['ok' => $r['ok'] && $r['status'] > 0, 'ms' => (int)round((microtime(true) - $start) * 1000), 'error' => $r['error']];
    }

    /**
     * @param string|array<string,mixed>|null $payload
     * @param list<string> $headers
     * @return array{status:int,body:string,location:string}|null
     */
    private static function request(string $url, string $method, string|array|null $payload, array $headers, int $timeout, int $maxBytes, bool $allowHttp = false, bool $gzip = false): ?array
    {
        $target = self::guard($url, $allowHttp);
        if ($target === null || !function_exists('curl_init')) {
            Logger::log('warning', 'http.refused', ['host' => (string)parse_url($url, PHP_URL_HOST)]);
            return null;
        }
        foreach ([...TelegramProxies::forHost($target['host']), null] as $proxy) {
            $r = self::attempt($target, $method, $payload, $headers, $timeout, $maxBytes, $allowHttp, $proxy, $gzip);
            if ($r['ok']) {
                return ['status' => $r['status'], 'body' => $r['body'], 'location' => $r['location']];
            }
            if ($proxy !== null) {
                Logger::log('warning', 'http.proxy_failed', ['proxy' => TelegramProxies::label($proxy), 'error' => $r['error']]);
            }
            if ($r['sent']) {
                return null; // the request may have arrived: another try could deliver a message twice
            }
        }
        return null;
    }

    /**
     * One try, directly or through a proxy. "sent" is false while the connection was not ready, so nothing could arrive.
     *
     * @param array{host:string,port:int,ip:string,url:string} $target
     * @param string|array<string,mixed>|null $payload
     * @param list<string> $headers
     * @return array{ok:bool,sent:bool,error:string,status:int,body:string,location:string}
     */
    private static function attempt(array $target, string $method, string|array|null $payload, array $headers, int $timeout, int $maxBytes, bool $allowHttp, ?string $proxy, bool $gzip = false): array
    {
        $body = '';
        $location = '';
        $ch = curl_init($target['url']);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $proxy === null ? $timeout : max($timeout, 8),
            CURLOPT_CONNECTTIMEOUT => $proxy === null ? min(3, $timeout) : 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $allowHttp ? CURLPROTO_HTTPS | CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"],
            CURLOPT_USERAGENT => 'AgeCMS/1.0',
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        if ($gzip) {
            curl_setopt($ch, CURLOPT_ENCODING, 'gzip'); // $maxBytes counts unpacked bytes
        }
        if ($proxy !== null) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        $ok = curl_exec($ch) !== false;
        return [
            'ok' => $ok,
            'sent' => $ok || (float)curl_getinfo($ch, CURLINFO_APPCONNECT_TIME) > 0.0 || $allowHttp,
            'error' => $ok ? '' : curl_error($ch),
            'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => $body,
            'location' => $location,
        ];
    }
}
