<?php
declare(strict_types=1);

use AgeCMS\{Config, Database, Security, SkillRegistry, ValidationException};
use AgeCMS\Modules\shop_b2b\{Bonus, Cart, Catalog, Clients, Delivery, MoySklad, Net, OneC, Orders, Payments, State};

/** Правила магазина без сети и без сервера: чужие службы заменяет Net::$fake. */
final class ShopTest extends TestCase
{
    protected array $optionalModules = ['shop_b2b'];
    /** @var list<array{0:string,1:string,2:?string}> запросы, ушедшие к чужим службам */
    private array $sent = [];
    private const OWN = ['code' => 'own:1', 'title' => 'Самовывоз', 'price' => 0, 'days' => '', 'kind' => 'own', 'cod' => false, 'needs' => '', 'points' => [], 'meta' => []];
    private const CARRIER = ['code' => 'cdek:point', 'title' => 'СДЭК, пункт выдачи', 'price' => 30000, 'days' => '2-3', 'kind' => 'carrier', 'cod' => true, 'needs' => 'point', 'points' => ['MSK1' => 'Ленина, 1'], 'meta' => ['tariff' => 136, 'weight' => 1000]];

    /** @param array<string,mixed> $settings */
    private function shop(array $settings = []): void
    {
        $this->freshSite();
        Config::set('module_settings.shop_b2b', $settings);
        $module = SkillRegistry::modules()['shop_b2b'];
        $this->assertSame('ok', $module['status'], (string)$module['reason']);
        SkillRegistry::boot();
        Net::$fake = fn(string $method, string $url): array => throw new RuntimeException("unexpected request {$method} {$url}");
        $this->sent = [];
        Catalog::save([
            ['sku' => 'A', 'title' => 'Кабель', 'price' => 1000, 'stock' => 10, 'category' => 'Дом / Кабели', 'weight' => 400, 'prices' => ['opt' => 700]],
            ['sku' => 'B', 'title' => 'Розетка', 'price' => 333.33, 'stock' => 10],
            ['sku' => 'K', 'title' => 'Набор', 'price' => 2000, 'kit' => ['A' => 2, 'B' => 1]],
        ]);
    }

    /** @param callable(string,string,?string):(array<mixed>|string|null) $answer */
    private function net(callable $answer): void
    {
        Net::$fake = function (string $method, string $url, array $headers, ?string $body) use ($answer): ?array {
            $this->sent[] = [$method, $url, $body];
            $r = $answer($method, $url, $body);
            return $r === null ? null : ['status' => is_array($r) ? (int)($r['__status'] ?? 200) : 200, 'body' => is_array($r) ? (string)json_encode($r) : $r];
        };
    }

    private function id(string $sku): int
    {
        return (int)Database::value('SELECT id FROM mod_shop_b2b_products WHERE sku = ?', [$sku]);
    }

    private function stock(string $sku): int
    {
        return (int)Database::value('SELECT stock FROM mod_shop_b2b_products WHERE sku = ?', [$sku]);
    }

    /** @return array<string,mixed> */
    private function client(string $group = '', string $email = 'a@example.test', int $referrer = 0, string $phone = '+79990000001'): array
    {
        $id = Clients::create($email, 'long-enough-1', 'ООО Ромашка', '7701234567', $group, $phone, $referrer);
        return (array)Database::row('SELECT * FROM mod_shop_b2b_clients WHERE id = ?', [$id]);
    }

    /** @param array<string,int> $qty @param array<string,mixed> $more @return array<string,mixed> */
    private function order(array $qty, array $more = []): array
    {
        $ids = [];
        foreach ($qty as $sku => $n) {
            $ids[$this->id($sku)] = $n;
        }
        return Orders::create($more + ['client' => null, 'qty' => $ids, 'name' => 'Анна', 'phone' => '8 (999) 123-45-67', 'email' => 'anna@example.test', 'comment' => '', 'form_key' => bin2hex(random_bytes(10)), 'pay' => 'cash',
            'option' => self::OWN, 'point' => '', 'place' => ['city' => 'Москва', 'postcode' => '101000', 'address' => 'Мира, 5'], 'bonus' => 0, 'expect' => null, 'referrer' => 0, 'consent' => true]);
    }

