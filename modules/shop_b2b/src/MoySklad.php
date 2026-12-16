<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, Logger, ValidationException};
use PDO;

/**
 * Обмен с МойСклад по JSON API 1.2. Раз в 15 минут: сначала уходят заказы (МойСклад ставит товар в резерв), потом приходят
 * товары с ценами и остатки, потом отгрузки и оплаты. Порядок важен: иначе остаток вернул бы на сайт уже проданное.
 * Включать вместе с 1С не нужно: у магазина одна учётная система.
 */
final class MoySklad
{
    private const API = 'https://api.moysklad.ru/api/remap/1.2/';
    private const PAGE = 500;

    public static function ready(): bool
    {
        return Conf::str('ms_token') !== '';
    }

    /** @return string что сделано, для страницы «Обмен» */
    public static function sync(float $seconds = 20.0): string
    {
        if (!self::ready()) {
            throw new ValidationException(['Нужен токен МойСклад в настройках модуля']);
        }
        $until = microtime(true) + $seconds;
        $orders = self::pushOrders($until);
        $products = self::pullProducts($until);
        self::pullStock();
        self::pullOrders();
        $text = "заказов отправлено {$orders}, товаров получено {$products}" . ((int)State::get('ms:offset') > 0 ? ', каталог продолжится в следующий раз' : '');
        State::set('ms:last', ['at' => ag_now(), 'text' => $text]);
        return $text;
    }

    /** @param array<mixed>|null $body @return array<mixed> */
    private static function call(string $method, string $path, ?array $body = null): array
    {
        $r = Net::json($method, self::API . $path, ['Authorization: Bearer ' . Conf::str('ms_token'), 'Accept: application/json;charset=utf-8'], $body, 25);
        if ($r['status'] !== 200) {
            $error = (string)($r['data']['errors'][0]['error'] ?? ($r['status'] === 0 ? 'нет ответа' : 'ответ ' . $r['status']));
            Logger::log('warning', 'shop_b2b.moysklad_failed', ['path' => strtok($path, '?'), 'status' => $r['status'], 'error' => mb_substr($error, 0, 300)]);
            throw new ValidationException(['МойСклад: ' . $error]);
        }
        return $r['data'];
    }

    /** Последняя часть адреса сущности это её номер. */
    private static function idOf(mixed $href): string
    {
        return is_string($href) ? basename((string)parse_url($href, PHP_URL_PATH)) : '';
    }

    // Товары

    private static function pullProducts(float $until): int
    {
        $offset = (int)State::get('ms:offset');
        $count = 0;
        do {
            $page = self::call('GET', 'entity/assortment?limit=' . self::PAGE . '&offset=' . $offset);
            $rows = (array)($page['rows'] ?? []);
            Database::write(static function (PDO $pdo) use ($rows): void {
                foreach ($rows as $row) {
                    self::product($pdo, (array)$row);
                }
            });
            $count += count($rows);
            $offset += self::PAGE;
            $offset = count($rows) < self::PAGE || $offset >= (int)($page['meta']['size'] ?? 0) ? 0 : $offset;
            State::set('ms:offset', $offset);
        } while ($offset > 0 && microtime(true) < $until);
        return $count;
    }

