<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Database, Mailer, ModuleRequest, ModuleResponse, Seo, ValidationException};

/** Кабинет клиента: вход, регистрация, новый пароль, свои цены, заказы, бонусы, приглашения. */
final class Cabinet
{
    private const PER_PAGE = 50;

    public static function handle(ModuleRequest $request): ModuleResponse
    {
        $path = $request->path;
        if ($path === '/kabinet/vosstanovlenie') {
            return self::forgot($request);
        }
        if (str_starts_with($path, '/kabinet/novyy-parol/')) {
            return self::newPassword($request);
        }
        $client = Clients::current($request);
        if ($path === '/kabinet/vhod' || $path === '/kabinet/registraciya') {
            return $client !== null ? ModuleResponse::redirect('/kabinet') : self::entry($request);
        }
        if ($path === '/kabinet/vyhod') {
            Clients::logout($request);
            return ModuleResponse::redirect('/kabinet/vhod')->withoutCookie('sid');
        }
        if ($client === null) {
            return ModuleResponse::redirect('/kabinet/vhod');
        }
        return $path === '/kabinet/price' ? self::price($request, $client) : self::home($client);
    }

    private static function entry(ModuleRequest $request): ModuleResponse
    {
        $open = Conf::on('registration');
        $signup = $request->path === '/kabinet/registraciya';
        if ($signup && !$open) {
            return Front::page('Регистрация', '<h1>Регистрация закрыта</h1><p>Кабинет заводит менеджер.</p>', 404);
        }
        $body = $request->body;
        $error = '';
        if ($request->method === 'POST') {
            $email = Front::text($body, 'email');
            $password = Front::text($body, 'password');
            try {
                if ($signup && Front::text($body, 'consent') !== '1') {
                    throw new ValidationException(['Нужно согласие на обработку персональных данных']);
                }
                $token = $signup
                    ? Clients::startSession(Clients::create($email, $password, Front::text($body, 'company'), Front::text($body, 'inn'), '', Front::text($body, 'phone'), Bonus::byCode($request->cookie('ref'))))
                    : Clients::login($email, $password);
                if ($token !== null) {
                    return ModuleResponse::redirect('/kabinet')->withCookie('sid', $token, Clients::sessionTtl());
                }
                $error = 'Почта или пароль не подошли. После пяти ошибок вход закрывается на 15 минут.';
            } catch (ValidationException $e) {
                $error = $e->getMessage();
            }
        }
        $title = $signup ? 'Регистрация' : 'Вход в кабинет';
        $policy = Conf::str('policy_url');
        $html = "<h1>{$title}</h1>" . Front::alert($error) . '<form class="lead-form" method="post">' . ag_module_form_fields()
            . ($signup ? Front::input('company', 'Компания или имя', Front::text($body, 'company'), 'required maxlength="150" autocomplete="organization"') . Front::input('inn', 'ИНН, если покупает компания', Front::text($body, 'inn'), 'inputmode="numeric" maxlength="12"')
                . Front::input('phone', 'Телефон', Front::text($body, 'phone'), 'type="tel" maxlength="25" autocomplete="tel"') : '')
            . Front::input('email', 'Почта', Front::text($body, 'email'), 'type="email" required autocomplete="email"')
            . Front::input('password', 'Пароль' . ($signup ? ', от 10 знаков' : ''), '', 'type="password" required autocomplete="' . ($signup ? 'new-password' : 'current-password') . '"')
            . ($signup ? '<label class="choice"><input type="checkbox" name="consent" value="1" required> <span>Согласен на обработку персональных данных' . ($policy === '' ? '' : ', <a href="' . ag_e($policy) . '">политика</a>') . '</span></label>' : '')
            . '<button class="btn" type="submit">' . ($signup ? 'Создать кабинет' : 'Войти') . '</button></form><p>'
            . ($signup ? '<a href="/kabinet/vhod">Уже есть кабинет</a>' : '<a href="/kabinet/vosstanovlenie">Забыли пароль?</a>' . ($open ? ' · <a href="/kabinet/registraciya">Регистрация</a>' : '')) . '</p>';
        return Front::page($title, $html, $error === '' ? 200 : 422);
    }

