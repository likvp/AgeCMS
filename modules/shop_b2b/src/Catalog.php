<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, ModuleUpload, ValidationException};
use PDO;

/** Товары, разделы, остатки, цены и наборы. Деньги в базе целыми копейками, вес в граммах. */
final class Catalog
{
    public const PER_PAGE = 24;
    private const COLUMNS = ['sku', 'ext_id', 'ext_type', 'title', 'category_id', 'grp', 'attrs', 'description', 'image', 'price', 'stock', 'weight', 'active'];
    /** Остаток набора: сколько комплектов собирается из остатков его частей. */
    private const STOCK = 'CASE WHEN EXISTS (SELECT 1 FROM mod_shop_b2b_kits k WHERE k.kit_id = p.id)
        THEN (SELECT MIN(c.stock / k.qty) FROM mod_shop_b2b_kits k JOIN mod_shop_b2b_products c ON c.id = k.product_id WHERE k.kit_id = p.id) ELSE p.stock END';
    /** Товар без цены (обмен ещё не прислал) на сайте не виден. */
    private const ON_SALE = 'p.active = 1 AND p.price > 0';

    private static function select(): string
    {
        return 'SELECT p.*, ' . self::STOCK . ' AS stock, p.price AS retail, COALESCE(g.price, p.price) AS price
            FROM mod_shop_b2b_products p LEFT JOIN mod_shop_b2b_prices g ON g.product_id = p.id AND g.price_group = ? ';
    }

    /**
     * Товары в продаже. У товара без цены для группы действует розничная.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function find(string $group = '', int $category = 0, string $query = '', int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $where = self::ON_SALE;
        $params = [];
        if ($category > 0) {
            $ids = self::branch($category);
            $where .= ' AND p.category_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = $ids;
        }
        foreach (array_slice(preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $word) {
            $where .= " AND p.search LIKE ? ESCAPE '\\'";
            $params[] = '%' . addcslashes($word, '\\%_') . '%';
        }
        return [
            'items' => Database::rows(self::select() . "WHERE {$where} ORDER BY p.title, p.id LIMIT {$perPage} OFFSET " . (max(1, $page) - 1) * $perPage, [$group, ...$params]),
            'total' => (int)Database::value("SELECT COUNT(*) FROM mod_shop_b2b_products p WHERE {$where}", $params),
        ];
    }

    /** @return array<string,mixed>|null */
    public static function one(int $id, string $group = ''): ?array
    {
        return Database::row(self::select() . 'WHERE p.id = ? AND ' . self::ON_SALE, [$group, $id]);
    }

    /** Другие варианты того же товара (цвет, размер). @param array<string,mixed> $product @return list<array<string,mixed>> */
    public static function variants(array $product): array
    {
        return $product['grp'] === '' ? [] : Database::rows(self::select() . 'WHERE p.grp = ? AND p.id <> ? AND ' . self::ON_SALE . ' ORDER BY p.title LIMIT 100', ['', $product['grp'], $product['id']]);
    }

    /** Что списывать со склада при продаже одной штуки: сам товар или части набора. @return array<int,int> */
    public static function parts(int $id): array
    {
        $parts = [];
        foreach (Database::rows('SELECT product_id, qty FROM mod_shop_b2b_kits WHERE kit_id = ?', [$id]) as $k) {
            $parts[(int)$k['product_id']] = (int)$k['qty'];
        }
        return $parts ?: [$id => 1];
    }

    /** @return list<array<string,mixed>> */
    public static function kit(int $id): array
    {
        return Database::rows('SELECT c.id, c.sku, c.title, k.qty FROM mod_shop_b2b_kits k JOIN mod_shop_b2b_products c ON c.id = k.product_id WHERE k.kit_id = ? ORDER BY c.title', [$id]);
    }

    /** @return list<array{place:string,qty:int}> */
    public static function places(int $id): array
    {
        return Database::rows('SELECT place, qty FROM mod_shop_b2b_stocks WHERE product_id = ? ORDER BY place', [$id]);
    }

    /** @return array<string,string> */
    public static function attrs(array $product): array
    {
        return array_map('strval', (array)json_decode((string)$product['attrs'], true));
    }

    // Разделы

    /** @return array<int,array<string,mixed>> */
    public static function categories(): array
    {
        return array_column(Database::rows('SELECT * FROM mod_shop_b2b_categories ORDER BY title'), null, 'id');
    }

    /** Раздел и все вложенные. @return list<int> */
    public static function branch(int $id): array
    {
        $children = [];
        foreach (self::categories() as $c) {
            $children[$c['parent_id']][] = (int)$c['id'];
        }
        $out = [];
        $queue = [$id];
        while ($queue !== [] && count($out) < 900) {
            $next = (int)array_shift($queue);
            if (!in_array($next, $out, true)) {
                $out[] = $next;
                array_push($queue, ...($children[$next] ?? []));
            }
        }
        return $out;
    }

    /** От корня до раздела. @return list<array<string,mixed>> */
    public static function path(int $id): array
    {
        $all = self::categories();
        $out = [];
        while (isset($all[$id]) && count($out) < 10) {
            array_unshift($out, $all[$id]);
            $id = (int)$all[$id]['parent_id'];
        }
        return $out;
    }

