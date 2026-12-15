<?php
declare(strict_types=1);

use AgeCMS\{Audit, Config, Database, Http, TelegramProxies};

require_once __DIR__ . '/support/HttpCase.php';

/** The proxies for Telegram: what is accepted, the order of use, the fallback and the section of «Система». */
final class TelegramProxiesTest extends HttpCase
{
    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    public function testAddressesAreNormalized(): void
    {
        foreach ([
            'proxy.example:1080' => 'socks5h://proxy.example:1080',
            '10.0.0.5:1080' => 'socks5h://10.0.0.5:1080',
            'SOCKS5://Proxy.Example:1080/' => 'socks5://proxy.example:1080',
            'http://user:pw@proxy.example:3128' => 'http://user:pw@proxy.example:3128',
            'proxy.example:1080:user:p:w@1' => 'socks5h://user:p%3Aw%401@proxy.example:1080',
            'socks5h://user:p%40ss@proxy.example:1080' => 'socks5h://user:p%40ss@proxy.example:1080',
            'socks5h://user:p@ss@proxy.example:1080' => 'socks5h://user:p%40ss@proxy.example:1080',
            'socks5h://[2001:db8::1]:1080' => 'socks5h://[2001:db8::1]:1080',
        ] as $in => $out) {
            $this->assertSame($out, TelegramProxies::normalize((string)$in), (string)$in);
        }
        foreach (['proxy.example', 'proxy.example:0', 'proxy.example:70000', 'ftp://proxy.example:21', 'file:///etc/passwd', 'socks5h://:pw@proxy.example:1080', "proxy.example:1080\r\nX: 1", 'bad_host!:1080', 'socks5h://[::zz]:1'] as $bad) {
            $this->assertSame(null, TelegramProxies::normalize($bad), $bad);
        }
        $this->assertSame('socks5h://proxy.example:1080', TelegramProxies::label('socks5h://user:p%40ss@proxy.example:1080'));
    }

    public function testOnlyTelegramGoesThroughTheListInOrder(): void
    {
        $this->freshSite();
        $this->assertSame([], TelegramProxies::forHost('api.telegram.org'), 'direct until a proxy is set');
        TelegramProxies::add("a.example:1080\nb.example:1080:user:secret-pw");
        TelegramProxies::add('http://c.example:3128');
        $this->assertSame(['socks5h://a.example:1080', 'socks5h://user:secret-pw@b.example:1080', 'http://c.example:3128'], TelegramProxies::forHost('API.telegram.org'));
        foreach (['telegram.org', 'api.telegram.org.example.com', 'example.com'] as $other) {
            $this->assertSame([], TelegramProxies::forHost($other), $other);
        }
        TelegramProxies::raise(TelegramProxies::id('http://c.example:3128'));
        $this->assertSame('http://c.example:3128', TelegramProxies::all()[1]);
        $this->assertSame('socks5h://b.example:1080', TelegramProxies::remove(TelegramProxies::id('socks5h://user:secret-pw@b.example:1080')));
        $this->assertSame(['socks5h://a.example:1080', 'http://c.example:3128'], TelegramProxies::all());
        $this->assertThrows(\AgeCMS\AgeCMSException::class, fn() => TelegramProxies::add('a.example:1080'), 'уже есть');
        $this->assertThrows(\AgeCMS\AgeCMSException::class, fn() => TelegramProxies::add("d.example:1080\nnot a proxy"), 'Не принято');
        $this->assertSame(2, count(TelegramProxies::all()), 'a list with a mistake adds nothing');
    }

    public function testDeadProxyIsReportedAsNotSent(): void
    {
        $this->freshSite();
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $attempt = new ReflectionMethod(Http::class, 'attempt');
        $target = ['host' => 'api.telegram.org', 'port' => 443, 'ip' => '149.154.167.220', 'url' => 'https://api.telegram.org/'];
        foreach (['socks5h', 'http'] as $scheme) {
            $r = $attempt->invoke(null, $target, 'POST', '{}', [], 3, 1000, false, "{$scheme}://user:secret-pw@127.0.0.1:{$port}");
            $this->assertSame(false, $r['ok'], $scheme);
            $this->assertSame(false, $r['sent'], $scheme . ': the next proxy may be tried');
            $this->assertNotContains('secret-pw', $r['error']);
        }
    }

    public function testAdminSection(): void
    {
        $this->boot();
        $this->http('POST', '/admin/index.php', http_build_query(['action' => 'login', 'username' => 'admin', 'password' => 'Passw0rd-test-1']), self::FORM, true);
        $page = $this->http('GET', '/admin/?s=system', null, [], true)['body'];
        $this->assertContains('Прокси для Telegram', $page);
        preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
        $post = fn(array $data): string => $this->http('POST', '/admin/?s=system', http_build_query($data + ['csrf' => $m[1]]), self::FORM, true)['body'];

        $page = $post(['action' => 'tg_proxy_add', 'proxies' => "a.example:1080\r\nb.example:1080:user:secret-pw\r\n"]);
        $this->assertContains('Добавлено прокси: 2', $page);
        $this->assertContains('socks5h://b.example:1080', $page);
        $this->assertNotContains('secret-pw', $page, 'the password is not shown');
        $id = TelegramProxies::id('socks5h://user:secret-pw@b.example:1080');
        $this->assertContains($id, $page);
        $this->assertNotContains('secret-pw', $post(['action' => 'tg_proxy_add', 'proxies' => 'b.example:x:user:secret-pw']), 'nor in the error');

        // The check reaches the rows of the list: a proxy on a closed port of this machine does not answer.
        $post(['action' => 'tg_proxy_add', 'proxies' => 'http://127.0.0.1:1']);
        $checked = $post(['action' => 'tg_proxy_check']);
        $this->assertSame(3, substr_count($checked, 'не отвечает'), 'every row shows its result');
        $post(['action' => 'tg_proxy_delete', 'id' => TelegramProxies::id('http://127.0.0.1:1')]);

        $post(['action' => 'tg_proxy_up', 'id' => $id]);
        Config::reset();
        $this->assertSame('socks5h://user:secret-pw@b.example:1080', TelegramProxies::all()[0]);
        $post(['action' => 'tg_proxy_delete', 'id' => $id]);
        $post(['action' => 'tg_proxy_delete', 'id' => TelegramProxies::id('socks5h://a.example:1080'), 'csrf' => 'wrong']);
        Config::reset();
        $this->assertSame(['socks5h://a.example:1080'], TelegramProxies::all(), 'deleted one, a wrong token deletes nothing');
        $audit = json_encode(Database::rows('SELECT action_desc FROM revisions'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertContains('удалён socks5h://b.example:1080', $audit);
        $this->assertNotContains('secret-pw', $audit);
    }
}