    /** @param array<mixed> $row */
    private static function product(PDO $pdo, array $row): void
    {
        $ext = (string)($row['id'] ?? '');
        $type = (string)($row['meta']['type'] ?? '');
        if ($ext === '' || !in_array($type, ['product', 'variant'], true)) {
            return; // услуги и серии сайт не продаёт, наборы собираются на сайте из товаров
        }
        $sku = trim((string)($row['article'] ?? '')) ?: trim((string)($row['code'] ?? ''));
        $old = Database::row('SELECT id FROM mod_shop_b2b_products WHERE ext_id = ?', [$ext])
            ?? ($sku === '' ? null : Database::row('SELECT id FROM mod_shop_b2b_products WHERE sku = ? AND ext_id IS NULL', [$sku]));
        $f = ['ext_id' => $ext, 'ext_type' => 'ms', 'sku' => Catalog::freeSku($sku, $ext, $old === null ? null : (int)$old['id']), 'title' => mb_substr(trim((string)($row['name'] ?? '')), 0, 200) ?: $ext, 'active' => empty($row['archived']) ? 1 : 0];
        $prices = [];
        foreach ((array)($row['salePrices'] ?? []) as $p) {
            $group = Conf::priceGroup((string)($p['priceType']['name'] ?? ''), count((array)$row['salePrices']));
            if ($group !== null) {
                $prices[$group] = max(0, (int)round((float)($p['value'] ?? 0)));
            }
        }
        if (isset($prices[''])) {
            // Товар с модификациями сам не продаётся: в каталоге стоят его модификации.
            $f['price'] = (int)($row['variantsCount'] ?? 0) > 0 ? 0 : $prices[''];
        }
        if ((float)($row['weight'] ?? 0) > 0) {
            $f['weight'] = (int)round((float)$row['weight'] * 1000);
        }
        if ($type === 'product') {
            if (isset($row['description'])) {
                $f['description'] = mb_substr(trim((string)$row['description']), 0, 20000);
            }
            if (trim((string)($row['pathName'] ?? '')) !== '') {
                $f['category_id'] = Catalog::category($pdo, (string)$row['pathName']);
            }
        } else {
            $base = self::idOf($row['product']['meta']['href'] ?? '');
            $f['grp'] = $base;
            foreach ((array)($row['characteristics'] ?? []) as $c) {
                $f['attrs'][(string)($c['name'] ?? '')] = mb_substr((string)($c['value'] ?? ''), 0, 300);
            }
            $parent = Database::row('SELECT category_id, description, image, weight FROM mod_shop_b2b_products WHERE ext_id = ?', [$base]);
            if ($parent !== null) {
                $f += array_filter($parent, static fn(mixed $v): bool => (string)$v !== '' && $v !== 0);
            }
        }
        $id = Catalog::put($pdo, $old === null ? null : (int)$old['id'], $f);
        foreach ($prices as $group => $kopecks) {
            if ($group !== '') {
                Catalog::price($pdo, $id, (string)$group, $kopecks > 0 ? $kopecks : null);
            }
        }
    }

    /** Доступный остаток (без резервов). Чего в отчёте нет, того нет на складе. */
    private static function pullStock(): void
    {
        $left = [];
        foreach (self::call('GET', 'report/stock/all/current?stockType=quantity') as $row) {
            if (isset($row['assortmentId'])) {
                $left[(string)$row['assortmentId']] = (int)floor((float)($row['quantity'] ?? 0));
            }
        }
        Database::write(static function (PDO $pdo) use ($left): void {
            foreach (Database::rows("SELECT id, ext_id, stock FROM mod_shop_b2b_products WHERE ext_type = 'ms'") as $p) {
                $stock = max(0, ($left[$p['ext_id']] ?? 0) - Orders::unsent((int)$p['id']));
                if ($stock !== (int)$p['stock']) {
                    Catalog::put($pdo, (int)$p['id'], ['stock' => $stock]);
                }
            }
        });
    }

    // Заказы

    private static function pushOrders(float $until): int
    {
        $count = 0;
        foreach (Database::rows('SELECT o.*, c.company, c.inn FROM mod_shop_b2b_orders o LEFT JOIN mod_shop_b2b_clients c ON c.id = o.client_id WHERE o.synced_rev < o.rev ORDER BY o.id LIMIT 50') as $o) {
            if (microtime(true) > $until) {
                break;
            }
            $ext = (string)$o['ext_id'];
            if ($ext === '') {
                // Ответ на прошлую отправку мог потеряться: сначала ищем заказ по своему номеру.
                $ext = (string)(self::call('GET', 'entity/customerorder?filter=' . rawurlencode('externalCode=' . self::code($o)))['rows'][0]['id'] ?? '');
            }
            if ($ext !== '') {
                self::call('PUT', 'entity/customerorder/' . rawurlencode($ext), ['applicable' => $o['status'] !== 'cancelled', 'description' => self::note($o)]);
            } elseif ($o['status'] !== 'cancelled') {
                $ext = self::create($o);
            }
            Database::write(static fn(PDO $pdo) => $pdo->prepare('UPDATE mod_shop_b2b_orders SET ext_id = ?, sent_rev = ?, synced_rev = ? WHERE id = ?')->execute([$ext, $o['rev'], $o['rev'], $o['id']]));
            $count++;
        }
        return $count;
    }