    /** Номер раздела по пути «Одежда / Футболки»; чего нет, создаётся. */
    public static function category(PDO $pdo, string $path): int
    {
        $parent = 0;
        foreach (array_slice(array_filter(array_map('trim', explode('/', $path)), static fn(string $s): bool => $s !== ''), 0, 6) as $title) {
            $title = mb_substr($title, 0, 100);
            $id = Database::value('SELECT id FROM mod_shop_b2b_categories WHERE parent_id = ? AND title = ?', [$parent, $title]);
            if (!$id) {
                $pdo->prepare('INSERT INTO mod_shop_b2b_categories (parent_id, title) VALUES (?, ?)')->execute([$parent, $title]);
                $id = $pdo->lastInsertId();
            }
            $parent = (int)$id;
        }
        return $parent;
    }

    // Запись

    /**
     * Добавить или обновить по артикулу. Всё или ничего: ошибка в одной строке отменяет весь список.
     *
     * @param array<mixed> $items
     */
    public static function save(array $items): int
    {
        if ($items === [] || count($items) > 500) {
            throw new ValidationException(['items: от 1 до 500 товаров']);
        }
        return Database::write(static function (PDO $pdo) use ($items): int {
            $ids = [];
            foreach (array_values($items) as $i => $item) {
                $fail = static fn(string $text) => throw new ValidationException(["items[{$i}]: {$text}"]);
                $text = static fn(string $key, int $max): ?string => !is_array($item) || !is_scalar($item[$key] ?? null) ? null
                    : (mb_strlen(trim((string)$item[$key])) > $max ? $fail("{$key} до {$max} знаков") : trim((string)$item[$key]));
                $sku = (string)$text('sku', 60);
                if ($sku === '') {
                    $fail('нужен артикул sku');
                }
                $old = Database::row('SELECT id, title, price FROM mod_shop_b2b_products WHERE sku = ?', [$sku]);
                $f = ['sku' => $sku];
                foreach (['title' => 200, 'description' => 20000, 'image' => 500] as $key => $max) {
                    if ($text($key, $max) !== null) {
                        $f[$key] = $text($key, $max);
                    }
                }
                if (($f['title'] ?? $old['title'] ?? '') === '') {
                    $fail('новому товару нужно название title');
                }
                if (isset($f['image']) && $f['image'] !== '' && preg_match('~^(/assets/uploads/|https://)[^\s"\'<>]+$~', $f['image']) !== 1) {
                    $fail('image это адрес https:// или картинка сайта /assets/uploads/...');
                }
                if (isset($item['price'])) {
                    $f['price'] = self::kopecks($item['price'], "items[{$i}]: price");
                } elseif ($old === null) {
                    $fail('новому товару нужна цена price');
                }
                foreach (['stock' => 10_000_000, 'weight' => 1_000_000] as $key => $max) {
                    if (isset($item[$key])) {
                        $f[$key] = filter_var($item[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
                        if ($f[$key] === false) {
                            $fail("{$key} целое число от 0");
                        }
                    }
                }
                if (isset($item['active'])) {
                    $f['active'] = (int)(bool)$item['active'];
                }
                if ($text('category', 600) !== null) {
                    $f['category_id'] = self::category($pdo, (string)$text('category', 600));
                }
                if ($text('variants_of', 60) !== null) {
                    $f['grp'] = (string)$text('variants_of', 60);
                }
                if (isset($item['attrs'])) {
                    if (!is_array($item['attrs']) || count($item['attrs']) > 50 || array_filter($item['attrs'], static fn(mixed $v): bool => !is_scalar($v)) !== []) {
                        $fail('attrs это «свойство: значение», до 50 штук');
                    }
                    $f['attrs'] = array_map(static fn(mixed $v): string => mb_substr(trim((string)$v), 0, 300), $item['attrs']);
                }
                $id = self::put($pdo, $old === null ? null : (int)$old['id'], $f);
                $ids[] = [$id, $item, $i];
                foreach ((array)($item['prices'] ?? []) as $group => $value) {
                    if (!self::groupValid((string)$group)) {
                        $fail('группа цен это латиница, цифры, _ и -, до 30 знаков');
                    }
                    self::price($pdo, $id, (string)$group, $value === null ? null : self::kopecks($value, "items[{$i}]: prices.{$group}"));
                }
                if (isset($item['stocks'])) {
                    self::stocks($pdo, $id, array_map('intval', (array)$item['stocks']));
                }
            }
            // Наборы после всех товаров: часть набора может стоять в списке ниже самого набора.
            foreach ($ids as [$id, $item, $i]) {
                if (isset($item['kit'])) {
                    self::saveKit($pdo, $id, (array)$item['kit'], "items[{$i}]: ");
                }
            }
            return count($items);
        });
    }

    /** @param array<mixed> $parts артикул => количество; пустой список превращает набор в обычный товар */
    private static function saveKit(PDO $pdo, int $id, array $parts, string $where): void
    {
        $pdo->prepare('DELETE FROM mod_shop_b2b_kits WHERE kit_id = ?')->execute([$id]);
        if ($parts !== [] && Database::value('SELECT 1 FROM mod_shop_b2b_kits WHERE product_id = ?', [$id])) {
            throw new ValidationException([$where . 'этот товар сам входит в набор']);
        }
        foreach ($parts as $sku => $qty) {
            $part = Database::value('SELECT id FROM mod_shop_b2b_products WHERE sku = ?', [(string)$sku]);
            $qty = filter_var($qty, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
            if (!$part || $qty === false || (int)$part === $id || Database::value('SELECT 1 FROM mod_shop_b2b_kits WHERE kit_id = ?', [$part])) {
                throw new ValidationException([$where . "часть набора «{$sku}»: нужен артикул обычного товара и количество от 1"]);
            }
            $pdo->prepare('INSERT INTO mod_shop_b2b_kits (kit_id, product_id, qty) VALUES (?, ?, ?)')->execute([$id, $part, $qty]);
        }
    }

    /** Записать уже проверенные поля. Поля, которых нет в списке, не меняются. @param array<string,mixed> $f */
    public static function put(PDO $pdo, ?int $id, array $f): int
    {
        $f = array_intersect_key($f, array_flip(self::COLUMNS));
        if (isset($f['attrs']) && is_array($f['attrs'])) {
            $f['attrs'] = (string)json_encode((object)$f['attrs'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $f['updated_at'] = ag_now();
        if ($id === null) {
            $pdo->prepare('INSERT INTO mod_shop_b2b_products (' . implode(', ', array_keys($f)) . ') VALUES (' . implode(', ', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
            $id = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE mod_shop_b2b_products SET ' . implode(', ', array_map(static fn(string $k): string => "{$k} = ?", array_keys($f))) . ' WHERE id = ?')->execute([...array_values($f), $id]);
        }
        if (isset($f['title']) || isset($f['sku'])) {
            // Поиск SQLite не знает больших и малых русских букв, поэтому строка для поиска готовится здесь.
            $p = Database::row('SELECT title, sku FROM mod_shop_b2b_products WHERE id = ?', [$id]);
            $pdo->prepare('UPDATE mod_shop_b2b_products SET search = ? WHERE id = ?')->execute([mb_strtolower($p['title'] . ' ' . $p['sku']), $id]);
        }
        return $id;
    }

    /** Убрать файл прежнего фото, если его больше никто не показывает. */
    public static function dropImage(string $url): void
    {
        if ($url !== '' && !Database::value('SELECT 1 FROM mod_shop_b2b_products WHERE image = ?', [$url])) {
            ModuleUpload::deleteMedia('shop_b2b', $url);
        }
    }

    /** Цена группы; null убирает её. */
    public static function price(PDO $pdo, int $id, string $group, ?int $kopecks): void
    {
        $pdo->prepare('DELETE FROM mod_shop_b2b_prices WHERE product_id = ? AND price_group = ?')->execute([$id, $group]);
        if ($kopecks !== null) {
            $pdo->prepare('INSERT INTO mod_shop_b2b_prices (product_id, price_group, price) VALUES (?, ?, ?)')->execute([$id, $group, $kopecks]);
        }
    }

    /** Остатки по магазинам и складам: показываются на карточке, заказ списывает общий остаток. @param array<string,int> $places */
    public static function stocks(PDO $pdo, int $id, array $places): void
    {
        $pdo->prepare('DELETE FROM mod_shop_b2b_stocks WHERE product_id = ?')->execute([$id]);
        foreach ($places as $place => $qty) {
            $pdo->prepare('INSERT INTO mod_shop_b2b_stocks (product_id, place, qty) VALUES (?, ?, ?)')->execute([$id, mb_substr((string)$place, 0, 100), max(0, $qty)]);
        }
    }

    /** Артикул для товара из обмена: в учётной системе он бывает пустым и повторяется. */
    public static function freeSku(string $sku, string $extId, ?int $own = null): string
    {
        $sku = mb_substr(trim($sku), 0, 50);
        $sku = $sku === '' ? mb_substr($extId, 0, 50) : $sku;
        $owner = Database::value('SELECT id FROM mod_shop_b2b_products WHERE sku = ?', [$sku]);
        return !$owner || (int)$owner === $own ? $sku : $sku . '-' . substr(sha1($extId), 0, 8);
    }

    public static function groupValid(string $group): bool
    {
        return preg_match('/^[a-z0-9_-]{1,30}$/', $group) === 1;
    }

    public static function money(int $kopecks): string
    {
        return number_format($kopecks / 100, $kopecks % 100 === 0 ? 0 : 2, ',', ' ') . ' ₽';
    }

    public static function kopecks(mixed $value, string $what): int
    {
        $value = is_string($value) ? str_replace([' ', "\u{a0}", ','], ['', '', '.'], $value) : $value;
        if (!is_numeric($value) || $value < 0 || $value > 100_000_000) {
            throw new ValidationException(["{$what}: сумма в рублях от 0"]);
        }
        return (int)round((float)$value * 100);
    }
}