    private static function forgot(ModuleRequest $request): ModuleResponse
    {
        if (!Mailer::configured()) {
            return Front::page('Новый пароль', '<h1>Новый пароль</h1><p>Письма с сайта сейчас не отправляются. Позвоните нам, менеджер откроет доступ.</p>');
        }
        if ($request->method === 'POST') {
            Clients::askReset(Front::text($request->body, 'email'));
            return Front::page('Новый пароль', '<h1>Проверьте почту</h1><p>Если кабинет с этой почтой есть, письмо со ссылкой придёт в течение нескольких минут. Ссылка работает один час.</p>');
        }
        return Front::page('Новый пароль', '<h1>Новый пароль</h1><form class="lead-form" method="post">' . ag_module_form_fields() . Front::input('email', 'Почта, с которой вы входите', '', 'type="email" required autocomplete="email"') . '<button class="btn" type="submit">Прислать ссылку</button></form>');
    }

    private static function newPassword(ModuleRequest $request): ModuleResponse
    {
        $error = '';
        if ($request->method === 'POST') {
            try {
                Clients::reset($request->param('token'), Front::text($request->body, 'password'));
                return Front::page('Пароль изменён', '<h1>Пароль изменён</h1><p><a class="btn" href="/kabinet/vhod">Войти</a></p>');
            } catch (ValidationException $e) {
                $error = $e->getMessage();
            }
        }
        return Front::page('Новый пароль', '<h1>Новый пароль</h1>' . Front::alert($error) . '<form class="lead-form" method="post">' . ag_module_form_fields() . Front::input('password', 'Новый пароль, от 10 знаков', '', 'type="password" required autocomplete="new-password"')
            . '<button class="btn" type="submit">Сохранить</button></form><p><a href="/kabinet/vosstanovlenie">Запросить новую ссылку</a></p>', $error === '' ? 200 : 422);
    }

    /** Задача «reset»: ключ рождается здесь, в расписании его нет. */
    public static function sendReset(int $clientId): void
    {
        $email = Database::value('SELECT email FROM mod_shop_b2b_clients WHERE id = ? AND blocked = 0', [$clientId]);
        if ($email) {
            Mailer::send((string)$email, 'Новый пароль для кабинета', "Чтобы задать новый пароль, откройте ссылку:\n" . Seo::siteUrl() . '/kabinet/novyy-parol/' . Clients::resetToken($clientId) . "\n\nСсылка работает один час и один раз. Если вы не просили пароль, ничего не делайте.");
        }
    }

