<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, Logger, Seo, ValidationException};
use PDO;

/**
 * Оплата. Онлайн через ЮKassa: сервер создаёт платёж, покупатель платит на странице ЮKassa (карта, СБП, ЮMoney и всё,
 * что включено в её кабинете), уведомление приходит на /api/shop/v1/yookassa. Уведомлению на слово не верим: статус и сумма
 * всегда берутся запросом к ЮKassa с ключом магазина.
 */
final class Payments
{
    public const METHODS = ['online' => 'онлайн целиком', 'prepay' => 'предоплата, остаток при получении', 'cash' => 'при получении', 'cod' => 'наложенный платёж', 'invoice' => 'по счёту для компаний'];
    public const KINDS = ['online' => 'ЮKassa', 'refund' => 'возврат', 'manual' => 'отмечено вручную', 'receipt' => 'получено при выдаче'];
    /** Подписи настройки «Ставка НДС в чеке» и коды ЮKassa. */
    private const VAT = ['Без НДС' => 1, 'НДС 0%' => 2, 'НДС 5%' => 7, 'НДС 7%' => 8, 'НДС 10%' => 3, 'НДС 22%' => 11];
    private const API = 'https://api.yookassa.ru/v3/';

    public static function ready(): bool
    {
        return preg_match('/^\d{3,12}$/', Conf::str('yookassa_shop')) === 1 && Conf::str('yookassa_secret') !== '';
    }

    /** Включённые способы. @param array<string,mixed>|null $client @return array<string,string> */
    public static function methods(?array $client): array
    {
        $percent = Conf::int('prepay_percent');
        $out = [
            'online' => self::ready() ? 'Картой или СБП онлайн' : '',
            'prepay' => self::ready() && $percent > 0 ? "Предоплата {$percent}% онлайн, остаток при получении" : '',
            'cash' => Conf::on('pay_cash') ? 'При получении: самовывоз или наш курьер' : '',
            'cod' => Conf::on('pay_cod') ? 'Наложенный платёж: службе доставки при получении' : '',
            'invoice' => Conf::on('pay_invoice') && ($client['inn'] ?? '') !== '' ? 'По счёту, безналично' : '',
        ];
        return array_filter($out, static fn(string $s): bool => $s !== '');
    }

    /** @param array<string,mixed> $option @param array<string,mixed>|null $client */
    public static function check(string $method, array $option, ?array $client): void
    {
        if (!isset(self::methods($client)[$method])) {
            throw new ValidationException(['Выберите способ оплаты']);
        }
        $own = $option['kind'] === 'own';
        if ($method === 'cash' && !$own) {
            throw new ValidationException(['Службе доставки платят наложенным платежом или заранее онлайн']);
        }
        if ($method === 'cod' && ($own || !$option['cod'])) {
            throw new ValidationException(['С этой доставкой наложенный платёж не работает, выберите другую оплату']);
        }
        if ($method === 'prepay' && !$own && (!$option['cod'] || !Conf::on('pay_cod'))) {
            throw new ValidationException(['С этой доставкой остаток при получении не принимают, оплатите заказ целиком']);
        }
    }

    /** Сколько заплатить онлайн сразу, целыми рублями вверх для предоплаты. */
    public static function dueNow(string $method, int $total): int
    {
        return match ($method) {
            'online' => $total,
            'prepay' => min($total, (int)ceil($total * Conf::int('prepay_percent') / 10000) * 100),
            default => 0,
        };
    }

    /** Сумма, которую можно заплатить онлайн сейчас: предоплата, а после неё остаток. @param array<string,mixed> $order */
    public static function payable(array $order): int
    {
        if (!self::ready() || (int)$order['prepay'] === 0 || in_array($order['status'], ['cancelled', 'done'], true)) {
            return 0;
        }
        return (int)$order['paid'] < (int)$order['prepay'] ? (int)$order['prepay'] - (int)$order['paid'] : Orders::due($order);
    }

