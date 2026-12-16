<?php
declare(strict_types=1);

use AgeCMS\{Auth, Config, Database, Security, SkillRegistry};
use AgeCMS\Modules\shop_b2b\{Catalog, Clients, Orders};

require_once dirname(__DIR__, 3) . '/tests/support/HttpCase.php';

/** Магазин так, как его видят покупатель, клиент, менеджер, 1С и агент: настоящие запросы к сайту. */
final class ShopHttpTest extends HttpCase
{
    protected array $optionalModules = ['shop_b2b'];
    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];
    private const KEY = 'test-exchange-key-0123456789-abcdefgh';

    /** @param array<string,mixed> $settings */
    private function shop(array $settings = [], bool $products = true): void
    {
        $this->boot();
        Config::set('module_settings.shop_b2b', $settings + ['api_key' => self::KEY, 'pay_cash' => true, 'delivery_own' => "Самовывоз = 0\nКурьер = 300; адрес"]);
        SkillRegistry::reset();
        $this->assertSame('ok', SkillRegistry::modules()['shop_b2b']['status'], (string)SkillRegistry::modules()['shop_b2b']['reason']);
        SkillRegistry::boot();
        if ($products) {
            Catalog::save([
                ['sku' => 'A-1', 'title' => 'Кабель <3 м>', 'category' => 'Кабели', 'price' => 1200, 'stock' => 5, 'prices' => ['opt' => 900.5], 'attrs' => ['Цвет' => '<b>']],
                ['sku' => 'A-2', 'title' => 'Розетка', 'category' => 'Розетки', 'price' => '350,50', 'stock' => 2],
            ]);
        }
    }

    private function client(string $email = 'opt@example.test', string $group = 'opt'): int
    {
        return Clients::create($email, 'correct-password', 'ООО Опт', '7701234567', $group);
    }

    private function post(string $path, array $data): array
    {
        $time = (string)(time() - 10);
        return $this->http('POST', $path, http_build_query($data + ['token' => $time . '.' . Security::sign('form', $time)]), self::FORM, true);
    }

    private function get(string $path): array
    {
        return $this->http('GET', $path, null, [], true);
    }

    private function login(string $email = 'opt@example.test', string $password = 'correct-password'): array
    {
        @unlink($this->jar);
        return $this->post('/kabinet/vhod', ['email' => $email, 'password' => $password]);
    }

    private function id(string $sku): int
    {
        return (int)Database::value('SELECT id FROM mod_shop_b2b_products WHERE sku = ?', [$sku]);
    }

    private function stock(string $sku): int
    {
        return (int)Database::value('SELECT stock FROM mod_shop_b2b_products WHERE sku = ?', [$sku]);
    }

    /** @param array<string,mixed> $more */
    private function checkout(array $more = []): array
    {
        $page = $this->get('/oformlenie?shag=2')['body'];
        $field = static fn(string $name): string => preg_match('/name="' . $name . '" value="([^"]*)"/', $page, $m) === 1 ? $m[1] : '';
        preg_match_all('/name="delivery" value="([^"]+)"/', $page, $d);
        return $this->post('/oformlenie', $more + ['form_key' => $field('form_key'), 'expect' => $field('expect'), 'delivery' => $d[1][0] ?? '', 'pay' => 'cash', 'name' => 'Анна <i>', 'phone' => '+7 999 123-45-67', 'email' => '', 'comment' => 'до <обеда>', 'consent' => '1']);
    }

    public function testPublicCatalogShowsOnlyRetailPrices(): void
    {
        $this->shop();
        $list = $this->http('GET', '/katalog');
        $this->assertSame(200, $list['status']);
        $this->assertContains('Кабель &lt;3 м&gt;', $list['body']);
        $this->assertContains('1 200 ₽', $list['body']);
        $this->assertNotContains('900,50', $list['body'], 'a price of a group never gets on a cached page');
        $this->assertContains('public', $list['headers']['cache-control'] ?? '');
        $id = $this->id('A-1');
        $item = $this->http('GET', "/katalog/{$id}");
        $this->assertContains('product:price:amount', $item['body']);
        $this->assertContains('&lt;b&gt;', $item['body']);
        $this->assertSame(404, $this->http('GET', '/katalog/999')['status']);
        $this->assertNotContains('Кабель', $this->http('GET', '/katalog?q=' . rawurlencode('РОЗЕТКА'))['body']);
        $section = (int)Database::value("SELECT id FROM mod_shop_b2b_categories WHERE title = 'Розетки'");
        $this->assertNotContains('Кабель', $this->http('GET', "/katalog/razdel/{$section}")['body']);
        $this->assertSame(404, $this->http('GET', '/katalog/razdel/999')['status']);
        $map = $this->http('GET', '/sitemap.xml')['body'];
        $this->assertContains("/katalog/{$id}<", $map);
        $this->assertContains("/katalog/razdel/{$section}<", $map);
        $yml = $this->http('GET', '/api/shop/v1/yml');
        $this->assertContains('application/xml', $yml['headers']['content-type']);
        $this->assertTrue(simplexml_load_string($yml['body']) !== false);
    }

    public function testAGuestBuysAndOnlyTheLinkOpensTheOrder(): void
    {
        $this->shop();
        $id = $this->id('A-1');
        $this->assertSame('/korzina', $this->post('/korzina', ['add' => '1', 'qty' => [$id => '2']])['headers']['location'] ?? '');
        $this->assertContains('2 400 ₽', $this->get('/korzina')['body']);
        $to = $this->post('/oformlenie', ['step' => 'address', 'city' => 'Москва', 'postcode' => '101000', 'address' => 'Мира, 5']);
        $this->assertSame('/oformlenie?shag=2', $to['headers']['location'] ?? '', 'the address does not go into the address line');
        $bad = $this->checkout(['phone' => '12']);
        $this->assertSame(422, $bad['status']);
        $this->assertContains('Анна &lt;i&gt;', $bad['body'], 'what was typed stays');
        $made = $this->checkout(['price' => '1', 'total' => '1']);
        $where = $made['headers']['location'] ?? '';
        $this->assertSame(1, preg_match('~^/zakaz/[A-Za-z0-9_-]{30,}$~', $where));
        $this->assertSame(240000, (int)Database::value('SELECT total FROM mod_shop_b2b_orders'), 'the price comes from the database, not from the browser');
        $this->assertSame(3, $this->stock('A-1'));
        $this->assertContains('пусто', $this->get('/korzina')['body']);
        $page = $this->http('GET', $where);
        $this->assertContains('Заказ № 1', $page['body']);
        $this->assertContains('no-store', $page['headers']['cache-control'] ?? '');
        $this->assertContains('noindex', $page['body'] . ($page['headers']['x-robots-tag'] ?? ''));
        $this->assertSame(404, $this->http('GET', '/zakaz/1')['status']);

        $this->post('/korzina', ['qty' => [$id => '4']]);
        $tooMany = $this->checkout();
        $this->assertSame(422, $tooMany['status']);
        $this->assertContains('в наличии 3', $tooMany['body']);
        $this->assertSame(3, $this->stock('A-1'));
    }

    public function testClientSeesOwnPriceAndABlockWorksAtOnce(): void
    {
        $this->shop();
        $clientId = $this->client();
        $this->assertSame('/kabinet/vhod', $this->http('GET', '/kabinet')['headers']['location'] ?? '');
        $this->assertSame(422, $this->login('opt@example.test', 'wrong-password')['status']);
        $in = $this->login();
        $this->assertSame('/kabinet', $in['headers']['location'] ?? '');
        $this->assertContains('httponly', strtolower($in['headers']['set-cookie'] ?? ''));
        $this->assertContains('900,50 ₽', $this->get('/kabinet/price')['body']);
        $this->post('/korzina', ['add' => '1', 'qty' => [$this->id('A-1') => '2']]);
        $where = $this->checkout()['headers']['location'] ?? '';
        $this->assertSame([180100, $clientId], array_map('intval', array_values((array)Database::row('SELECT total, client_id FROM mod_shop_b2b_orders'))));
        $this->assertContains($where, $this->get('/kabinet')['body']);
        $this->client('other@example.test', '');
        $this->login('other@example.test');
        $this->assertNotContains($where, $this->get('/kabinet')['body'], 'orders of another client are not listed');
        $this->assertNotContains('900,50', $this->get('/kabinet/price')['body']);
        $this->login();
        Clients::update($clientId, 'opt', true);
        $this->assertSame('/kabinet/vhod', $this->get('/kabinet')['headers']['location'] ?? '');
    }

    public function testLoginIsLockedAfterFiveMistakesAndLogoutEndsTheSession(): void
    {
        $this->shop();
        $this->client();
        $this->login();
        preg_match('/shop_b2b_sid\s+(\S+)/', (string)file_get_contents($this->jar), $m);
        $this->post('/kabinet/vyhod', []);
        $old = $this->http('GET', '/kabinet', null, ['Cookie' => 'shop_b2b_sid=' . $m[1]]);
        $this->assertSame('/kabinet/vhod', $old['headers']['location'] ?? '', 'the old cookie is dead after logout');
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(422, $this->login('opt@example.test', 'wrong-password')['status']);
        }
        $this->assertSame(422, $this->login()['status'], 'even the right password waits');
    }

    public function testRegistrationInvitationAndNewPassword(): void
    {
        $this->shop(['registration' => false]);
        $this->assertSame(404, $this->http('GET', '/kabinet/registraciya')['status']);
        $this->stop();
        $this->shop(['registration' => true, 'referral_percent' => 5]);
        Config::set('mail.from', 'shop@example.test');
        $friend = $this->client();
        $code = (string)Database::value('SELECT ref_code FROM mod_shop_b2b_clients WHERE id = ?', [$friend]);
        $this->get('/r/' . $code);
        $new = ['email' => 'new@example.test', 'password' => 'long-enough-1', 'company' => 'ИП Новый', 'inn' => ''];
        $this->assertSame(422, $this->post('/kabinet/registraciya', $new)['status'], 'no consent, no cabinet');
        $this->assertSame('/kabinet', $this->post('/kabinet/registraciya', $new + ['consent' => '1'])['headers']['location'] ?? '');
        $this->assertSame($friend, (int)Database::value("SELECT referrer_id FROM mod_shop_b2b_clients WHERE email = 'new@example.test'"));
        @unlink($this->jar);
        $known = $this->post('/kabinet/vosstanovlenie', ['email' => 'new@example.test']);
        $unknown = $this->post('/kabinet/vosstanovlenie', ['email' => 'nobody@example.test']);
        $this->assertSame(strip_tags($known['body']), strip_tags($unknown['body']), 'the answer does not tell who has a cabinet');
        $token = Clients::resetToken((int)Database::value("SELECT id FROM mod_shop_b2b_clients WHERE email = 'new@example.test'"));
        $this->assertSame(200, $this->http('GET', '/kabinet/novyy-parol/' . $token)['status']);
        $this->assertSame(200, $this->post('/kabinet/novyy-parol/' . $token, ['password' => 'another-password'])['status']);
        $this->assertSame('/kabinet', $this->login('new@example.test', 'another-password')['headers']['location'] ?? '');
    }

    public function testExchangeWithYourOwnSystem(): void
    {
        $this->shop();
        $api = function (string $method, string $path, ?array $body = null, string $key = self::KEY): array {
            $r = $this->http($method, $path, $body === null ? null : json_encode($body), ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json']);
            return [$r['status'], json_decode($r['body'], true)];
        };
        $this->assertSame(401, $api('GET', '/api/shop/v1/orders', null, 'wrong')[0]);
        [$status, $body] = $api('POST', '/api/shop/v1/products', ['items' => [['sku' => 'A-1', 'stock' => 40], ['sku' => 'B-1', 'title' => 'Новый', 'price' => 10]]]);
        $this->assertSame([200, 2, 40], [$status, $body['saved'], $this->stock('A-1')]);
        $this->assertSame(422, $api('POST', '/api/shop/v1/products', ['items' => [['sku' => 'A-1', 'stock' => 1], ['sku' => 'B-2']]])[0]);
        $this->assertSame(40, $this->stock('A-1'), 'one bad row cancels the whole list');
        $this->post('/korzina', ['qty' => [$this->id('A-1') => '1']]);
        $this->checkout();
        $this->post('/korzina', ['qty' => [$this->id('A-1') => '3']]);
        $this->checkout();
        [, $body] = $api('GET', '/api/shop/v1/orders?after=1');
        $this->assertSame([2, 3600.0], [$body['orders'][0]['id'], (float)$body['orders'][0]['total']]);
        $this->assertSame(400, $this->http('POST', '/api/shop/v1/yookassa', '{"a":1}', ['Content-Type' => 'application/json'])['status']);
    }

    // 1С

    private const ONEC = ['onec_login' => 'exchange', 'onec_password' => 'password-1c-long', 'onec_reserve' => true, 'price_types' => "Сайт розница = розница\nСайт опт = opt"];

    private function onec(string $query, ?string $body = null, string $cookie = '', string $password = ''): string
    {
        $headers = ['Content-Type' => 'application/octet-stream'] + ($cookie === '' ? [] : ['Cookie' => $cookie]) + ($password === '' ? [] : ['Authorization' => 'Basic ' . base64_encode('exchange:' . $password)]);
        return $this->http($body === null ? 'GET' : 'POST', '/api/shop/v1/1c?' . $query, $body, $headers)['body'];
    }

    private function fixture(string $name): string
    {
        return (string)file_get_contents(__DIR__ . '/fixtures/' . $name);
    }

    /** Полный выгруз каталога частями, как это делает 1С. */
    private function upload(string $cookie, string $name, string $xml): void
    {
        foreach (str_split($xml, 1500) as $part) {
            $this->assertSame('success', $this->onec("type=catalog&mode=file&filename={$name}", $part, $cookie));
        }
        for ($i = 0; $i < 20; $i++) {
            $answer = $this->onec("type=catalog&mode=import&filename={$name}", null, $cookie);
            if (!str_starts_with($answer, 'progress')) {
                break;
            }
        }
        $this->assertSame('success', $answer ?? '');
    }

    public function testOneCCatalogOrdersAndStatuses(): void
    {
        $this->shop(self::ONEC);
        $this->assertContains('failure', $this->onec('type=catalog&mode=checkauth', null, '', 'wrong'));
        $this->assertContains('failure', $this->onec('type=catalog&mode=init'));
        $denied = $this->http('GET', '/api/shop/v1/1c?type=catalog&mode=checkauth');
        $this->assertSame(401, $denied['status']);
        $this->assertContains('Basic', $denied['headers']['www-authenticate'] ?? '');
        $hello = explode("\n", $this->onec('type=catalog&mode=checkauth', null, '', 'password-1c-long'));
        $this->assertSame('success', $hello[0]);
        $cookie = $hello[1] . '=' . $hello[2];
        $this->assertContains("zip=no\nfile_limit=", $this->onec('type=catalog&mode=init', null, $cookie));

        $png = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($png);
        $this->assertSame('success', $this->onec('type=catalog&mode=file&filename=import_files/t1/photo.png', (string)ob_get_clean(), $cookie));
        $this->assertContains('failure', $this->onec('type=catalog&mode=file&filename=../../index.php', '<?php', $cookie));
        $this->assertContains('failure', $this->onec('type=catalog&mode=file&filename=shell.php', '<?php', $cookie));
        $this->upload($cookie, 'import.xml', $this->fixture('import.xml'));
        $this->upload($cookie, 'offers.xml', $this->fixture('offers.xml'));

        $a = Database::row("SELECT * FROM mod_shop_b2b_products WHERE sku = 'A-1'");
        $this->assertSame(['t-1', 'Кабель 3 м', 120000, 12, 250], [$a['ext_id'], $a['title'], (int)$a['price'], (int)$a['stock'], (int)$a['weight']], 'the product of the site is recognised by its sku');
        $this->assertContains('/assets/uploads/m/shop_b2b/', (string)$a['image']);
        $this->assertSame(90050, (int)Catalog::one((int)$a['id'], 'opt')['price']);
        $this->assertSame(['Магазин на Ленина' => 2, 'Основной склад' => 10], array_map('intval', array_column(Catalog::places((int)$a['id']), 'qty', 'place')));
        $blue = Database::row("SELECT * FROM mod_shop_b2b_products WHERE ext_id = 't-2#c-1'");
        $this->assertSame(['Футболка (синий)', 4, 'Плотная ткань'], [$blue['title'], (int)$blue['stock'], $blue['description']]);
        $this->assertSame(['Цвет' => 'синий', 'Ткань' => 'Хлопок'], Catalog::attrs($blue));
        $this->assertSame(['Одежда', 'Футболки'], array_column(Catalog::path((int)$blue['category_id']), 'title'));
        $this->assertSame([1], array_map(static fn(array $v): int => (int)$v['stock'], Catalog::variants($blue)));

        // Заказ: остаток из 1С, которая о нём ещё не знает, не возвращает проданное.
        $this->post('/korzina', ['qty' => [$a['id'] => '3', $blue['id'] => '1']]);
        $this->checkout();
        $this->upload($cookie, 'offers.xml', $this->fixture('offers.xml'));
        $this->assertSame([9, 3], [$this->stock('A-1'), (int)Database::value("SELECT stock FROM mod_shop_b2b_products WHERE ext_id = 't-2#c-1'")]);

        $xml = simplexml_load_string($this->onec('type=sale&mode=query', null, $cookie));
        $this->assertSame(['1', '4300.00', 't-1', '3600.00', 't-2#c-1'], [(string)$xml->Документ->Ид, (string)$xml->Документ->Сумма, (string)$xml->Документ->Товары->Товар[0]->Ид, (string)$xml->Документ->Товары->Товар[0]->Сумма, (string)$xml->Документ->Товары->Товар[1]->Ид]);
        $this->assertSame(1, count(simplexml_load_string($this->onec('type=sale&mode=query', null, $cookie))->Документ), 'until 1С confirms, the order is offered again');
        $this->assertSame('success', $this->onec('type=sale&mode=success', null, $cookie));
        $this->assertSame(0, count(simplexml_load_string($this->onec('type=sale&mode=query', null, $cookie))->Документ));

        $doc = '<?xml version="1.0" encoding="UTF-8"?><КоммерческаяИнформация ВерсияСхемы="2.05"><Документ><Ид>1</Ид><Номер>1</Номер><ЗначенияРеквизитов><ЗначениеРеквизита><Наименование>Проведен</Наименование><Значение>true</Значение></ЗначениеРеквизита><ЗначениеРеквизита><Наименование>Номер отгрузки по 1С</Наименование><Значение>77</Значение></ЗначениеРеквизита></ЗначенияРеквизитов></Документ></КоммерческаяИнформация>';
        $this->assertSame('success', $this->onec('type=sale&mode=file&filename=documents.xml', $doc, '', 'password-1c-long'), 'a password in every request works too');
        $this->assertSame('shipped', Orders::need(1)['status']);
        $this->assertSame(0, count(simplexml_load_string($this->onec('type=sale&mode=query', null, $cookie))->Документ), 'news from 1С is not sent back to it');
    }

    public function testOneCBrokenFileAndGuessing(): void
    {
        $this->shop(self::ONEC, false);
        $pw = 'password-1c-long';
        $this->onec('type=catalog&mode=file&filename=import.xml', substr($this->fixture('import.xml'), 0, 1800), '', $pw);
        $this->assertContains('failure', $this->onec('type=catalog&mode=import&filename=import.xml', null, '', $pw));
        $this->assertSame(0, (int)Database::value('SELECT COUNT(*) FROM mod_shop_b2b_products'));
        $this->onec('type=catalog&mode=init', null, '', $pw);
        $this->onec('type=catalog&mode=file&filename=import.xml', '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]><a>&x;</a>', '', $pw);
        $this->assertContains('DOCTYPE', $this->onec('type=catalog&mode=import&filename=import.xml', null, '', $pw));
        for ($i = 0; $i < 10; $i++) {
            $this->onec('type=catalog&mode=checkauth', null, '', 'guess-' . $i);
        }
        $this->assertContains('failure', $this->onec('type=catalog&mode=checkauth', null, '', $pw), 'after ten mistakes even the right password waits');
        $this->stop();
        $this->shop(['onec_login' => 'exchange', 'onec_password' => 'short'], false);
        $this->assertContains('не включён', $this->onec('type=catalog&mode=checkauth', null, '', 'short'));
    }

    // Админка и агент

    public function testAgentAndAdminMoveTheSameOrder(): void
    {
        $this->shop(['bonus_percent' => 5]);
        $this->client();
        $this->login();
        $this->post('/korzina', ['qty' => [$this->id('A-1') => '2']]);
        $this->checkout();
        $tokens = [];
        $mcp = function (string $role, string $tool, array $args) use (&$tokens): string {
            $tokens[$role] ??= Auth::createToken('t-' . $role, $role);
            $r = json_decode($this->http('POST', '/admin/mcp.php', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object)$args]]), ['Authorization' => 'Bearer ' . $tokens[$role], 'Content-Type' => 'application/json'])['body'], true);
            return (string)json_encode($r, JSON_UNESCAPED_UNICODE);
        };
        $this->assertContains('ООО Опт', $mcp('editor', 'shop_b2b__list_orders', ['status' => 'new']));
        $this->assertNotContains('ООО Опт', $mcp('viewer', 'shop_b2b__list_orders', []), 'a viewer token does not see clients');
        $this->assertContains('on_sale', $mcp('viewer', 'shop_b2b__shop_status', []));
        $mcp('editor', 'shop_b2b__set_order_status', ['order_id' => 1, 'status' => 'confirmed']);
        $this->assertSame('confirmed', Database::value('SELECT status FROM mod_shop_b2b_orders'));
        $this->assertContains('validation', $mcp('editor', 'shop_b2b__set_order_status', ['order_id' => 1, 'status' => 'done']), 'a step cannot be skipped');

        @unlink($this->jar);
        $this->http('POST', '/admin/index.php', http_build_query(['action' => 'login', 'username' => 'admin', 'password' => 'Passw0rd-test-1']), self::FORM, true);
        foreach (['', 'order?id=1', 'clients', 'products', 'products?id=' . $this->id('A-1'), 'exchange', '?q=ООО&status=confirmed'] as $page) {
            $r = $this->get('/admin/m/shop_b2b/' . str_replace('ООО', rawurlencode('ООО'), $page));
            $this->assertSame(200, $r['status'], $page);
            $this->assertNotContains('<script>alert', $r['body']);
        }
        preg_match('/name="csrf" value="([^"]+)"/', $this->get('/admin/m/shop_b2b/order?id=1')['body'], $m);
        $send = fn(string $page, array $data): string => $this->http('POST', '/admin/m/shop_b2b/' . $page, http_build_query(['csrf' => $m[1]] + $data), self::FORM, true)['body'];
        $this->assertContains('notice ok', $send('order?id=1', ['do' => 'paid']));
        $this->assertContains('notice error', $send('order?id=1', ['do' => 'paid']));
        $this->assertContains('notice error', $send('order?id=1', ['do' => 'refund']));
        $this->assertContains('notice ok', $send('order?id=1', ['do' => 'status', 'status' => 'cancelled']));
        $this->assertSame(5, $this->stock('A-1'), 'a cancelled order returns the goods');
        preg_match('~<code>([^<]+)</code>~', $send('clients', ['email' => 'two@example.test', 'company' => 'ООО Два', 'group' => 'opt']), $pw);
        $this->assertContains('notice ok', $send('products', ['sku' => 'A-1', 'title' => 'Кабель', 'price' => '1300', 'stock' => '7', 'category' => 'Кабели / Медные', 'prices' => 'vip = 800', 'attrs' => 'Цвет = синий', 'active' => '1']));
        $p = Catalog::one($this->id('A-1'), 'vip');
        $this->assertSame([80000, 130000, 7], [(int)$p['price'], (int)$p['retail'], (int)$p['stock']]);
        $this->assertSame(130000, (int)Catalog::one($this->id('A-1'), 'opt')['price'], 'a price of a group that was erased is gone');
        $this->assertSame('/kabinet', $this->login('two@example.test', html_entity_decode($pw[1] ?? ''))['headers']['location'] ?? '', 'the password from the admin works');
    }
}
