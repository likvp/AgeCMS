<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Actor, AdminModuleInterface, AgeCMSException, Database, Mailer, ModuleRequest, ModuleResponse, ScheduledTask, Scheduler, SitemapModuleInterface, ValidationException};

foreach (['Support', 'Catalog', 'Clients', 'Bonus', 'Cart', 'Payments', 'Delivery', 'Orders', 'OneC', 'MoySklad', 'Feed', 'Cabinet', 'Front', 'Admin'] as $file) {
    require_once __DIR__ . "/src/{$file}.php";
}

/**
 * Магазин: витрина, корзина, оплата, доставка, кабинет клиента, цены по группам, бонусы, обмен с 1С и МойСклад.
 * Сайт, админка, обмен и инструменты агента вызывают одни и те же Catalog, Orders и Payments, поэтому правила везде одинаковые.
 */
final class Module implements AdminModuleInterface, SitemapModuleInterface
{
    public function register(): void
    {
        Scheduler::on('shop_b2b', 'mail', static fn(ScheduledTask $t) => Front::sendMail((int)$t->payload['order'], (string)$t->payload['what']));
        Scheduler::on('shop_b2b', 'reset', static fn(ScheduledTask $t) => Cabinet::sendReset((int)$t->payload['client']));
        Scheduler::on('shop_b2b', 'payments', static function (): void {
            if (Payments::ready()) {
                Payments::syncPending();
                Orders::dropUnpaid();
            }
        });
        Scheduler::on('shop_b2b', 'track', static function (): void {
            if (Conf::str('cdek_id') !== '') {
                Delivery::cdekTrack();
            }
        });
        Scheduler::on('shop_b2b', 'moysklad', static function (): void {
            if (MoySklad::ready()) {
                MoySklad::sync();
            }
        });
        Scheduler::every('shop_b2b', 'payments', 'payments', 600);
        Scheduler::every('shop_b2b', 'track', 'track', 3600);
        Scheduler::every('shop_b2b', 'moysklad', 'moysklad', 900, [], ['lease' => 900]);
    }

    public function handle(ModuleRequest $request): ModuleResponse
    {
        return str_starts_with($request->path, '/api/') ? $this->api($request) : Front::handle($request);
    }

    public function handleAdmin(ModuleRequest $request, Actor $actor): ModuleResponse
    {
        return Admin::handle($request);
    }

    public function callSkill(string $skill, array $args, Actor $actor): array
    {
        return match ($skill) {
            'shop_status' => self::status(),
            'list_products' => self::listProducts($args),
            'save_products' => ['saved' => Catalog::save((array)$args['items'])],
            'list_orders' => ['orders' => Orders::export((string)($args['status'] ?? ''), 0, (int)($args['limit'] ?? 20))],
            'set_order_status' => ['order_id' => (int)$args['order_id'], 'status' => Orders::setStatus((int)$args['order_id'], (string)$args['status'], $actor->name)],
            default => throw new AgeCMSException("Unknown skill {$skill}"),
        };
    }

    public function sitemapUrls(): iterable
    {
        yield ['path' => '/katalog'];
        foreach (Database::rows('SELECT DISTINCT category_id FROM mod_shop_b2b_products WHERE active = 1 AND price > 0 AND category_id > 0 LIMIT 200') as $c) {
            yield ['path' => '/katalog/razdel/' . $c['category_id']];
        }
        foreach (Database::rows('SELECT id, updated_at FROM mod_shop_b2b_products WHERE active = 1 AND price > 0 ORDER BY updated_at DESC LIMIT 799') as $p) {
            yield ['path' => '/katalog/' . $p['id'], 'lastmod' => $p['updated_at']];
        }
    }