    /** @param array<string,mixed> $o */
    private static function create(array $o): string
    {
        $meta = static fn(string $type, string $id): array => ['meta' => ['href' => self::API . "entity/{$type}/{$id}", 'type' => $type, 'mediaType' => 'application/json']];
        $positions = [];
        foreach (Orders::accounting($o, 'ms') as $i) {
            if ($i['ext'] === '') {
                continue; // такого товара в МойСклад нет, он останется в комментарии к заказу
            }
            $type = (string)Database::value('SELECT grp FROM mod_shop_b2b_products WHERE id = ?', [$i['product_id']]) !== '' ? 'variant' : 'product';
            $positions[] = ['quantity' => $i['qty'], 'reserve' => $i['qty'], 'price' => round($i['sum'] / $i['qty'], 2), 'assortment' => $meta($type, $i['ext'])];
        }
        if ((int)$o['delivery'] > 0) {
            $positions[] = ['quantity' => 1, 'price' => (int)$o['delivery'], 'assortment' => $meta('service', self::deliveryService())];
        }
        $who = (string)($o['company'] ?? '') !== '' ? (string)$o['company'] : (string)$o['name'];
        $agent = self::call('GET', 'entity/counterparty?limit=1&filter=' . rawurlencode('phone=' . $o['phone']))['rows'][0]['id']
            ?? self::call('POST', 'entity/counterparty', array_filter(['name' => $who, 'phone' => $o['phone'], 'email' => $o['email'], 'inn' => (string)$o['inn']]))['id'];
        $organization = State::get('ms:organization');
        if (!is_string($organization)) {
            $organization = (string)(self::call('GET', 'entity/organization?limit=1')['rows'][0]['id'] ?? throw new ValidationException(['В МойСклад нет юридического лица']));
            State::set('ms:organization', $organization, 86400);
        }
        return (string)self::call('POST', 'entity/customerorder', [
            'externalCode' => self::code($o), 'organization' => $meta('organization', $organization), 'agent' => $meta('counterparty', (string)$agent),
            'description' => self::note($o), 'positions' => $positions,
        ])['id'];
    }

    private static function deliveryService(): string
    {
        $id = State::get('ms:delivery');
        if (!is_string($id)) {
            $id = (string)(self::call('GET', 'entity/service?limit=1&filter=' . rawurlencode('name=Доставка'))['rows'][0]['id'] ?? self::call('POST', 'entity/service', ['name' => 'Доставка'])['id']);
            State::set('ms:delivery', $id, 86400);
        }
        return $id;
    }

    /** @param array<string,mixed> $o */
    private static function code(array $o): string
    {
        return 'site-' . $o['id'] . '-' . substr((string)$o['form_key'], 0, 8);
    }

    /** @param array<string,mixed> $o */
    private static function note(array $o): string
    {
        $items = implode("\n", array_map(static fn(array $i): string => "{$i['title']} ({$i['sku']}) × {$i['qty']}", Orders::items((int)$o['id'])));
        return mb_substr("Заказ с сайта № {$o['id']}, " . Orders::STATUSES[$o['status']] . "\n{$items}\nДоставка: {$o['delivery_title']}, " . trim("{$o['postcode']} {$o['city']} {$o['address']}")
            . "\nОплата: " . Payments::METHODS[$o['pay_method']] . ', получено ' . Catalog::money((int)$o['paid']) . ($o['comment'] !== '' ? "\n" . $o['comment'] : ''), 0, 4000);
    }

    /** Что изменилось в МойСклад за последние часы: проведённая отгрузка и оплата. Повторный разбор ничего не меняет. */
    private static function pullOrders(): void
    {
        $since = (new \DateTimeImmutable('-3 hours', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
        foreach ((array)(self::call('GET', 'entity/customerorder?limit=100&expand=state&order=updated,desc&filter=' . rawurlencode('updated>=' . $since))['rows'] ?? []) as $row) {
            $id = (int)Database::value("SELECT id FROM mod_shop_b2b_orders WHERE ext_id = ? AND status NOT IN ('done', 'cancelled')", [(string)($row['id'] ?? '')]);
            if ($id === 0) {
                continue;
            }
            $sum = (float)($row['sum'] ?? 0);
            $named = array_search(mb_strtolower((string)($row['state']['name'] ?? '')), Orders::STATUSES, true);
            $status = is_string($named) && $named !== 'new' ? $named : ($sum > 0 && (float)($row['shippedSum'] ?? 0) >= $sum ? 'shipped' : '');
            $order = Orders::need($id);
            $paid = $sum > 0 && (float)($row['payedSum'] ?? 0) >= $sum;
            if ($order['synced_rev'] === $order['rev'] && ($status !== '' || $paid)) {
                Orders::fromAccounting($id, $status, $paid, 'МойСклад');
            }
        }
    }
}