    private function refused(string $part, callable $fn): void
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            $this->assertContains($part, $e->getMessage());
            return;
        }
        $this->assertTrue(false, "nothing was refused: {$part}");
    }

    // Каталог

    public function testSectionsKitsVariantsAndSearch(): void
    {
        $this->shop();
        $root = (int)Database::value("SELECT id FROM mod_shop_b2b_categories WHERE title = 'Дом'");
        $this->assertSame(['A'], array_column(Catalog::find('', $root)['items'], 'sku'), 'a section shows its branches');
        $this->assertSame(['A'], array_column(Catalog::find('', 0, 'КАБЕЛЬ')['items'], 'sku'), 'Russian capitals do not matter');
        $this->assertSame([], Catalog::find('', 0, '%')['items']);
        $this->assertSame(5, (int)Catalog::one($this->id('K'))['stock'], 'as many kits as the parts allow');
        $this->assertSame(70000, (int)Catalog::one($this->id('A'), 'opt')['price']);
        $this->assertSame(33333, (int)Catalog::one($this->id('B'), 'opt')['price'], 'no price for the group: retail');
        Catalog::save([['sku' => 'S1', 'title' => 'S', 'price' => 1, 'variants_of' => 'm'], ['sku' => 'S2', 'title' => 'M', 'price' => 1, 'variants_of' => 'm'], ['sku' => 'Z', 'title' => 'Без цены', 'price' => 0]]);
        $this->assertSame(['S2'], array_column(Catalog::variants(Catalog::one($this->id('S1'))), 'sku'));
        $this->assertSame(null, Catalog::one($this->id('Z')), 'a product without a price is not on sale');
        $this->refused('входит в набор', fn() => Catalog::save([['sku' => 'A', 'kit' => ['B' => 1]]]));
        $this->refused('часть набора', fn() => Catalog::save([['sku' => 'K', 'kit' => ['NOPE' => 1]]]));
        $this->refused('image', fn() => Catalog::save([['sku' => 'A', 'image' => 'javascript:alert(1)']]));
        $this->assertSame(2, count(Catalog::kit($this->id('K'))), 'a refused change leaves the kit alone');
    }

    // Заказы

    public function testAKitTakesItsPartsAndACancelReturnsThem(): void
    {
        $this->shop(['pay_cash' => true]);
        $o = $this->order(['K' => 2, 'A' => 1]);
        $this->assertSame([5, 8], [$this->stock('A'), $this->stock('B')]);
        $this->assertSame('+79991234567', $o['phone']);
        $this->refused('в наличии', fn() => $this->order(['K' => 3]));
        $this->assertSame(5, $this->stock('A'), 'a refused order takes nothing');
        $this->refused('нельзя', fn() => Orders::setStatus((int)$o['id'], 'done'));
        Orders::setStatus((int)$o['id'], 'cancelled');
        $this->assertSame([10, 10], [$this->stock('A'), $this->stock('B')]);
        $this->refused('нельзя', fn() => Orders::setStatus((int)$o['id'], 'cancelled'));
        $this->assertSame(10, $this->stock('A'), 'goods come back once');
    }

    public function testTheSameFormIsOneOrderAndAChangedPriceStopsIt(): void
    {
        $this->shop(['pay_cash' => true]);
        $a = $this->order(['A' => 1], ['form_key' => str_repeat('k', 20)]);
        $b = $this->order(['A' => 1], ['form_key' => str_repeat('k', 20)]);
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(9, $this->stock('A'));
        $this->refused('Цена товара изменилась', fn() => $this->order(['A' => 1], ['expect' => 99900]));
        $this->refused('согласие', fn() => $this->order(['A' => 1], ['consent' => false]));
        $this->refused('наложенным', fn() => $this->order(['A' => 1], ['option' => self::CARRIER, 'point' => 'MSK1']));
        $this->refused('пункт', fn() => $this->order(['A' => 1], ['option' => self::CARRIER, 'point' => 'чужой']));
        $this->refused('способ оплаты', fn() => $this->order(['A' => 1], ['pay' => 'invoice']));
        $this->assertSame(null, Orders::byAccess((string)$a['id']), 'a number does not open an order');
    }

    public function testCart(): void
    {
        $this->shop();
        $token = Security::token();
        Cart::put($token, [$this->id('A') => '2', 999 => '5', $this->id('B') => ['x']], false);
        Cart::put($token, [$this->id('A') => '1'], true);
        $lines = Cart::lines($token, 'opt');
        $this->assertSame([[3, 70000]], array_map(static fn(array $l): array => [$l['qty'], (int)$l['price']], $lines));
        Cart::put($token, [$this->id('A') => '0'], false);
        $this->assertSame([], Cart::lines($token, ''));
    }

    // Бонусы

    public function testDiscountBonusesAndReferral(): void
    {
        $this->shop(['pay_cash' => true, 'bonus_percent' => 10, 'bonus_max' => 50, 'referral_percent' => 5, 'discounts' => "1000 = 3\n5000 = 7"]);
        $friend = $this->client('', 'friend@example.test', 0, '+79990000009');
        $c = $this->client('', 'a@example.test', (int)$friend['id']);
        $done = function (array $o): void {
            foreach (['confirmed', 'shipped', 'done'] as $s) {
                Orders::setStatus((int)$o['id'], $s);
            }
        };
        $done($this->order(['A' => 2], ['client' => $c, 'phone' => '+79990000001']));
        $this->assertSame(20000, Bonus::balance((int)$c['id']));
        $this->assertSame(10000, Bonus::balance((int)$friend['id']));
        $this->assertSame(3, Bonus::discountPercent($c));
        $this->assertSame(0, Bonus::discountPercent(['price_group' => 'opt'] + $c), 'no discount on top of own prices');

        $o = $this->order(['A' => 1], ['client' => $c, 'bonus' => 99999999]);
        $this->assertSame([3000, 20000, 77000], [(int)$o['discount'], (int)$o['bonus'], (int)$o['total']]);
        $this->assertSame(0, Bonus::balance((int)$c['id']));
        Orders::setStatus((int)$o['id'], 'cancelled');
        $this->assertSame(20000, Bonus::balance((int)$c['id']), 'spent bonuses come back');
        $done($this->order(['A' => 1], ['client' => $c, 'phone' => '+79990000001']));
        $this->assertSame(10000, Bonus::balance((int)$friend['id']), 'the inviter is paid for the first order only');
        $this->refused('нет', fn() => Bonus::manual((int)$friend['id'], -10100));
    }

    // Пароль

    public function testPasswordReset(): void
    {
        $this->shop();
        $c = $this->client();
        $session = Clients::login('a@example.test', 'long-enough-1');
        $this->assertTrue($session !== null);
        Clients::askReset('nobody@example.test');
        Clients::askReset(' A@Example.test ');
        $this->assertSame(1, (int)Database::value("SELECT COUNT(*) FROM scheduled_tasks WHERE task_key LIKE 'reset:%'"));
        $first = Clients::resetToken((int)$c['id']);
        $second = Clients::resetToken((int)$c['id']);
        $this->refused('устарела', fn() => Clients::reset($first, 'brand-new-password'));
        Clients::reset($second, 'brand-new-password');
        $this->refused('устарела', fn() => Clients::reset($second, 'brand-new-password'));
        $this->assertSame(0, (int)Database::value('SELECT COUNT(*) FROM mod_shop_b2b_sessions'), 'old sessions are closed');
        $this->assertSame(null, Clients::login('a@example.test', 'long-enough-1'));
        $this->assertTrue(Clients::login('a@example.test', 'brand-new-password') !== null);
    }

    // Оплата

    private const PAY = ['yookassa_shop' => '123456', 'yookassa_secret' => 'test_key', 'yookassa_vat' => 'НДС 22%', 'pay_cash' => true, 'pay_cod' => true, 'prepay_percent' => 20, 'unpaid_hours' => 24];

    public function testYooKassaPaymentIsCountedOnceAndOnlyAfterACheck(): void
    {
        $this->shop(self::PAY);
        $status = 'pending';
        $value = '1300.00';
        $this->net(function (string $m, string $url, ?string $body) use (&$status, &$value): array {
            return ['id' => 'pay-0000000001', 'status' => $status, 'amount' => ['value' => $value, 'currency' => 'RUB'], 'confirmation' => ['confirmation_url' => 'https://yoomoney.ru/pay/1']];
        });
        $o = $this->order(['A' => 1], ['pay' => 'online', 'option' => self::CARRIER, 'point' => 'MSK1']);
        $this->assertSame('https://yoomoney.ru/pay/1', Payments::start($o));
        $this->assertSame('https://yoomoney.ru/pay/1', Payments::start($o), 'the open payment is used again');
        $posts = array_values(array_filter($this->sent, static fn(array $r): bool => $r[0] === 'POST'));
        $this->assertSame(1, count($posts));
        $body = json_decode((string)$posts[0][2], true);
        $this->assertSame('1300.00', $body['amount']['value']);
        $this->assertSame([11, 'full_prepayment', 'commodity'], [$body['receipt']['items'][0]['vat_code'], $body['receipt']['items'][0]['payment_mode'], $body['receipt']['items'][0]['payment_subject']]);

        $note = ['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'pay-0000000001', 'status' => 'succeeded']];
        $this->assertTrue(Payments::webhook($note));
        $this->assertSame(0, (int)Orders::need((int)$o['id'])['paid'], 'the word of the notification is not enough');
        $status = 'succeeded';
        $value = '1.00';
        Payments::webhook($note);
        $this->assertSame(0, (int)Orders::need((int)$o['id'])['paid'], 'another sum is not this payment');
        $value = '1300.00';
        Payments::webhook($note);
        Payments::webhook($note);
        $this->assertSame(130000, (int)Orders::need((int)$o['id'])['paid'], 'twice the same notification is one payment');
        $this->assertTrue(!Payments::webhook(['object' => 'x']));
        $this->assertTrue(Payments::webhook(['type' => 'notification', 'object' => ['id' => 'stranger-000001']]), 'an unknown payment is not an error');

        $this->net(fn(): array => ['id' => 'refund-00000001', 'status' => 'succeeded', 'amount' => ['value' => '1300.00', 'currency' => 'RUB']]);
        Payments::refund((int)$o['id']);
        $this->assertSame(0, (int)Orders::need((int)$o['id'])['paid']);
        $this->refused('нечего', fn() => Payments::refund((int)$o['id']));
    }

    public function testPrepaymentThenTheRestAndReceiptsAddUp(): void
    {
        $this->shop(self::PAY + ['bonus_max' => 50]);
        $c = $this->client();
        Bonus::manual((int)$c['id'], 10000);
        $o = $this->order(['A' => 1, 'B' => 2], ['client' => $c, 'pay' => 'prepay', 'option' => self::CARRIER, 'point' => 'MSK1', 'bonus' => 10000]);
        // 1000 + 666.66 - 100 + 300 = 1866.66, пятая часть вверх до рубля 374
        $this->assertSame([186666, 37400], [(int)$o['total'], (int)$o['prepay']]);
        foreach ([37400, 149266, 186666, 1] as $sum) {
            $total = 0;
            foreach (Payments::receipt($o, $sum)['items'] ?? [] as $i) {
                $total += (int)round((float)$i['amount']['value'] * 100);
            }
            $this->assertSame($sum, $total, 'lines of a receipt add up to the payment');
        }
        $this->assertSame('prepayment', Payments::receipt($o, 37400)['items'][0]['payment_mode']);
        $this->assertSame(37400, Payments::payable($o));
        $this->assertSame(149266, Payments::payable(['paid' => 37400] + $o), 'the rest can be paid online too');
        $this->refused('остаток', fn() => $this->order(['A' => 1], ['pay' => 'prepay', 'option' => ['cod' => false] + self::CARRIER, 'point' => 'MSK1']));
    }

    public function testUnpaidOrdersAreDroppedUnlessYooKassaIsSilent(): void
    {
        $this->shop(self::PAY);
        $this->net(fn(string $m): array => ['id' => 'pay-0000000001', 'status' => 'pending', 'amount' => ['value' => '1000.00', 'currency' => 'RUB'], 'confirmation' => ['confirmation_url' => 'https://yoomoney.ru/1']]);
        $o = $this->order(['A' => 1], ['pay' => 'online']);
        $cash = $this->order(['A' => 1]);
        Payments::start($o);
        Database::write(static fn(PDO $p) => $p->exec("UPDATE mod_shop_b2b_orders SET created_at = '2020-01-01T00:00:00Z'"));
        $this->net(fn(): ?array => null);
        Orders::dropUnpaid();
        $this->assertSame('new', Orders::need((int)$o['id'])['status'], 'no answer: it may be paid');
        $this->net(fn(): array => ['id' => 'pay-0000000001', 'status' => 'canceled']);
        Orders::dropUnpaid();
        $this->assertSame('cancelled', Orders::need((int)$o['id'])['status']);
        $this->assertSame('new', Orders::need((int)$cash['id'])['status'], 'cash on receipt waits');
    }

    // Доставка

    private const SHIP = ['delivery_own' => "Самовывоз = 0\nКурьер = 300; бесплатно от 5000; адрес\n5Post = 250,50; наложенный", 'from_postcode' => '101000', 'weight' => 500, 'box' => '30x20x15', 'cdek_id' => 'id', 'cdek_secret' => 'secret', 'cdek_shipment_point' => 'MSK5', 'pay_cod' => true];

    public function testOwnDeliveryRules(): void
    {
        $this->shop(['delivery_own' => self::SHIP['delivery_own']]);
        $nowhere = ['city' => '', 'postcode' => '', 'address' => ''];
        $o = Delivery::options($nowhere, 1000, 100000);
        $this->assertSame([0, 30000, 25050], array_column($o, 'price'));
        $this->assertSame(['own', 'own', 'carrier'], array_column($o, 'kind'));
        $this->assertSame(['', 'address', ''], array_column($o, 'needs'));
        $this->assertSame(0, Delivery::options($nowhere, 1000, 500000)[1]['price']);
    }

    public function testCdekPricesPointsAndWaybill(): void
    {
        $this->shop(self::SHIP);
        $this->net(fn(string $m, string $url): array => match (true) {
            str_contains($url, '/oauth/token') => ['access_token' => 't', 'expires_in' => 3600],
            str_contains($url, '/location/cities') => [['code' => 428, 'city' => 'Саратов']],
            str_contains($url, '/tarifflist') => ['tariff_codes' => [
                ['tariff_code' => 136, 'delivery_mode' => 4, 'delivery_sum' => 210.4, 'period_min' => 2, 'period_max' => 3], ['tariff_code' => 137, 'delivery_mode' => 3, 'delivery_sum' => 350, 'period_min' => 2, 'period_max' => 3],
                ['tariff_code' => 138, 'delivery_mode' => 2, 'delivery_sum' => 100, 'period_min' => 2, 'period_max' => 3],
            ]],
            str_contains($url, '/deliverypoints') => [['code' => 'SAR1', 'location' => ['address' => 'Ленина, 1'], 'allowed_cod' => true]],
            $m === 'POST' => ['entity' => ['uuid' => 'uuid-1'], 'requests' => [['state' => 'ACCEPTED']]],
            default => ['entity' => ['cdek_number' => '1100', 'statuses' => [['name' => 'Вручен']]], 'requests' => []],
        });
        $place = ['city' => 'Саратов', 'postcode' => '410012', 'address' => 'Мира, 1'];
        $options = array_column(Delivery::options($place, 1000, 100000), null, 'code');
        $this->assertSame([21100, 35000], [$options['cdek:point']['price'], $options['cdek:door']['price']], 'tariffs from a door are not for a shop that brings parcels to a point');
        $n = count($this->sent);
        Delivery::options($place, 1000, 100000);
        $this->assertSame($n, count($this->sent), 'the price is remembered');

        $o = $this->order(['A' => 2, 'B' => 1], ['pay' => 'cod', 'option' => $options['cdek:point'], 'point' => 'SAR1', 'place' => $place]);
        $this->assertSame('Ленина, 1', $o['address']);
        Delivery::cdekShip((int)$o['id']);
        $body = json_decode((string)end($this->sent)[2], true);
        $pay = $body['delivery_recipient_cost']['value'] + array_sum(array_map(static fn(array $i): float => $i['payment']['value'] * $i['amount'], $body['packages'][0]['items']));
        $this->assertSame((int)$o['total'], (int)round($pay * 100), 'СДЭК takes exactly what is due');
        $this->assertSame(['SAR1', 'MSK5'], [$body['delivery_point'], $body['shipment_point']]);
        $this->refused('уже создана', fn() => Delivery::cdekShip((int)$o['id']));
        Delivery::cdekTrack();
        $this->assertSame(['1100', 'Вручен'], [Orders::need((int)$o['id'])['tracking'], Orders::need((int)$o['id'])['ship_status']]);
    }

    public function testASilentCarrierDoesNotStopTheShop(): void
    {
        $this->shop(['pochta' => true, 'yandex_token' => 'y', 'yandex_station' => 's', 'dostavista_token' => 'd', 'dpd_number' => '1', 'dpd_key' => 'k', 'from_address' => 'Москва, Мира, 1'] + self::SHIP);
        $this->net(fn(string $m, string $url): array|string|null => match (true) {
            str_contains($url, 'pochta.ru') => ['paynds' => 42150, 'delivery' => ['min' => 3, 'max' => 5]],
            str_contains($url, 'yandex') => ['pricing_total' => '358.68 RUB', 'delivery_days' => 2],
            str_contains($url, 'dostavista') => ['is_successful' => true, 'order' => ['payment_amount' => '500.00']],
            str_contains($url, 'dpd.ru') => '<S:Envelope><S:Body><r><return><serviceCode>PCL</serviceCode><cost>600.5</cost><days>4</days></return><return><cost>900</cost><days>1</days></return></r></S:Body></S:Envelope>',
            default => null,
        });
        $o = array_column(Delivery::options(['city' => 'Саратов', 'postcode' => '410012', 'address' => 'Мира, 1'], 1000, 100000), 'price', 'code');
        $this->assertSame([42200, 35900, 50000, 60100], [$o['pochta'], $o['yandex'], $o['dostavista'], $o['dpd']]);
        $this->assertTrue(!isset($o['cdek:point']), 'a service without an answer is left out');
    }

    // МойСклад

    public function testMoySklad(): void
    {
        $this->shop(['ms_token' => 't', 'price_types' => "Цена продажи = розница\nОпт = opt", 'pay_cash' => true]);
        $row = static fn(string $id, string $type, array $more): array => $more + ['id' => $id, 'meta' => ['type' => $type], 'name' => $id, 'salePrices' => [['value' => 50000, 'priceType' => ['name' => 'Цена продажи']], ['value' => 40000.0, 'priceType' => ['name' => 'Опт']]]];
        $orders = [];
        $this->net(function (string $m, string $url, ?string $body) use ($row, &$orders): array {
            return match (true) {
                str_contains($url, 'entity/assortment') => ['meta' => ['size' => 4], 'rows' => [
                    $row('ms-a', 'product', ['article' => 'A', 'pathName' => 'Склад/Кабели', 'weight' => 0.4]), $row('ms-t', 'product', ['code' => '77', 'variantsCount' => 1, 'description' => 'Хлопок']),
                    $row('ms-v', 'variant', ['product' => ['meta' => ['href' => 'https://api.moysklad.ru/api/remap/1.2/entity/product/ms-t']], 'characteristics' => [['name' => 'Цвет', 'value' => 'синий']]]), $row('ms-s', 'service', []),
                ]],
                str_contains($url, 'report/stock') => [['assortmentId' => 'ms-a', 'quantity' => 7.0], ['assortmentId' => 'ms-v', 'quantity' => 3]],
                $m === 'GET' && str_contains($url, 'entity/customerorder') => ['rows' => $orders],
                $m === 'POST' && str_contains($url, 'entity/customerorder') => ['id' => 'ms-order-1'],
                $m === 'GET' && str_contains($url, 'entity/organization') => ['rows' => [['id' => 'org-1']]],
                $m === 'GET' && str_contains($url, 'entity/counterparty') => ['rows' => []],
                default => ['id' => 'x-1'],
            };
        });
        MoySklad::sync();
        $a = Database::row("SELECT * FROM mod_shop_b2b_products WHERE ext_id = 'ms-a'");
        $this->assertSame(['A', 50000, 7, 400], [$a['sku'], (int)$a['price'], (int)$a['stock'], (int)$a['weight']], 'a product of the site is recognised by its sku');
        $this->assertSame(3, (int)Database::value('SELECT COUNT(*) FROM mod_shop_b2b_products WHERE ext_id IS NOT NULL'), 'a service is not goods');
        $v = Catalog::one((int)Database::value("SELECT id FROM mod_shop_b2b_products WHERE ext_id = 'ms-v'"), 'opt');
        $this->assertSame([40000, 3, 'Хлопок', ['Цвет' => 'синий']], [(int)$v['price'], (int)$v['stock'], $v['description'], Catalog::attrs($v)]);

        $o = $this->order(['A' => 2]);
        MoySklad::sync();
        $post = array_values(array_filter($this->sent, static fn(array $r): bool => $r[0] === 'POST' && str_contains($r[1], 'customerorder')));
        $body = json_decode((string)$post[0][2], true);
        $this->assertSame([2, 2, 50000], [$body['positions'][0]['quantity'], $body['positions'][0]['reserve'], (int)$body['positions'][0]['price']]);
        $this->assertSame('ms-order-1', Orders::need((int)$o['id'])['ext_id']);
        $orders = [['id' => 'ms-order-1', 'sum' => 100000, 'shippedSum' => 100000]];
        MoySklad::sync();
        $this->assertSame('shipped', Orders::need((int)$o['id'])['status']);
        $this->assertSame(1, count(array_filter($this->sent, static fn(array $r): bool => $r[0] === 'POST' && str_contains($r[1], 'customerorder'))), 'one order is sent once');
        $this->net(fn(): array => ['__status' => 401, 'errors' => [['error' => 'Неправильный токен']]]);
        $this->refused('Неправильный токен', fn() => MoySklad::sync());
    }

    public function testSkillsAndStatus(): void
    {
        $this->shop(['pay_cash' => true, 'delivery_own' => 'Самовывоз = 0']);
        $s = SkillRegistry::call('shop_b2b', 'shop_status', [], $this->admin());
        $this->assertSame([3, 3, ['Самовывоз'], []], [$s['products'], $s['on_sale'], $s['delivery'], $s['accounting']]);
        $list = SkillRegistry::call('shop_b2b', 'list_products', ['query' => 'кабель'], $this->admin());
        $this->assertSame(['Дом / Кабели', 1000], [$list['products'][0]['category'], (int)$list['products'][0]['price']]);
        $this->assertContains('<vendorCode>A</vendorCode>', \AgeCMS\Modules\shop_b2b\Feed::yml());
    }
}