    /** Что настроено, а чего не хватает: с этого агент начинает работу с магазином. @return array<string,mixed> */
    private static function status(): array
    {
        $count = static fn(string $sql): int => (int)Database::value($sql);
        $delivery = array_column(Conf::pairs('delivery_own'), 0);
        foreach (['cdek_id' => 'СДЭК', 'yandex_token' => 'Яндекс Доставка', 'dostavista_token' => 'Достависта', 'dpd_key' => 'DPD'] as $key => $name) {
            if (Conf::str($key) !== '') {
                $delivery[] = $name;
            }
        }
        if (Conf::on('pochta')) {
            $delivery[] = 'Почта России';
        }
        $todo = array_keys(array_filter([
            'add products: save_products' => $count('SELECT COUNT(*) FROM mod_shop_b2b_products') === 0,
            'set at least one delivery method (setting delivery_own)' => $delivery === [],
            'set at least one payment method (YooKassa keys or pay_cash)' => Payments::methods(['inn' => '7700000000']) === [],
            'set from_postcode: carriers need it to count a price' => Conf::str('from_postcode') === '' && count($delivery) > count(Conf::pairs('delivery_own')),
            'set the sender address of mail in Settings: letters about orders and new passwords do not go out' => !Mailer::configured(),
            'set policy_url: a link to the personal data policy next to the consent' => Conf::str('policy_url') === '',
        ]));
        return [
            'products' => $count('SELECT COUNT(*) FROM mod_shop_b2b_products'), 'on_sale' => $count('SELECT COUNT(*) FROM mod_shop_b2b_products WHERE active = 1 AND price > 0'), 'clients' => $count('SELECT COUNT(*) FROM mod_shop_b2b_clients'),
            'new_orders' => $count("SELECT COUNT(*) FROM mod_shop_b2b_orders WHERE status = 'new'"), 'payment' => array_values(Payments::methods(['inn' => '7700000000'])), 'delivery' => $delivery,
            'accounting' => array_keys(array_filter(['1c' => OneC::ready(), 'moysklad' => MoySklad::ready()])), 'bonuses' => Bonus::on(), 'todo' => $todo,
        ];
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private static function listProducts(array $args): array
    {
        $group = (string)($args['price_group'] ?? '');
        $found = Catalog::find($group, 0, (string)($args['query'] ?? ''), (int)($args['page'] ?? 1), 50);
        return ['total' => $found['total'], 'products' => array_map(static fn(array $p): array => [
            'id' => (int)$p['id'], 'sku' => $p['sku'], 'title' => $p['title'], 'category' => implode(' / ', array_column(Catalog::path((int)$p['category_id']), 'title')),
            'price' => $p['price'] / 100, 'stock' => (int)$p['stock'], 'attrs' => Catalog::attrs($p), 'url' => '/katalog/' . $p['id'],
        ], $found['items'])];
    }

    private function api(ModuleRequest $request): ModuleResponse
    {
        $name = substr($request->path, strlen('/api/shop/v1/'));
        if ($name === '1c') {
            return OneC::handle($request);
        }
        if ($name === 'yml') {
            return ModuleResponse::text(Feed::yml(), 200, 'application/xml');
        }
        if ($name === 'yookassa') {
            return Payments::webhook($request->body) ? ModuleResponse::json(['ok' => true]) : ModuleResponse::json(['ok' => false], 400);
        }
        // Своя учётная система: присылает товары, цены и остатки, забирает заказы с номером больше after.
        $key = Conf::str('api_key');
        if (strlen($key) < 32 || !hash_equals('Bearer ' . $key, $request->header('authorization'))) {
            return ModuleResponse::json(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        if ($name === 'orders') {
            return ModuleResponse::json(['ok' => true, 'orders' => Orders::export('', max(0, (int)($request->query['after'] ?? 0)), 100, true)]);
        }
        try {
            return ModuleResponse::json(['ok' => true, 'saved' => Catalog::save((array)($request->body['items'] ?? []))]);
        } catch (ValidationException $e) {
            return ModuleResponse::json(['ok' => false, 'error' => 'invalid', 'message' => $e->getMessage()], 422);
        }
    }
}
