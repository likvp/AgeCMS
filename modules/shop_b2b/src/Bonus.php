<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, ValidationException};
use PDO;

/**
 * Бонусы, приглашения и накопительная скидка. Один бонус это один рубль, в базе копейками. Остаток не хранится:
 * это сумма движений, поэтому всегда видно, откуда он взялся.
 */
final class Bonus
{
    public const REASONS = ['cashback' => 'за покупку', 'referral' => 'за приглашённого', 'spend' => 'оплата заказа', 'return' => 'возврат при отмене', 'manual' => 'от магазина'];

    public static function on(): bool
    {
        return Conf::int('bonus_percent') > 0 || Conf::int('referral_percent') > 0;
    }

    public static function balance(int $clientId): int
    {
        return $clientId === 0 ? 0 : (int)Database::value('SELECT COALESCE(SUM(amount), 0) FROM mod_shop_b2b_bonuses WHERE client_id = ?', [$clientId]);
    }

    /** @return list<array<string,mixed>> */
    public static function history(int $clientId): array
    {
        return Database::rows('SELECT * FROM mod_shop_b2b_bonuses WHERE client_id = ? ORDER BY id DESC LIMIT 100', [$clientId]);
    }

    public static function add(PDO $pdo, int $clientId, int $orderId, string $reason, int $amount): void
    {
        if ($clientId > 0 && $amount !== 0) {
            $pdo->prepare('INSERT OR IGNORE INTO mod_shop_b2b_bonuses (client_id, order_id, reason, amount, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$clientId, $orderId, $reason, $amount, ag_now()]);
        }
    }

    /** Начислить или списать вручную. */
    public static function manual(int $clientId, int $kopecks): void
    {
        if ($kopecks < 0 && self::balance($clientId) + $kopecks < 0) {
            throw new ValidationException(['Столько бонусов у клиента нет']);
        }
        Database::write(static fn(PDO $pdo) => self::add($pdo, $clientId, 0, 'manual', $kopecks));
    }

    /** Сколько бонусов можно потратить на товары этой суммы, целыми рублями. */
    public static function allowed(int $clientId, int $goods): int
    {
        return $clientId === 0 ? 0 : intdiv(max(0, min(self::balance($clientId), intdiv($goods * Conf::int('bonus_max'), 100))), 100) * 100;
    }

    /**
     * Накопительная скидка в процентах по сумме выполненных заказов. Клиенту с группой цен не даётся: у него уже своя цена.
     *
     * @param array<string,mixed>|null $client
     */
    public static function discountPercent(?array $client): int
    {
        if ($client === null || $client['price_group'] !== '') {
            return 0;
        }
        $levels = Conf::pairs('discounts');
        $spent = $levels === [] ? 0 : self::spent((int)$client['id']);
        $percent = 0;
        foreach ($levels as [$from, $value]) {
            if ($spent >= (int)preg_replace('/\D+/', '', $from) * 100) {
                $percent = max($percent, min(90, (int)$value));
            }
        }
        return $percent;
    }

    public static function spent(int $clientId): int
    {
        return (int)Database::value("SELECT COALESCE(SUM(goods - discount - bonus), 0) FROM mod_shop_b2b_orders WHERE client_id = ? AND status = 'done'", [$clientId]);
    }

    /** Начисления по выполненному заказу: покупателю и тому, кто его пригласил (только за первый заказ). @param array<string,mixed> $order */
    public static function reward(PDO $pdo, array $order): void
    {
        $sum = (int)$order['goods'] - (int)$order['discount'] - (int)$order['bonus'];
        self::add($pdo, (int)$order['client_id'], (int)$order['id'], 'cashback', intdiv($sum * Conf::int('bonus_percent'), 100));
        $referrer = (int)$order['referrer_id'];
        if ($referrer === 0 || $referrer === (int)$order['client_id'] || Database::value('SELECT phone FROM mod_shop_b2b_clients WHERE id = ?', [$referrer]) === $order['phone']) {
            return;
        }
        $before = Database::value("SELECT 1 FROM mod_shop_b2b_orders WHERE status = 'done' AND id <> ? AND (phone = ? OR (client_id > 0 AND client_id = ?))", [$order['id'], $order['phone'], $order['client_id']]);
        if (!$before) {
            self::add($pdo, $referrer, (int)$order['id'], 'referral', intdiv($sum * Conf::int('referral_percent'), 100));
        }
    }

    /** @return array{invited:int,orders:int,earned:int} */
    public static function referrals(int $clientId): array
    {
        return [
            'invited' => (int)Database::value('SELECT COUNT(*) FROM mod_shop_b2b_clients WHERE referrer_id = ?', [$clientId]),
            'orders' => (int)Database::value("SELECT COUNT(*) FROM mod_shop_b2b_orders WHERE referrer_id = ? AND status = 'done'", [$clientId]),
            'earned' => (int)Database::value("SELECT COALESCE(SUM(amount), 0) FROM mod_shop_b2b_bonuses WHERE client_id = ? AND reason = 'referral'", [$clientId]),
        ];
    }

    /** Чей это код приглашения: номер клиента или 0. */
    public static function byCode(string $code): int
    {
        return preg_match('/^[a-f0-9]{10}$/', $code) === 1 ? (int)Database::value('SELECT id FROM mod_shop_b2b_clients WHERE ref_code = ? AND blocked = 0', [$code]) : 0;
    }
}
