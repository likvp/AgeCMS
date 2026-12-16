<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, ModuleRequest, Security};
use PDO;

/** Корзина на сервере: в cookie только случайный ключ, цены считаются заново при каждом показе. */
final class Cart
{
    public const TTL = 30 * 86400;
    private const MAX_LINES = 200;

    /** Ключ из cookie или новый. */
    public static function token(ModuleRequest $request): string
    {
        $token = $request->cookie('cart');
        return preg_match('/^[A-Za-z0-9_-]{30,64}$/', $token) === 1 ? $token : Security::token();
    }

    /** Поставить количество; $add прибавляет к тому, что есть. @param array<mixed> $qty номер товара => количество */
    public static function put(string $token, array $qty, bool $add): void
    {
        $id = Security::hashToken($token);
        Database::write(static function (PDO $pdo) use ($id, $qty, $add): void {
            $pdo->prepare('DELETE FROM mod_shop_b2b_cart_items WHERE cart_id IN (SELECT id FROM mod_shop_b2b_carts WHERE updated_at < ?)')->execute([time() - self::TTL]);
            $pdo->prepare('DELETE FROM mod_shop_b2b_carts WHERE updated_at < ?')->execute([time() - self::TTL]);
            self::touch($pdo, $id);
            foreach (array_slice($qty, 0, self::MAX_LINES * 2, true) as $product => $n) {
                if (!is_scalar($n) || (string)$n === '' || !Database::value('SELECT 1 FROM mod_shop_b2b_products WHERE id = ?', [(int)$product])) {
                    continue;
                }
                $n = max(0, min(100_000, (int)$n)) + ($add ? (int)Database::value('SELECT qty FROM mod_shop_b2b_cart_items WHERE cart_id = ? AND product_id = ?', [$id, (int)$product]) : 0);
                $pdo->prepare('DELETE FROM mod_shop_b2b_cart_items WHERE cart_id = ? AND product_id = ?')->execute([$id, (int)$product]);
                if ($n > 0 && (int)Database::value('SELECT COUNT(*) FROM mod_shop_b2b_cart_items WHERE cart_id = ?', [$id]) < self::MAX_LINES) {
                    $pdo->prepare('INSERT INTO mod_shop_b2b_cart_items (cart_id, product_id, qty) VALUES (?, ?, ?)')->execute([$id, (int)$product, min(100_000, $n)]);
                }
            }
        });
    }

    /** Товары корзины с ценами клиента. Снятые с продажи сами исчезают. @return list<array<string,mixed>> */
    public static function lines(string $token, string $group): array
    {
        $out = [];
        foreach (Database::rows('SELECT product_id, qty FROM mod_shop_b2b_cart_items WHERE cart_id = ? ORDER BY product_id', [Security::hashToken($token)]) as $row) {
            $product = Catalog::one((int)$row['product_id'], $group);
            if ($product !== null) {
                $out[] = ['qty' => (int)$row['qty']] + $product;
            }
        }
        return $out;
    }

    /** Куда везти. Адрес хранится здесь, а не в адресной строке. */
    public static function address(string $token, string $city, string $postcode, string $address): void
    {
        $id = Security::hashToken($token);
        Database::write(static function (PDO $pdo) use ($id, $city, $postcode, $address): void {
            self::touch($pdo, $id);
            $pdo->prepare('UPDATE mod_shop_b2b_carts SET city = ?, postcode = ?, address = ? WHERE id = ?')
                ->execute([mb_substr(trim($city), 0, 100), preg_match('/^\d{6}$/', trim($postcode)) === 1 ? trim($postcode) : '', mb_substr(trim($address), 0, 250), $id]);
        });
    }

    /** @return array{city:string,postcode:string,address:string} */
    public static function place(string $token): array
    {
        return Database::row('SELECT city, postcode, address FROM mod_shop_b2b_carts WHERE id = ?', [Security::hashToken($token)]) ?? ['city' => '', 'postcode' => '', 'address' => ''];
    }

    public static function clear(string $token): void
    {
        Database::write(static fn(PDO $pdo) => $pdo->prepare('DELETE FROM mod_shop_b2b_cart_items WHERE cart_id = ?')->execute([Security::hashToken($token)]));
    }

    private static function touch(PDO $pdo, string $id): void
    {
        $pdo->prepare('INSERT OR IGNORE INTO mod_shop_b2b_carts (id, updated_at) VALUES (?, ?)')->execute([$id, time()]);
        $pdo->prepare('UPDATE mod_shop_b2b_carts SET updated_at = ? WHERE id = ?')->execute([time(), $id]);
    }
}
