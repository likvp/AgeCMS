<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, Scheduler, Security, ValidationException};
use PDO;

/** Заказы. Цены, скидки и остатки всегда считаются здесь: из браузера приходят только номера товаров, количество и выбор. */
final class Orders
{
    public const STATUSES = ['new' => 'новый', 'confirmed' => 'подтверждён', 'shipped' => 'отгружен', 'done' => 'выполнен', 'cancelled' => 'отменён'];
    private const NEXT = ['new' => ['confirmed', 'cancelled'], 'confirmed' => ['shipped', 'cancelled'], 'shipped' => ['done', 'cancelled'], 'done' => [], 'cancelled' => []];

    /**
     * Из чего складывается сумма.
     *
     * @param list<array<string,mixed>> $lines строки Cart::lines()
     * @param array<string,mixed>|null $client
     * @return array{goods:int,percent:int,discount:int,bonus:int,delivery:int,total:int,weight:int}
     */
    public static function totals(array $lines, ?array $client, int $bonus = 0, int $delivery = 0): array
    {
        $goods = 0;
        $weight = 0;
        foreach ($lines as $l) {
            $goods += (int)$l['price'] * (int)$l['qty'];
            $weight += ((int)$l['weight'] ?: Conf::int('weight')) * (int)$l['qty'];
        }
        $percent = Bonus::discountPercent($client);
        $discount = intdiv($goods * $percent, 100);
        $bonus = min(intdiv(max(0, $bonus), 100) * 100, Bonus::allowed((int)($client['id'] ?? 0), $goods - $discount));
        return ['goods' => $goods, 'percent' => $percent, 'discount' => $discount, 'bonus' => $bonus, 'delivery' => $delivery, 'total' => $goods - $discount - $bonus + $delivery, 'weight' => $weight];
    }