    /** @param array<string,mixed> $client */
    private static function home(array $client): ModuleResponse
    {
        $id = (int)$client['id'];
        $orders = '';
        foreach (Database::rows('SELECT id, access, status, total, paid, created_at FROM mod_shop_b2b_orders WHERE client_id = ? ORDER BY id DESC LIMIT 100', [$id]) as $o) {
            $orders .= '<tr><td><a href="/zakaz/' . $o['access'] . '">№ ' . $o['id'] . '</a></td><td>' . ag_e(implode('.', array_reverse(explode('-', substr((string)$o['created_at'], 0, 10))))) . '</td><td>' . Catalog::money((int)$o['total']) . '</td><td>' . Orders::STATUSES[$o['status']] . '</td></tr>';
        }
        $html = '<h1>' . ag_e($client['company']) . '</h1><p><a class="btn" href="/kabinet/price">Заказать по прайсу</a></p>';
        $percent = Bonus::discountPercent($client);
        if ($percent > 0 || Conf::pairs('discounts') !== []) {
            $html .= '<h2>Скидка</h2><p>' . ((string)$client['price_group'] !== '' ? 'У вас свои цены, они уже в прайсе.' : "Сейчас {$percent}%. Выполнено заказов на " . Catalog::money(Bonus::spent($id)) . '.') . '</p>';
        }
        if (Bonus::on()) {
            $moves = '';
            foreach (Bonus::history($id) as $b) {
                $moves .= '<li>' . ag_e(implode('.', array_reverse(explode('-', substr((string)$b['created_at'], 0, 10))))) . ': ' . ((int)$b['amount'] > 0 ? '+' : '-') . intdiv(abs((int)$b['amount']), 100) . ', ' . (Bonus::REASONS[$b['reason']] ?? '') . ((int)$b['order_id'] > 0 && $b['reason'] !== 'referral' ? ', заказ № ' . $b['order_id'] : '') . '</li>';
            }
            $html .= '<h2>Бонусы: ' . intdiv(Bonus::balance($id), 100) . '</h2><p>Один бонус это один рубль при следующем заказе.</p>' . ($moves === '' ? '' : "<ul>{$moves}</ul>");
        }
        if (Conf::int('referral_percent') > 0) {
            $r = Bonus::referrals($id);
            $html .= '<h2>Пригласите друга</h2><p>С первого заказа друга вам вернётся ' . Conf::int('referral_percent') . '% бонусами. Ваша ссылка:<br><code>' . ag_e(Seo::siteUrl() . '/r/' . $client['ref_code']) . '</code></p>'
                . "<p>Пришли по ссылке: {$r['invited']}, выполнено их заказов: {$r['orders']}, начислено бонусов: " . intdiv($r['earned'], 100) . '</p>';
        }
        return Front::page('Кабинет', $html . '<h2>Мои заказы</h2>' . ($orders === '' ? '<p>Заказов пока нет.</p>' : Front::table(['Заказ', 'Дата', 'Сумма', 'Статус'], $orders))
            . '<form method="post" action="/kabinet/vyhod">' . ag_module_form_fields() . '<button class="btn" type="submit">Выйти</button></form>');
    }

    /** Прайс для закупщика: своя цена, остаток и количество сразу по многим товарам. @param array<string,mixed> $client */
    private static function price(ModuleRequest $request, array $client): ModuleResponse
    {
        $query = Front::text($request->query, 'q');
        $page = max(1, (int)Front::text($request->query, 'page'));
        $found = Catalog::find((string)$client['price_group'], 0, $query, $page, self::PER_PAGE);
        $rows = '';
        foreach ($found['items'] as $p) {
            $own = (int)$p['price'] < (int)$p['retail'] ? ' <s>' . Catalog::money((int)$p['retail']) . '</s>' : '';
            $rows .= '<tr><td><a href="/katalog/' . $p['id'] . '">' . ag_e($p['title']) . '</a><br><small>' . ag_e($p['sku']) . '</small></td><td>' . Catalog::money((int)$p['price']) . $own . '</td><td>' . (int)$p['stock'] . '</td>'
                . '<td><input class="qty" type="number" min="0" max="' . max(0, (int)$p['stock']) . '" name="qty[' . $p['id'] . ']" aria-label="Количество: ' . ag_e($p['title']) . '"></td></tr>';
        }
        return Front::page('Прайс', '<h1>Прайс</h1><p><a href="/kabinet">Кабинет</a> · <a href="/korzina">Корзина</a></p><form class="search-form" method="get"><input type="search" name="q" value="' . ag_e($query) . '" aria-label="Поиск по прайсу" placeholder="Название или артикул"><button class="btn" type="submit">Найти</button></form>'
            . ($rows === '' ? '<p>Ничего не нашлось.</p>' : '<form class="lead-form" method="post" action="/korzina">' . ag_module_form_fields() . '<input type="hidden" name="add" value="1">' . Front::table(['Товар', 'Ваша цена', 'Остаток', 'Сколько'], $rows) . '<button class="btn" type="submit">В корзину</button></form>')
            . Front::pager('/kabinet/price', $query, $page, $found['total'], self::PER_PAGE), 200, true);
    }
}