    /** Адрес страницы оплаты. Незаконченный платёж на ту же сумму используется снова. @param array<string,mixed> $order */
    public static function start(array $order): string
    {
        self::syncOrder((int)$order['id']);
        $order = Orders::need((int)$order['id']);
        $amount = self::payable($order);
        if ($amount === 0) {
            throw new ValidationException(['Этот заказ сейчас не нужно оплачивать']);
        }
        // Строка появляется до запроса: если ответ потеряется, повтор уйдёт с тем же ключом и второй платёж не создастся.
        $row = Database::write(static function (PDO $pdo) use ($order, $amount): array {
            $open = "SELECT * FROM mod_shop_b2b_payments WHERE order_id = ? AND kind = 'online' AND amount = ? AND status IN ('creating', 'pending') ORDER BY id DESC LIMIT 1";
            $row = Database::row($open, [$order['id'], $amount]);
            if ($row === null) {
                $pdo->prepare("INSERT INTO mod_shop_b2b_payments (order_id, kind, amount, status, created_at) VALUES (?, 'online', ?, 'creating', ?)")->execute([$order['id'], $amount, ag_now()]);
                $row = Database::row($open, [$order['id'], $amount]);
            }
            return (array)$row;
        });
        if ($row['url'] !== '') {
            return (string)$row['url'];
        }
        $body = [
            'amount' => ['value' => self::rub($amount), 'currency' => 'RUB'],
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => Seo::siteUrl() . '/zakaz/' . $order['access']],
            'description' => "Заказ № {$order['id']}",
            'metadata' => ['order_id' => (string)$order['id'], 'payment_row' => (string)$row['id']],
        ];
        if (($receipt = self::receipt($order, $amount)) !== null) {
            $body['receipt'] = $receipt;
        }
        $r = self::call('POST', 'payments', $body, 'pay-' . $row['id'] . '-' . substr((string)$order['access'], 0, 12));
        $url = (string)($r['data']['confirmation']['confirmation_url'] ?? '');
        $id = (string)($r['data']['id'] ?? '');
        if ($id === '' || !str_starts_with($url, 'https://')) {
            if ($r['status'] >= 400 && $r['status'] < 500 && $r['status'] !== 429) {
                // ЮKassa отказала: с тем же ключом она повторит отказ, следующая попытка должна быть новой.
                self::mark((int)$row['id'], 'canceled');
            }
            Logger::log('warning', 'shop_b2b.payment_failed', ['order' => $order['id'], 'status' => $r['status'], 'code' => (string)($r['data']['code'] ?? ''), 'text' => mb_substr((string)($r['data']['description'] ?? ''), 0, 300)]);
            throw new ValidationException(['Страница оплаты сейчас не открылась. Заказ сохранён, попробуйте ещё раз через минуту']);
        }
        Database::write(static fn(PDO $pdo) => $pdo->prepare("UPDATE mod_shop_b2b_payments SET ext_id = ?, url = ?, status = 'pending' WHERE id = ?")->execute([$id, $url, $row['id']]));
        return $url;
    }

    /** Уведомление ЮKassa подсказывает только номер. false: это не уведомление. @param array<string,mixed> $body */
    public static function webhook(array $body): bool
    {
        $id = is_array($body['object'] ?? null) ? ($body['object']['id'] ?? '') : '';
        if (($body['type'] ?? '') !== 'notification' || !is_string($id) || preg_match('/^[A-Za-z0-9-]{10,64}$/', $id) !== 1) {
            return false;
        }
        $row = Database::row('SELECT * FROM mod_shop_b2b_payments WHERE ext_id = ?', [$id]);
        if ($row !== null) {
            self::sync($row);
        }
        return true;
    }

    /** Переспросить ЮKassa о незаконченных платежах заказа. true: ответ есть по каждому. */
    public static function syncOrder(int $orderId): bool
    {
        $known = true;
        foreach (Database::rows("SELECT * FROM mod_shop_b2b_payments WHERE order_id = ? AND kind IN ('online', 'refund') AND status IN ('creating', 'pending')", [$orderId]) as $row) {
            $known = self::sync($row) && $known;
        }
        return $known;
    }

    /** @param array<string,mixed> $row */
    private static function sync(array $row): bool
    {
        if (!in_array($row['status'], ['creating', 'pending'], true)) {
            return true;
        }
        if ($row['ext_id'] === '') {
            return $row['kind'] === 'online'; // покупатель до страницы оплаты не дошёл, платить ему нечего
        }
        $refund = $row['kind'] === 'refund';
        $r = self::call('GET', ($refund ? 'refunds/' : 'payments/') . rawurlencode((string)$row['ext_id']))['data'];
        if (($r['id'] ?? '') !== $row['ext_id']) {
            return false;
        }
        $status = (string)($r['status'] ?? '');
        if ($status === 'canceled') {
            self::mark((int)$row['id'], 'canceled');
        } elseif ($status === 'succeeded') {
            if (($r['amount']['value'] ?? '') !== self::rub((int)$row['amount']) || ($r['amount']['currency'] ?? '') !== 'RUB') {
                Logger::log('error', 'shop_b2b.payment_mismatch', ['order' => $row['order_id'], 'payment' => $row['ext_id']]);
                return false;
            }
            self::settle($row);
        }
        return in_array($status, ['canceled', 'succeeded', 'pending', 'waiting_for_capture'], true);
    }

    /** Деньги пришли или ушли. Условие в UPDATE: уведомление и возврат покупателя на сайт не засчитают платёж дважды. @param array<string,mixed> $row */
    private static function settle(array $row): void
    {
        $counted = Database::write(static function (PDO $pdo) use ($row): bool {
            $set = $pdo->prepare("UPDATE mod_shop_b2b_payments SET status = 'succeeded' WHERE id = ? AND status <> 'succeeded'");
            $set->execute([$row['id']]);
            if ($set->rowCount() !== 1) {
                return false;
            }
            $refund = $row['kind'] === 'refund';
            $pdo->prepare('UPDATE mod_shop_b2b_orders SET paid = paid + ?, rev = rev + 1 WHERE id = ?')->execute([$refund ? -$row['amount'] : $row['amount'], $row['order_id']]);
            Orders::event($pdo, (int)$row['order_id'], ($refund ? 'Возвращено покупателю ' : 'Оплачено онлайн ') . Catalog::money((int)$row['amount']));
            return true;
        });
        if ($counted && $row['kind'] === 'online') {
            Orders::mail((int)$row['order_id'], 'paid');
        }
    }

    /** Вернуть все онлайн-платежи заказа целиком. Только кнопкой человека в админке. */
    public static function refund(int $orderId): string
    {
        if (!self::ready()) {
            throw new ValidationException(['ЮKassa не настроена']);
        }
        $rows = Database::rows("SELECT * FROM mod_shop_b2b_payments p WHERE order_id = ? AND kind = 'online' AND status = 'succeeded'
            AND NOT EXISTS (SELECT 1 FROM mod_shop_b2b_payments r WHERE r.parent_id = p.id AND r.kind = 'refund' AND r.status IN ('pending', 'succeeded'))", [$orderId]);
        if ($rows === []) {
            throw new ValidationException(['Возвращать нечего: онлайн-платежей нет или возврат уже отправлен']);
        }
        $sum = 0;
        foreach ($rows as $p) {
            $row = Database::write(static function (PDO $pdo) use ($p): array {
                $open = "SELECT * FROM mod_shop_b2b_payments WHERE parent_id = ? AND kind = 'refund' AND status = 'creating'";
                if (Database::row($open, [$p['id']]) === null) {
                    $pdo->prepare("INSERT INTO mod_shop_b2b_payments (order_id, parent_id, kind, amount, status, created_at) VALUES (?, ?, 'refund', ?, 'creating', ?)")->execute([$p['order_id'], $p['id'], $p['amount'], ag_now()]);
                }
                return (array)Database::row($open, [$p['id']]);
            });
            $r = self::call('POST', 'refunds', ['payment_id' => $p['ext_id'], 'amount' => ['value' => self::rub((int)$p['amount']), 'currency' => 'RUB']], 'refund-' . $row['id'] . '-' . $p['ext_id']);
            $id = (string)($r['data']['id'] ?? '');
            $status = (string)($r['data']['status'] ?? '');
            if ($id === '' || !in_array($status, ['pending', 'succeeded'], true)) {
                if ($status === 'canceled' || ($r['status'] >= 400 && $r['status'] < 500 && $r['status'] !== 429)) {
                    self::mark((int)$row['id'], 'canceled');
                }
                throw new ValidationException(['ЮKassa не провела возврат' . (($r['data']['description'] ?? '') !== '' ? ': ' . $r['data']['description'] : '. Проверьте его в кабинете ЮKassa и повторите')]);
            }
            Database::write(static fn(PDO $pdo) => $pdo->prepare("UPDATE mod_shop_b2b_payments SET ext_id = ?, status = 'pending' WHERE id = ?")->execute([$id, $row['id']]));
            if ($status === 'succeeded') {
                self::settle(['ext_id' => $id] + $row);
            }
            $sum += (int)$p['amount'];
        }
        return 'Возврат на ' . Catalog::money($sum) . ' отправлен';
    }

    /** Деньги пришли мимо сайта: на счёт, в кассу. Отмечает человек или 1С. */
    public static function markPaid(int $orderId, string $kind = 'manual'): void
    {
        Database::write(static function (PDO $pdo) use ($orderId, $kind): void {
            $order = Orders::need($orderId);
            $due = Orders::due($order);
            if ($due === 0 || $order['status'] === 'cancelled') {
                throw new ValidationException(['Заказ уже оплачен или отменён']);
            }
            self::record($pdo, $order, $kind, $due);
        });
    }

    /** Заказ выдан: остаток получен на руки или службой доставки. @param array<string,mixed> $order */
    public static function receivedOnDelivery(PDO $pdo, array $order): void
    {
        if (in_array($order['pay_method'], ['cash', 'cod', 'prepay'], true) && Orders::due($order) > 0) {
            self::record($pdo, $order, 'receipt', Orders::due($order));
        }
    }

    /** @param array<string,mixed> $order */
    private static function record(PDO $pdo, array $order, string $kind, int $amount): void
    {
        $pdo->prepare("INSERT INTO mod_shop_b2b_payments (order_id, kind, amount, status, created_at) VALUES (?, ?, ?, 'succeeded', ?)")->execute([$order['id'], $kind, $amount, ag_now()]);
        $pdo->prepare('UPDATE mod_shop_b2b_orders SET paid = paid + ?, rev = rev + 1 WHERE id = ?')->execute([$amount, $order['id']]);
        Orders::event($pdo, (int)$order['id'], 'Оплата ' . Catalog::money($amount) . ': ' . self::KINDS[$kind]);
    }

    /** @return list<array<string,mixed>> */
    public static function ofOrder(int $orderId): array
    {
        return Database::rows('SELECT * FROM mod_shop_b2b_payments WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Фоновая проверка: уведомление могло не дойти. */
    public static function syncPending(): void
    {
        foreach (Database::rows("SELECT DISTINCT order_id FROM mod_shop_b2b_payments WHERE status = 'pending' AND kind IN ('online', 'refund') AND created_at > ? LIMIT 50", [gmdate('Y-m-d\TH:i:s\Z', time() - 5 * 86400)]) as $row) {
            self::syncOrder((int)$row['order_id']);
        }
    }

    /**
     * Данные для чека 54-ФЗ; null, если чеки в настройках выключены. Скидка, бонусы и предоплата раскладываются по строкам
     * так, чтобы сумма строк до копейки равнялась платежу: иначе ЮKassa откажет.
     *
     * @param array<string,mixed> $order
     * @return array<string,mixed>|null
     */
    public static function receipt(array $order, int $amount): ?array
    {
        $vat = self::VAT[Conf::str('yookassa_vat')] ?? null;
        if ($vat === null) {
            return null;
        }
        $mode = $amount === (int)$order['total'] ? 'full_prepayment' : ((int)$order['paid'] === 0 ? 'prepayment' : 'full_payment');
        $out = [];
        foreach (self::shares($order, $amount) as $line) {
            $out[] = ['description' => mb_substr($line['title'], 0, 128), 'quantity' => '1.00', 'amount' => ['value' => self::rub($line['sum']), 'currency' => 'RUB'],
                'vat_code' => $vat, 'payment_mode' => $mode, 'payment_subject' => $line['service'] ? 'service' : 'commodity'];
        }
        $customer = $order['email'] !== '' ? ['email' => $order['email']] : ['phone' => ltrim((string)$order['phone'], '+')];
        return ['customer' => $customer, 'items' => $out];
    }

    /**
     * Сумма по строкам заказа и доставке, пропорционально и без потерянных копеек.
     *
     * @param array<string,mixed> $order
     * @return list<array{title:string,sku:string,sum:int,service:bool}>
     */
    public static function shares(array $order, int $amount, bool $withDelivery = true): array
    {
        $items = Orders::items((int)$order['id']);
        $net = self::split((int)$order['goods'] - (int)$order['discount'] - (int)$order['bonus'], array_map(static fn(array $i): int => (int)$i['price'] * (int)$i['qty'], $items));
        $lines = [];
        foreach ($items as $n => $i) {
            $lines[] = ['title' => $i['title'] . ((int)$i['qty'] > 1 ? ' × ' . $i['qty'] : ''), 'sku' => (string)$i['sku'], 'sum' => $net[$n], 'service' => false];
        }
        if ($withDelivery && (int)$order['delivery'] > 0) {
            $lines[] = ['title' => 'Доставка', 'sku' => 'DELIVERY', 'sum' => (int)$order['delivery'], 'service' => true];
        }
        foreach (self::split($amount, array_column($lines, 'sum')) as $n => $sum) {
            $lines[$n]['sum'] = $sum;
        }
        return array_values(array_filter($lines, static fn(array $l): bool => $l['sum'] > 0));
    }

    /** @param list<int> $weights @return list<int> части, сумма которых точно равна $amount */
    public static function split(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        $out = [];
        $seen = 0;
        $given = 0;
        foreach ($weights as $w) {
            $seen += $w;
            $upTo = $total === 0 ? 0 : (int)round($amount * ($seen / $total));
            $out[] = $upTo - $given;
            $given = $upTo;
        }
        return $out;
    }

    private static function mark(int $id, string $status): void
    {
        Database::write(static fn(PDO $pdo) => $pdo->prepare("UPDATE mod_shop_b2b_payments SET status = ? WHERE id = ? AND status <> 'succeeded'")->execute([$status, $id]));
    }

    private static function rub(int $kopecks): string
    {
        return intdiv($kopecks, 100) . '.' . str_pad((string)($kopecks % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param array<string,mixed>|null $body @return array{status:int,data:array<mixed>} */
    private static function call(string $method, string $path, ?array $body = null, string $key = ''): array
    {
        $headers = ['Authorization: Basic ' . base64_encode(Conf::str('yookassa_shop') . ':' . Conf::str('yookassa_secret'))];
        if ($key !== '') {
            $headers[] = 'Idempotence-Key: ' . $key;
        }
        return Net::json($method, self::API . $path, $headers, $body, 12);
    }
}