    /**
     * @param array{client:?array<string,mixed>,qty:array<int,int>,name:string,phone:string,email:string,comment:string,form_key:string,pay:string,option:array<string,mixed>,point:string,place:array{city:string,postcode:string,address:string},bonus:int,expect:?int,referrer:int,consent:bool} $in
     *        form_key: случайная строка из формы, повторная отправка той же формы вернёт тот же заказ. expect: цена товаров со скидкой, которую
     *        видел покупатель; если она изменилась, заказ не создаётся. option: строка из Delivery::options(), посчитанная на сервере
     * @return array<string,mixed> строка заказа
     */
    public static function create(array $in): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $in['form_key']) !== 1) {
            throw new ValidationException(['Обновите страницу и попробуйте ещё раз']);
        }
        $client = $in['client'];
        $name = trim($in['name']);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new ValidationException(['Напишите, как к вам обращаться']);
        }
        $phone = Clients::phone($in['phone']);
        $email = trim($in['email']);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException(['Проверьте адрес почты']);
        }
        if ($in['qty'] === []) {
            throw new ValidationException(['Корзина пуста']);
        }
        if (!$in['consent']) {
            throw new ValidationException(['Нужно согласие на обработку персональных данных']);
        }
        $option = $in['option'];
        if (($option['needs'] ?? '') === 'point' && !isset($option['points'][$in['point']])) {
            throw new ValidationException(['Выберите пункт выдачи']);
        }
        if (($option['needs'] ?? '') === 'address' && $in['place']['address'] === '') {
            throw new ValidationException(['Для этой доставки нужен адрес: улица, дом, квартира']);
        }
        Payments::check($in['pay'], $option, $client);

        [$id, $fresh] = Database::write(static function (PDO $pdo) use ($in, $client, $option, $name, $phone, $email): array {
            $same = Database::value('SELECT id FROM mod_shop_b2b_orders WHERE form_key = ?', [$in['form_key']]);
            if ($same) {
                return [(int)$same, false];
            }
            $lines = [];
            foreach ($in['qty'] as $productId => $n) {
                $product = Catalog::one((int)$productId, (string)($client['price_group'] ?? ''))
                    ?? throw new ValidationException(['Один из товаров больше не продаётся, обновите корзину']);
                $parts = array_map(static fn(int $one): int => $one * $n, Catalog::parts((int)$productId));
                foreach ($parts as $part => $need) {
                    // Условие в самом UPDATE: два заказа на последнюю штуку не пройдут оба.
                    $take = $pdo->prepare('UPDATE mod_shop_b2b_products SET stock = stock - ? WHERE id = ? AND stock >= ?');
                    $take->execute([$need, $part, $need]);
                    if ($take->rowCount() !== 1) {
                        throw new ValidationException(["«{$product['title']}»: в наличии " . max(0, (int)$product['stock'])]);
                    }
                }
                $lines[] = ['qty' => $n, 'parts' => $parts] + $product;
            }
            $t = self::totals($lines, $client, $in['bonus'], (int)$option['price']);
            if ($in['expect'] !== null && $in['expect'] !== $t['goods'] - $t['discount']) {
                throw new ValidationException(['Цена товара изменилась. Проверьте сумму и отправьте заказ ещё раз']);
            }
            $row = [
                'access' => Security::token(24), 'form_key' => $in['form_key'], 'client_id' => (int)($client['id'] ?? 0),
                'referrer_id' => $client !== null ? (int)$client['referrer_id'] : $in['referrer'],
                'name' => $name, 'phone' => $phone, 'email' => $email, 'comment' => mb_substr(trim($in['comment']), 0, 1000),
                'goods' => $t['goods'], 'discount' => $t['discount'], 'bonus' => $t['bonus'], 'delivery' => $t['delivery'], 'total' => $t['total'],
                'prepay' => Payments::dueNow($in['pay'], $t['total']), 'pay_method' => $in['pay'],
                'delivery_code' => (string)$option['code'], 'delivery_title' => mb_substr((string)$option['title'], 0, 200),
                'delivery_meta' => (string)json_encode(['point' => $in['point']] + (array)($option['meta'] ?? []), JSON_UNESCAPED_UNICODE),
                'city' => $in['place']['city'], 'postcode' => $in['place']['postcode'], 'address' => $in['point'] !== '' ? (string)($option['points'][$in['point']] ?? '') : $in['place']['address'],
                'consent_at' => ag_now(), 'created_at' => ag_now(),
            ];
            $pdo->prepare('INSERT INTO mod_shop_b2b_orders (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
            $id = (int)$pdo->lastInsertId();
            $add = $pdo->prepare('INSERT INTO mod_shop_b2b_order_items (order_id, product_id, sku, title, price, qty, parts) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($lines as $l) {
                $add->execute([$id, $l['id'], $l['sku'], $l['title'], $l['price'], $l['qty'], (string)json_encode($l['parts'])]);
            }
            Bonus::add($pdo, $row['client_id'], $id, 'spend', -$t['bonus']);
            self::event($pdo, $id, 'Заказ оформлен: ' . Catalog::money($t['total']) . ', ' . Payments::METHODS[$in['pay']]);
            return [$id, true];
        });
        if ($fresh) {
            self::mail($id, 'created');
        }
        return self::need($id);
    }

    /** Новый статус. Отмена возвращает товар и потраченные бонусы, выполнение начисляет бонусы. */
    public static function setStatus(int $id, string $status, string $by = ''): string
    {
        $status = Database::write(static function (PDO $pdo) use ($id, $status, $by): string {
            $order = Database::row('SELECT * FROM mod_shop_b2b_orders WHERE id = ?', [$id]);
            if ($order === null || !in_array($status, self::NEXT[$order['status']], true)) {
                throw new ValidationException(['Этот статус заказу сейчас поставить нельзя' . ($order === null ? '' : ': он ' . self::STATUSES[$order['status']])]);
            }
            $pdo->prepare('UPDATE mod_shop_b2b_orders SET status = ?, rev = rev + 1 WHERE id = ?')->execute([$status, $id]);
            self::event($pdo, $id, 'Статус: ' . self::STATUSES[$status] . ($by === '' ? '' : " ({$by})"));
            if ($status === 'cancelled') {
                foreach (self::items($id) as $item) {
                    foreach ((array)json_decode((string)$item['parts'], true) as $part => $n) {
                        $pdo->prepare('UPDATE mod_shop_b2b_products SET stock = stock + ? WHERE id = ?')->execute([$n, $part]);
                    }
                }
                Bonus::add($pdo, (int)$order['client_id'], $id, 'return', (int)$order['bonus']);
            }
            if ($status === 'done') {
                Payments::receivedOnDelivery($pdo, $order);
                Bonus::reward($pdo, $order);
            }
            return $status;
        });
        self::mail($id, 'status');
        return $status;
    }

    /** @return list<string> */
    public static function next(string $status): array
    {
        return self::NEXT[$status] ?? [];
    }

    /** @return array<string,mixed> */
    public static function need(int $id): array
    {
        return Database::row('SELECT * FROM mod_shop_b2b_orders WHERE id = ?', [$id]) ?? throw new ValidationException(["Заказа № {$id} нет"]);
    }

    /** По случайному ключу из ссылки: номер заказа можно подобрать, ключ нельзя. @return array<string,mixed>|null */
    public static function byAccess(string $access): ?array
    {
        return strlen($access) < 20 ? null : Database::row('SELECT * FROM mod_shop_b2b_orders WHERE access = ?', [$access]);
    }

    /** @return list<array<string,mixed>> */
    public static function items(int $orderId): array
    {
        return Database::rows('SELECT * FROM mod_shop_b2b_order_items WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Сколько ещё взять с покупателя. @param array<string,mixed> $order */
    public static function due(array $order): int
    {
        return max(0, (int)$order['total'] - (int)$order['paid']);
    }

    /** Для агента и учётной системы. @return list<array<string,mixed>> */
    public static function export(string $status, int $after, int $limit, bool $oldestFirst = false): array
    {
        $rows = Database::rows('SELECT o.*, c.company, c.inn FROM mod_shop_b2b_orders o LEFT JOIN mod_shop_b2b_clients c ON c.id = o.client_id WHERE o.id > ? AND (? = \'\' OR o.status = ?)
            ORDER BY o.id ' . ($oldestFirst ? 'ASC' : 'DESC') . ' LIMIT ' . max(1, min(100, $limit)), [$after, $status, $status]);
        return array_map(static fn(array $o): array => [
            'id' => (int)$o['id'], 'status' => $o['status'], 'created_at' => $o['created_at'], 'company' => (string)$o['company'], 'inn' => (string)$o['inn'],
            'name' => $o['name'], 'phone' => $o['phone'], 'email' => $o['email'], 'comment' => $o['comment'],
            'goods' => $o['goods'] / 100, 'discount' => $o['discount'] / 100, 'bonus' => $o['bonus'] / 100, 'delivery' => $o['delivery'] / 100, 'total' => $o['total'] / 100, 'paid' => $o['paid'] / 100,
            'pay_method' => $o['pay_method'], 'delivery_title' => $o['delivery_title'], 'city' => $o['city'], 'postcode' => $o['postcode'], 'address' => $o['address'], 'tracking' => $o['tracking'],
            'items' => array_map(static fn(array $i): array => ['sku' => $i['sku'], 'title' => $i['title'], 'price' => $i['price'] / 100, 'qty' => (int)$i['qty']], self::items((int)$o['id'])),
        ], $rows);
    }

    /**
     * Строки заказа для учётной системы: сумма каждой уже со скидкой и бонусами. Набор, которого система не знает,
     * раскладывается на части, иначе она не спишет их со склада.
     *
     * @param array<string,mixed> $order
     * @param string $type чьи номера товаров нужны: 1c или ms
     * @return list<array{ext:string,product_id:int,sku:string,title:string,price:int,qty:int,sum:int}> ext пустой: товар системе неизвестен
     */
    public static function accounting(array $order, string $type): array
    {
        $items = self::items((int)$order['id']);
        $net = Payments::split((int)$order['goods'] - (int)$order['discount'] - (int)$order['bonus'], array_map(static fn(array $i): int => (int)$i['price'] * (int)$i['qty'], $items));
        $known = static fn(int $id): ?array => Database::row('SELECT id, sku, title, price, ext_id FROM mod_shop_b2b_products WHERE id = ? AND ext_type = ?', [$id, $type]);
        $out = [];
        foreach ($items as $n => $i) {
            $own = $known((int)$i['product_id']);
            $parts = (array)json_decode((string)$i['parts'], true);
            $rows = $own === null ? array_map($known, array_keys($parts)) : [null];
            if (in_array(null, $rows, true)) {
                $out[] = ['ext' => (string)($own['ext_id'] ?? ''), 'product_id' => (int)$i['product_id'], 'sku' => (string)$i['sku'], 'title' => (string)$i['title'], 'price' => (int)$i['price'], 'qty' => (int)$i['qty'], 'sum' => $net[$n]];
                continue;
            }
            $qty = array_map('intval', array_values($parts));
            $sums = Payments::split($net[$n], array_map(static fn(array $p, int $q): int => max(1, (int)$p['price']) * $q, $rows, $qty));
            foreach ($rows as $k => $p) {
                $out[] = ['ext' => (string)$p['ext_id'], 'product_id' => (int)$p['id'], 'sku' => (string)$p['sku'], 'title' => (string)$p['title'], 'price' => intdiv($sums[$k], $qty[$k]), 'qty' => $qty[$k], 'sum' => $sums[$k]];
            }
        }
        return $out;
    }

    /** Учётная система сообщила о заказе. Довести до статуса по шагам; чего поставить нельзя, то пропускается. */
    public static function fromAccounting(int $id, string $status, bool $paid, string $by): void
    {
        $order = self::need($id);
        // Онлайн-платежи сайт проверяет сам; по слову учётной системы отмечается только оплата счёта.
        if ($paid && $status !== 'cancelled' && $order['status'] !== 'cancelled' && $order['pay_method'] === 'invoice' && self::due($order) > 0) {
            Payments::markPaid($id);
        }
        $steps = ['confirmed' => ['confirmed'], 'shipped' => ['confirmed', 'shipped'], 'done' => ['confirmed', 'shipped', 'done'], 'cancelled' => ['cancelled']][$status] ?? [];
        foreach ($steps as $step) {
            if (in_array($step, self::next((string)self::need($id)['status']), true)) {
                self::setStatus($id, $step, $by);
            }
        }
        // Это изменение пришло оттуда, отправлять его обратно незачем.
        Database::write(static fn(PDO $pdo) => $pdo->prepare('UPDATE mod_shop_b2b_orders SET synced_rev = rev, sent_rev = rev WHERE id = ?')->execute([$id]));
    }

    /**
     * Сколько штук товара лежит в заказах, о которых учётная система ещё не знает. Её остаток уменьшается на это число,
     * иначе обмен вернул бы на сайт уже проданное.
     *
     * @param bool $all считать и отправленные, но ещё не отгруженные: если система не вычитает резервы сама
     */
    public static function unsent(int $productId, bool $all = false): int
    {
        $sum = 0;
        foreach (Database::rows("SELECT i.parts FROM mod_shop_b2b_order_items i JOIN mod_shop_b2b_orders o ON o.id = i.order_id WHERE (o.synced_rev = 0 OR ? = 1) AND o.status IN ('new', 'confirmed') AND i.parts LIKE ?", [(int)$all, '%"' . $productId . '":%']) as $row) {
            $sum += (int)(json_decode((string)$row['parts'], true)[$productId] ?? 0);
        }
        return $sum;
    }

    public static function event(PDO $pdo, int $id, string $text): void
    {
        $pdo->prepare('INSERT INTO mod_shop_b2b_events (order_id, text, created_at) VALUES (?, ?, ?)')->execute([$id, mb_substr($text, 0, 500), ag_now()]);
    }

    /** Письмо уходит отдельной задачей: сбой почты не роняет заказ и не держит покупателя. */
    public static function mail(int $id, string $what): void
    {
        Scheduler::at('shop_b2b', "mail:{$id}:{$what}", 'mail', time(), ['order' => $id, 'what' => $what]);
    }

    /** Неоплаченные заказы с онлайн-оплатой держат товар не дольше срока из настроек. Сначала переспрашиваем ЮKassa. */
    public static function dropUnpaid(): void
    {
        $hours = Conf::int('unpaid_hours');
        if ($hours === 0) {
            return;
        }
        foreach (Database::rows("SELECT * FROM mod_shop_b2b_orders WHERE status = 'new' AND prepay > 0 AND paid = 0 AND created_at < ? LIMIT 50", [gmdate('Y-m-d\TH:i:s\Z', time() - $hours * 3600)]) as $order) {
            if (Payments::syncOrder((int)$order['id']) && (int)self::need((int)$order['id'])['paid'] === 0) {
                self::setStatus((int)$order['id'], 'cancelled', "не оплачен за {$hours} ч");
            }
        }
    }
}
