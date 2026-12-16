<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Logger, ValidationException};
use Throwable;

/**
 * Способы доставки и их цена. Свои (самовывоз, курьер, любая служба с твёрдой ценой) записаны в настройках строками,
 * службы с API спрашиваются на лету. Служба, которая не ответила, просто не показывается: заказ остальными способами
 * остаётся возможен. Новая служба это ещё один метод, который возвращает такие же строки.
 */
final class Delivery
{
    private const QUOTE_TTL = 1800;

    /**
     * Варианты для корзины. Строка: code, title, price (копейки), days, kind (own или carrier), cod (можно ли платить службе
     * при получении), needs ('', 'address', 'point'), points (код => адрес), meta (что понадобится для накладной).
     *
     * @param array{city:string,postcode:string,address:string} $place
     * @return list<array<string,mixed>>
     */
    public static function options(array $place, int $weight, int $goods): array
    {
        $options = self::own($goods);
        if ($place['city'] === '' && $place['postcode'] === '') {
            return $options;
        }
        $weight = max(100, $weight);
        $services = [
            'cdek' => Conf::str('cdek_id') !== '' && Conf::str('cdek_secret') !== '',
            'pochta' => Conf::on('pochta') && $place['postcode'] !== '',
            'yandex' => Conf::str('yandex_token') !== '' && $place['address'] !== '',
            'dostavista' => Conf::str('dostavista_token') !== '' && $place['address'] !== '',
            'dpd' => Conf::str('dpd_number') !== '' && Conf::str('dpd_key') !== '',
        ];
        foreach (array_keys(array_filter($services)) as $service) {
            // Посчитанное живёт полчаса: покупатель платит цену, которую видел, а служба не получает лишних запросов.
            $key = 'quote:' . $service . ':' . sha1((string)json_encode([$place, $weight, $goods, Conf::str('from_postcode')]));
            $quote = State::get($key);
            if (!is_array($quote)) {
                try {
                    $quote = self::$service($place, $weight, $goods);
                } catch (Throwable $e) {
                    Logger::log('warning', 'shop_b2b.delivery_failed', ['service' => $service, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                    $quote = [];
                }
                State::set($key, $quote, $quote === [] ? 60 : self::QUOTE_TTL);
            }
            array_push($options, ...$quote);
        }
        return $options;
    }

    /** Настройка «Свои способы»: «Название = цена; бесплатно от 5000; адрес». @return list<array<string,mixed>> */
    private static function own(int $goods): array
    {
        $out = [];
        foreach (Conf::pairs('delivery_own') as $n => [$title, $rule]) {
            $rule = mb_strtolower($rule);
            $price = (int)round((float)str_replace(',', '.', (string)preg_replace('/^\s*([\d.,]*).*$/us', '$1', $rule)) * 100);
            if (preg_match('/бесплатно от ([\d\s]+)/u', $rule, $m) === 1 && $goods >= (int)preg_replace('/\D/', '', $m[1]) * 100) {
                $price = 0;
            }
            $carrier = str_contains($rule, 'наложенный');
            $out[] = ['code' => 'own:' . substr(sha1($title), 0, 8), 'title' => $title, 'price' => $price, 'days' => '', 'kind' => $carrier ? 'carrier' : 'own', 'cod' => $carrier,
                'needs' => str_contains($rule, 'адрес') ? 'address' : '', 'points' => [], 'meta' => []];
        }
        return $out;
    }

    /** @param array<string,mixed> $more @return array<string,mixed> */
    private static function option(string $code, string $title, float $rub, string $days, string $needs = 'address', array $more = []): array
    {
        // Цена службы округляется до рубля вверх: копейки в доставке только путают.
        return $more + ['code' => $code, 'title' => $title, 'price' => (int)ceil($rub) * 100, 'days' => $days, 'kind' => 'carrier', 'cod' => true, 'needs' => $needs, 'points' => [], 'meta' => []];
    }

    private static function days(mixed $min, mixed $max): string
    {
        return (int)$max === 0 ? '' : ((int)$min === (int)$max || (int)$min === 0 ? (string)(int)$max : (int)$min . '-' . (int)$max);
    }

    // СДЭК, API 2.0

    private static function cdekCall(string $method, string $path, ?array $body = null): array
    {
        $base = Conf::on('cdek_test') ? 'https://api.edu.cdek.ru' : 'https://api.cdek.ru';
        $key = 'cdek:' . sha1($base . Conf::str('cdek_id') . Conf::str('cdek_secret'));
        $token = State::get($key);
        if (!is_string($token)) {
            $r = Net::send('POST', $base . '/v2/oauth/token', ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['grant_type' => 'client_credentials', 'client_id' => Conf::str('cdek_id'), 'client_secret' => Conf::str('cdek_secret')]));
            $data = (array)json_decode($r['body'], true);
            $token = (string)($data['access_token'] ?? '');
            if ($token === '') {
                throw new ValidationException(['СДЭК не пустил: проверьте ключи в настройках']);
            }
            State::set($key, $token, max(60, (int)($data['expires_in'] ?? 3600) - 300));
        }
        return Net::json($method, $base . $path, ['Authorization: Bearer ' . $token], $body, 10);
    }

    /** Подходят ли ключи: спрашиваем свежий токен. */
    public static function cdekCheck(): string
    {
        $city = self::cdekCall('GET', '/v2/location/cities?country_codes=RU&size=1&postal_code=' . rawurlencode(Conf::str('from_postcode')));
        if ($city['status'] !== 200 || !isset($city['data'][0]['code'])) {
            throw new ValidationException(['Ключи подходят, но СДЭК не знает индекс склада из настроек']);
        }
        return 'СДЭК отвечает, отправка из города ' . ag_e((string)($city['data'][0]['city'] ?? ''));
    }

    /** @param array{city:string,postcode:string,address:string} $place @return list<array<string,mixed>> */
    private static function cdek(array $place, int $weight, int $goods): array
    {
        $city = $place['postcode'] !== ''
            ? self::cdekCall('GET', '/v2/location/cities?country_codes=RU&size=1&postal_code=' . $place['postcode'])['data'][0] ?? []
            : self::cdekCall('GET', '/v2/location/suggest/cities?country_code=RU&name=' . rawurlencode($place['city']))['data'][0] ?? [];
        $code = (int)($city['code'] ?? 0);
        if ($code === 0) {
            return [];
        }
        $tariffs = self::cdekCall('POST', '/v2/calculator/tarifflist', [
            'type' => 1, 'from_location' => ['postal_code' => Conf::str('from_postcode'), 'country_code' => 'RU'], 'to_location' => ['code' => $code], 'packages' => [self::box($weight)],
        ])['data']['tariff_codes'] ?? [];
        // Режим тарифа: откуда (1, 2 от двери; 3, 4 со склада) и куда (2, 4 до пункта выдачи).
        $fromPoint = Conf::str('cdek_shipment_point') !== '';
        $best = [];
        foreach ((array)$tariffs as $t) {
            $mode = (int)($t['delivery_mode'] ?? 0);
            if (!in_array((int)($t['tariff_code'] ?? 0), [136, 137, 138, 139, 231, 232, 233, 234], true) || in_array($mode, [3, 4], true) !== $fromPoint) {
                continue;
            }
            $to = in_array($mode, [2, 4], true) ? 'point' : 'address';
            if (!isset($best[$to]) || $t['delivery_sum'] < $best[$to]['delivery_sum']) {
                $best[$to] = $t;
            }
        }
        $out = [];
        if (isset($best['point'])) {
            $points = [];
            $cod = false;
            foreach (self::cdekCall('GET', '/v2/deliverypoints?is_handout=true&type=PVZ&city_code=' . $code)['data'] as $p) {
                if (is_array($p) && isset($p['code'], $p['location']['address']) && count($points) < 500) {
                    $points[(string)$p['code']] = (string)$p['location']['address'];
                    $cod = $cod || !empty($p['allowed_cod']);
                }
            }
            asort($points);
            if ($points !== []) {
                $t = $best['point'];
                $out[] = self::option('cdek:point', 'СДЭК, пункт выдачи', (float)$t['delivery_sum'], self::days($t['period_min'] ?? 0, $t['period_max'] ?? 0), 'point', ['points' => $points, 'cod' => $cod, 'meta' => ['tariff' => (int)$t['tariff_code'], 'weight' => $weight]]);
            }
        }
        if (isset($best['address'])) {
            $t = $best['address'];
            $out[] = self::option('cdek:door', 'СДЭК, курьер до двери', (float)$t['delivery_sum'], self::days($t['period_min'] ?? 0, $t['period_max'] ?? 0), 'address', ['meta' => ['tariff' => (int)$t['tariff_code'], 'weight' => $weight, 'city_code' => $code]]);
        }
        return $out;
    }

    /** Накладная СДЭК по заказу. Остаток к оплате уходит в неё как наложенный платёж. */
    public static function cdekShip(int $orderId): string
    {
        $order = Orders::need($orderId);
        $meta = (array)json_decode((string)$order['delivery_meta'], true);
        if (!str_starts_with((string)$order['delivery_code'], 'cdek:') || !isset($meta['tariff'])) {
            throw new ValidationException(['Доставка этого заказа не СДЭК']);
        }
        if ($order['shipment_id'] !== '' || in_array($order['status'], ['cancelled', 'done'], true)) {
            throw new ValidationException(['Накладная уже создана или заказ закрыт']);
        }
        $due = in_array($order['pay_method'], ['cod', 'prepay'], true) ? Orders::due($order) : 0;
        if ($due === 0 && Orders::due($order) > 0) {
            throw new ValidationException(['Заказ не оплачен. Дождитесь оплаты или отметьте её']);
        }
        $forDelivery = min($due, (int)$order['delivery']);
        $cost = Payments::shares($order, (int)$order['total'] - (int)$order['delivery'], false);
        $pay = array_column(Payments::shares($order, $due - $forDelivery, false), 'sum', 'sku');
        $weight = (int)$meta['weight'];
        $items = [];
        foreach ($cost as $line) {
            $items[] = ['name' => mb_substr($line['title'], 0, 255), 'ware_key' => mb_substr($line['sku'], 0, 50), 'payment' => ['value' => ($pay[$line['sku']] ?? 0) / 100], 'cost' => $line['sum'] / 100,
                'weight' => max(1, intdiv($weight, max(1, count($cost)))), 'amount' => 1];
        }
        $body = [
            'type' => 1, 'number' => 'shop-' . $orderId . '-' . substr((string)$order['access'], 0, 6), 'tariff_code' => (int)$meta['tariff'],
            'recipient' => ['name' => $order['name'], 'phones' => [['number' => $order['phone']]]] + ($order['email'] !== '' ? ['email' => $order['email']] : []),
            'delivery_recipient_cost' => ['value' => $forDelivery / 100],
            'packages' => [['number' => '1', 'items' => $items] + self::box($weight)],
        ];
        $body += Conf::str('cdek_shipment_point') !== '' ? ['shipment_point' => Conf::str('cdek_shipment_point')]
            : ['from_location' => ['postal_code' => Conf::str('from_postcode'), 'country_code' => 'RU', 'address' => Conf::str('from_address')]];
        $body += $meta['point'] !== '' ? ['delivery_point' => $meta['point']] : ['to_location' => ['code' => (int)$meta['city_code'], 'address' => $order['address']]];
        $r = self::cdekCall('POST', '/v2/orders', $body);
        $uuid = (string)($r['data']['entity']['uuid'] ?? '');
        $errors = array_column((array)($r['data']['requests'][0]['errors'] ?? $r['data']['errors'] ?? []), 'message');
        if ($uuid === '' || $errors !== []) {
            throw new ValidationException(['СДЭК не принял накладную' . ($errors === [] ? '' : ': ' . implode('; ', $errors))]);
        }
        \AgeCMS\Database::write(static function (\PDO $pdo) use ($uuid, $orderId): void {
            $pdo->prepare("UPDATE mod_shop_b2b_orders SET shipment_id = ?, ship_status = 'накладная отправлена' WHERE id = ?")->execute([$uuid, $orderId]);
            Orders::event($pdo, $orderId, 'Накладная отправлена в СДЭК');
        });
        return 'Накладная отправлена. Номер появится через несколько минут';
    }

    /** Номер накладной и состояние посылок СДЭК. Отказ СДЭК приходит тоже сюда: накладные он проверяет не сразу. */
    public static function cdekTrack(?int $orderId = null): void
    {
        $rows = \AgeCMS\Database::rows("SELECT id, shipment_id, tracking, ship_status FROM mod_shop_b2b_orders WHERE shipment_id <> '' AND delivery_code LIKE 'cdek:%' AND " . ($orderId === null ? "status IN ('new', 'confirmed', 'shipped')" : 'id = ' . $orderId) . ' ORDER BY id DESC LIMIT 100');
        foreach ($rows as $o) {
            $r = self::cdekCall('GET', '/v2/orders/' . rawurlencode((string)$o['shipment_id']))['data'];
            $number = (string)($r['entity']['cdek_number'] ?? '');
            $failed = array_filter((array)($r['requests'] ?? []), static fn(mixed $q): bool => is_array($q) && ($q['type'] ?? '') === 'CREATE' && ($q['state'] ?? '') === 'INVALID');
            $status = (string)($r['entity']['statuses'][0]['name'] ?? '');
            $bad = $failed !== [] && $number === '';
            if ($bad) {
                $status = 'СДЭК отклонил: ' . implode('; ', array_column((array)(reset($failed)['errors'] ?? []), 'message'));
            }
            if ($status === '' || ($status === $o['ship_status'] && $number === $o['tracking'])) {
                continue;
            }
            \AgeCMS\Database::write(static function (\PDO $pdo) use ($o, $number, $status, $bad): void {
                // Отклонённую накладную можно создать заново.
                $pdo->prepare('UPDATE mod_shop_b2b_orders SET tracking = ?, ship_status = ?, shipment_id = ?, rev = rev + 1 WHERE id = ?')->execute([$number ?: $o['tracking'], mb_substr($status, 0, 300), $bad ? '' : $o['shipment_id'], $o['id']]);
                Orders::event($pdo, (int)$o['id'], 'СДЭК: ' . $status . ($number !== '' && $number !== $o['tracking'] ? ", накладная {$number}" : ''));
            });
        }
    }

    /** @return array{weight:int,length:int,width:int,height:int} */
    private static function box(int $weight): array
    {
        $size = array_map('intval', preg_split('/\D+/', Conf::str('box'), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        return ['weight' => $weight, 'length' => $size[0] ?? 20, 'width' => $size[1] ?? 15, 'height' => $size[2] ?? 10];
    }

    // Почта России: открытый тарификатор, ключ не нужен

    /** @param array{city:string,postcode:string,address:string} $place @return list<array<string,mixed>> */
    private static function pochta(array $place, int $weight, int $goods): array
    {
        $r = Net::json('GET', 'https://tariff.pochta.ru/v2/calculate/tariff/delivery?' . http_build_query(['json' => '', 'object' => 4030, 'from' => Conf::str('from_postcode'), 'to' => $place['postcode'], 'weight' => $weight, 'pack' => 10]))['data'];
        return empty($r['paynds']) || !empty($r['errors']) ? [] : [self::option('pochta', 'Почта России, посылка', $r['paynds'] / 100, self::days($r['delivery']['min'] ?? 0, $r['delivery']['max'] ?? 0))];
    }

    // Яндекс Доставка, «в другой день»

    /** @param array{city:string,postcode:string,address:string} $place @return list<array<string,mixed>> */
    private static function yandex(array $place, int $weight, int $goods): array
    {
        $box = self::box($weight);
        $host = Conf::on('yandex_test') ? 'https://b2b.taxi.tst.yandex.net' : 'https://b2b-authproxy.taxi.yandex.net';
        $r = Net::json('POST', $host . '/api/b2b/platform/pricing-calculator', ['Authorization: Bearer ' . Conf::str('yandex_token')], [
            'source' => ['platform_station_id' => Conf::str('yandex_station')], 'destination' => ['address' => $place['city'] . ', ' . $place['address']], 'tariff' => 'time_interval',
            'total_weight' => $weight, 'total_assessed_price' => $goods, 'client_price' => 0, 'payment_method' => 'already_paid',
            'places' => [['physical_dims' => ['weight_gross' => $weight, 'dx' => $box['length'], 'dy' => $box['width'], 'dz' => $box['height']]]],
        ])['data'];
        $price = (float)($r['pricing_total'] ?? 0);
        return $price <= 0 ? [] : [self::option('yandex', 'Яндекс Доставка, курьер', $price, self::days($r['delivery_days'] ?? 0, $r['delivery_days'] ?? 0))];
    }

    // Достависта: курьер по городу в тот же день

    /** @param array{city:string,postcode:string,address:string} $place @return list<array<string,mixed>> */
    private static function dostavista(array $place, int $weight, int $goods): array
    {
        $r = Net::json('POST', 'https://robot.dostavista.ru/api/business/1.5/calculate-order', ['X-DV-Auth-Token: ' . Conf::str('dostavista_token')], [
            'matter' => 'Товары интернет-магазина', 'total_weight_kg' => (int)ceil($weight / 1000), 'points' => [['address' => Conf::str('from_address')], ['address' => $place['city'] . ', ' . $place['address']]],
        ])['data'];
        $price = (float)($r['order']['payment_amount'] ?? 0);
        return empty($r['is_successful']) || $price <= 0 ? [] : [self::option('dostavista', 'Достависта, курьер сегодня', $price, '')];
    }

    // DPD: SOAP, calculator2

    /** @param array{city:string,postcode:string,address:string} $place @return list<array<string,mixed>> */
    private static function dpd(array $place, int $weight, int $goods): array
    {
        $x = static fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $to = ($place['postcode'] !== '' ? '<index>' . $x($place['postcode']) . '</index>' : '') . ($place['city'] !== '' ? '<cityName>' . $x($place['city']) . '</cityName>' : '') . '<countryCode>RU</countryCode>';
        $from = '<index>' . $x(Conf::str('from_postcode')) . '</index>' . (Conf::str('from_city') !== '' ? '<cityName>' . $x(Conf::str('from_city')) . '</cityName>' : '') . '<countryCode>RU</countryCode>';
        $xml = '<?xml version="1.0" encoding="UTF-8"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns="http://dpd.ru/ws/calculator/2012-03-20"><soapenv:Body><ns:getServiceCost2><request>'
            . '<auth><clientNumber>' . $x(Conf::str('dpd_number')) . '</clientNumber><clientKey>' . $x(Conf::str('dpd_key')) . "</clientKey></auth><pickup>{$from}</pickup><delivery>{$to}</delivery>"
            . '<selfPickup>false</selfPickup><selfDelivery>false</selfDelivery><weight>' . $weight / 1000 . '</weight><declaredValue>' . $goods / 100 . '</declaredValue></request></ns:getServiceCost2></soapenv:Body></soapenv:Envelope>';
        $r = Net::send('POST', 'https://ws.dpd.ru/services/calculator2', ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: ""'], $xml);
        $best = null;
        preg_match_all('~<return>(.*?)</return>~s', $r['body'], $rows);
        foreach ($rows[1] as $row) {
            if (preg_match('~<cost>([\d.]+)</cost>~', $row, $cost) === 1 && ($best === null || (float)$cost[1] < $best[0])) {
                $best = [(float)$cost[1], preg_match('~<days>(\d+)</days>~', $row, $days) === 1 ? $days[1] : ''];
            }
        }
        if ($best === null) {
            Logger::log('warning', 'shop_b2b.delivery_failed', ['service' => 'dpd', 'status' => $r['status'], 'error' => preg_match('~<faultstring[^>]*>([^<]*)~', $r['body'], $m) === 1 ? mb_substr($m[1], 0, 200) : '']);
        }
        return $best === null ? [] : [self::option('dpd', 'DPD, курьер', $best[0], $best[1])];
    }
}
