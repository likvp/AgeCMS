<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{Auth, Database, ModuleRequest, ModuleResponse, Seo, ValidationException};

/** Страницы админки на готовых классах ядра. Вход, права и CSRF проверяет ядро. */
final class Admin
{
    private const BASE = '/admin/m/shop_b2b';
    private const PER_PAGE = 100;
    private const COLORS = ['new' => 'warn', 'confirmed' => 'info', 'shipped' => 'info', 'done' => 'ok', 'cancelled' => 'err'];

    public static function handle(ModuleRequest $request): ModuleResponse
    {
        $page = trim(substr($request->path, strlen(self::BASE)), '/') ?: 'orders';
        $notice = '';
        if ($request->method === 'POST') {
            $post = array_map(static fn(mixed $v): string => is_string($v) ? trim($v) : '', $request->body);
            $get = static fn(string $key): string => $post[$key] ?? '';
            try {
                $notice = match ($page) {
                    'order' => self::changeOrder((int)($request->query['id'] ?? 0), $get),
                    'clients' => self::changeClient($get),
                    'products' => self::saveProduct($post),
                    'photo' => self::savePhoto($request, (int)$get('id')),
                    'exchange' => self::exchange($get('do')),
                    default => '',
                };
                $notice = $notice === '' ? '' : '<div class="notice ok"><div>' . $notice . '</div></div>';
            } catch (ValidationException $e) {
                $notice = '<div class="notice error"><div>' . ag_e($e->getMessage()) . '</div></div>';
            }
            if ($page === 'photo') {
                return ModuleResponse::html('Фото товара', $notice . '<p><a class="btn" href="' . self::BASE . '/products?id=' . (int)$get('id') . '">Вернуться к товару</a></p>');
            }
        }
        $query = static fn(string $key): string => is_string($request->query[$key] ?? null) ? trim($request->query[$key]) : '';
        $number = max(1, (int)$query('page'));
        return match ($page) {
            'order' => self::order((int)$query('id'), $notice),
            'clients' => ModuleResponse::html('Клиенты', $notice . self::clients($query('q'), $number)),
            'products' => ModuleResponse::html('Товары', $notice . self::products($query('q'), $number, (int)$query('id'))),
            'exchange' => ModuleResponse::html('Обмен', $notice . self::exchangePage()),
            default => ModuleResponse::html('Заказы', $notice . self::orders($query('q'), $query('status'), $number)),
        };
    }

    // Заказы

    private static function orders(string $q, string $status, int $page): string
    {
        $where = '1 = 1';
        $params = [];
        if (isset(Orders::STATUSES[$status])) {
            $where .= ' AND o.status = ?';
            $params[] = $status;
        }
        if ($q !== '') {
            $digits = (string)preg_replace('/\D+/', '', $q);
            $where .= ' AND (o.id = ? OR o.name LIKE ? OR o.email LIKE ? OR c.company LIKE ?' . (strlen($digits) >= 4 ? ' OR o.phone LIKE ?' : '') . ')';
            array_push($params, (int)$q, "%{$q}%", "%{$q}%", "%{$q}%", ...(strlen($digits) >= 4 ? ['%' . substr($digits, -10) . '%'] : []));
        }
        $from = "FROM mod_shop_b2b_orders o LEFT JOIN mod_shop_b2b_clients c ON c.id = o.client_id WHERE {$where}";
        $rows = '';
        foreach (Database::rows("SELECT o.*, c.company {$from} ORDER BY o.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . ($page - 1) * self::PER_PAGE, $params) as $o) {
            $due = Orders::due($o);
            $rows .= '<tr><td><a class="cell-title" href="' . self::BASE . '/order?id=' . $o['id'] . '">№ ' . $o['id'] . '</a></td><td>' . ag_e($o['company'] ?: $o['name']) . '<span class="cell-sub">' . ag_e($o['phone']) . '</span></td><td class="num">' . self::date((string)$o['created_at'])
                . '</td><td class="r num">' . Catalog::money((int)$o['total']) . '</td><td>' . ($due === 0 ? '<span class="tag ok">оплачен</span>' : ((int)$o['paid'] > 0 ? '<span class="tag warn">частично</span>' : '<span class="tag">нет</span>'))
                . '</td><td>' . ag_e($o['delivery_title']) . '</td><td>' . self::status((string)$o['status']) . '</td></tr>';
        }
        $options = '<option value="">Все</option>';
        foreach (Orders::STATUSES as $code => $name) {
            $options .= '<option value="' . $code . '"' . ($code === $status ? ' selected' : '') . '>' . $name . '</option>';
        }
        $week = Database::row("SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS s FROM mod_shop_b2b_orders WHERE status <> 'cancelled' AND created_at > ?", [gmdate('Y-m-d\TH:i:s\Z', time() - 7 * 86400)]);
        $stat = static fn(string $v, string $l): string => '<div class="stat"><div class="v">' . $v . '</div><div class="l">' . $l . '</div></div>';
        return '<div class="stack"><div class="stats">' . $stat((string)Database::value("SELECT COUNT(*) FROM mod_shop_b2b_orders WHERE status = 'new'"), 'новых заказов') . $stat((string)$week['n'], 'заказов за 7 дней') . $stat(Catalog::money((int)$week['s']), 'сумма за 7 дней') . '</div>'
            . self::panel('Найти', '<form class="row" method="get"><label class="f"><span>Номер, имя, телефон или почта</span><input class="in" name="q" value="' . ag_e($q) . '"></label><label class="f"><span>Статус</span><select class="in" name="status">' . $options . '</select></label><button class="btn">Показать</button></form>')
            . self::table('Заказы', ['Заказ', 'Покупатель', 'Дата', 'Сумма', 'Оплата', 'Доставка', 'Статус'], $rows, 'Заказов пока нет.')
            . self::pager('', ['q' => $q, 'status' => $status], $page, (int)Database::value("SELECT COUNT(*) {$from}", $params)) . '</div>';
    }

    /** @param callable(string):string $get */
    private static function changeOrder(int $id, callable $get): string
    {
        Orders::need($id);
        switch ($get('do')) {
            case 'status':
                return 'Статус: ' . Orders::STATUSES[Orders::setStatus($id, $get('status'), 'админка')];
            case 'paid':
                Payments::markPaid($id);
                return 'Оплата отмечена';
            case 'refund':
                return Payments::refund($id);
            case 'ship':
                return Delivery::cdekShip($id);
            case 'check':
                Payments::syncOrder($id);
                Delivery::cdekTrack($id);
                return 'Проверено';
            default:
                throw new ValidationException(['Неизвестное действие']);
        }
    }

    private static function order(int $id, string $notice): ModuleResponse
    {
        $o = Database::row('SELECT o.*, c.company, c.inn, c.price_group FROM mod_shop_b2b_orders o LEFT JOIN mod_shop_b2b_clients c ON c.id = o.client_id WHERE o.id = ?', [$id]);
        if ($o === null) {
            return ModuleResponse::html('Заказ', $notice . '<p class="empty">Такого заказа нет.</p>', 404);
        }
        $button = static fn(string $do, string $text, string $class = '', string $more = ''): string => self::form('<input type="hidden" name="do" value="' . $do . '">' . $more . '<button class="btn ' . $class . '">' . $text . '</button>', 'inline');
        $actions = '';
        foreach (Orders::next((string)$o['status']) as $n => $next) {
            $actions .= $button('status', ['confirmed' => 'Подтвердить', 'shipped' => 'Отгружен', 'done' => 'Выполнен', 'cancelled' => 'Отменить'][$next], $next === 'cancelled' ? 'danger' : ($n === 0 ? 'primary' : ''), '<input type="hidden" name="status" value="' . $next . '">');
        }
        $online = $refunded = 0;
        $payments = '';
        foreach (Payments::ofOrder($id) as $p) {
            $online += $p['kind'] === 'online' && $p['status'] === 'succeeded' ? (int)$p['amount'] : 0;
            $refunded += $p['kind'] === 'refund' && in_array($p['status'], ['pending', 'succeeded'], true) ? (int)$p['amount'] : 0;
            $state = ['succeeded' => 'проведён', 'pending' => 'ждёт', 'creating' => 'не начат', 'canceled' => 'отменён'][$p['status']] ?? $p['status'];
            $payments .= '<tr><td class="num">' . self::date((string)$p['created_at']) . '</td><td>' . Payments::KINDS[$p['kind']] . '</td><td class="r num">' . Catalog::money((int)$p['amount']) . '</td><td>' . ag_e($state) . '</td></tr>';
        }
        if (Orders::due($o) > 0 && $o['status'] !== 'cancelled') {
            $actions .= $button('paid', 'Отметить оплату');
        }
        if ($online > $refunded) {
            $actions .= $button('refund', 'Вернуть ' . Catalog::money($online - $refunded), 'danger');
        }
        if (str_starts_with((string)$o['delivery_code'], 'cdek:') && $o['shipment_id'] === '' && in_array($o['status'], ['new', 'confirmed'], true)) {
            $actions .= $button('ship', 'Накладная СДЭК');
        }
        $actions .= $button('check', 'Проверить оплату и доставку') . '<a class="btn" href="/zakaz/' . $o['access'] . '" target="_blank" rel="noopener">Страница покупателя</a>';
        $items = '';
        foreach (Orders::items($id) as $i) {
            $items .= '<tr><td><b class="cell-title">' . ag_e($i['title']) . '</b><span class="cell-sub">' . ag_e($i['sku']) . '</span></td><td class="r num">' . Catalog::money((int)$i['price']) . '</td><td class="r num">' . (int)$i['qty'] . '</td><td class="r num">' . Catalog::money((int)$i['price'] * (int)$i['qty']) . '</td></tr>';
        }
        $facts = static function (array $pairs): string {
            $html = '';
            foreach ($pairs as $name => $value) {
                $html .= (string)$value === '' ? '' : '<div><dt>' . $name . '</dt><dd>' . nl2br(ag_e((string)$value), false) . '</dd></div>';
            }
            return '<dl class="facts">' . $html . '</dl>';
        };
        $events = '';
        foreach (Database::rows('SELECT * FROM mod_shop_b2b_events WHERE order_id = ? ORDER BY id DESC LIMIT 100', [$id]) as $e) {
            $events .= '<tr><td class="num">' . self::date((string)$e['created_at']) . '</td><td>' . ag_e($e['text']) . '</td></tr>';
        }
        $minus = static fn(int $sum): string => $sum > 0 ? '-' . Catalog::money($sum) : '';
        return ModuleResponse::html('Заказ № ' . $id, $notice . '<p><a href="' . self::BASE . '">Все заказы</a></p><div class="stack"><div class="panel"><div class="card-head"><span class="card-num">' . Catalog::money((int)$o['total']) . '</span><div class="card-meta"><b class="card-title">Заказ № ' . $id . '</b><span>' . self::date((string)$o['created_at']) . '</span>' . self::status((string)$o['status']) . '</div><div class="card-actions">' . $actions . '</div></div></div>'
            . '<div class="cols"><div class="stack">' . self::table('Товары', ['Товар', 'Цена', 'Сколько', 'Сумма'], $items, '') . self::table('Платежи', ['Когда', 'Что', 'Сумма', 'Состояние'], $payments, 'Платежей нет.') . self::table('История', ['Когда', 'Что'], $events, '') . '</div><div class="stack">'
            . self::panel('Покупатель', $facts(['Имя' => $o['name'], 'Компания' => $o['company'], 'ИНН' => $o['inn'], 'Группа цен' => $o['price_group'], 'Телефон' => $o['phone'], 'Почта' => $o['email'], 'Комментарий' => $o['comment']]))
            . self::panel('Сумма', $facts(['Товары' => Catalog::money((int)$o['goods']), 'Скидка' => $minus((int)$o['discount']), 'Бонусы' => $minus((int)$o['bonus']), 'Доставка' => Catalog::money((int)$o['delivery']), 'Итого' => Catalog::money((int)$o['total']), 'Оплачено' => Catalog::money((int)$o['paid']), 'Осталось' => Catalog::money(Orders::due($o)), 'Способ' => Payments::METHODS[$o['pay_method']]]))
            . self::panel('Доставка', $facts(['Способ' => $o['delivery_title'], 'Индекс' => $o['postcode'], 'Город' => $o['city'], 'Адрес' => $o['address'], 'Накладная' => $o['tracking'], 'Состояние' => $o['ship_status']])) . '</div></div></div>');
    }

    // Клиенты

    /** @param callable(string):string $get */
    private static function changeClient(callable $get): string
    {
        $id = (int)$get('id');
        if ($id === 0) {
            $password = Auth::generatePassword();
            Clients::create($get('email'), $password, $get('company'), $get('inn'), $get('group'), $get('phone'));
            return 'Кабинет создан. Пароль, показывается один раз: <code>' . ag_e($password) . '</code>';
        }
        if ($get('bonus') !== '') {
            $sum = filter_var($get('bonus'), FILTER_VALIDATE_INT, ['options' => ['min_range' => -1_000_000, 'max_range' => 1_000_000]]);
            if ($sum === false) {
                throw new ValidationException(['Бонусы: целое число, со знаком минус, чтобы списать']);
            }
            Bonus::manual($id, $sum * 100);
        }
        Clients::update($id, $get('group'), $get('blocked') === '1');
        return 'Сохранено';
    }

    private static function clients(string $q, int $page): string
    {
        $like = '%' . $q . '%';
        $where = "WHERE ? = '' OR company LIKE ? OR email LIKE ? OR inn LIKE ? OR phone LIKE ?";
        $params = [$q, $like, $like, $like, $like];
        $rows = '';
        foreach (Database::rows("SELECT * FROM mod_shop_b2b_clients {$where} ORDER BY id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . ($page - 1) * self::PER_PAGE, $params) as $c) {
            $rows .= '<tr><td><b class="cell-title">' . ag_e($c['company']) . '</b><span class="cell-sub">' . ag_e($c['email']) . '</span></td><td>' . ag_e($c['phone']) . '</td><td>' . ag_e($c['inn']) . '</td><td class="r num">' . Catalog::money(Bonus::spent((int)$c['id'])) . '</td><td class="r num">' . intdiv(Bonus::balance((int)$c['id']), 100) . '</td><td>'
                . ag_e($c['price_group'] === '' ? 'розница' : $c['price_group']) . '</td><td><details><summary>' . ((int)$c['blocked'] === 1 ? 'Вход закрыт' : 'Изменить') . '</summary>' . self::form('<input type="hidden" name="id" value="' . $c['id'] . '"><label class="f"><span>Группа цен</span><input class="in" name="group" value="' . ag_e($c['price_group']) . '"></label><label class="f"><span>Бонусы, + или -</span><input class="in" name="bonus" inputmode="numeric"></label><label class="f"><span>Вход</span><select class="in" name="blocked"><option value="0">Открыт</option><option value="1"'
                    . ((int)$c['blocked'] === 1 ? ' selected' : '') . '>Закрыт</option></select></label><button class="btn">Сохранить</button>', 'stack') . '</details></td></tr>';
        }
        return '<div class="stack">' . self::panel('Новый клиент', self::form('<div class="fields">' . self::field('email', 'Почта, она же логин', '', 'type="email" required') . self::field('company', 'Компания или имя', '', 'required') . self::field('phone', 'Телефон') . self::field('inn', 'ИНН') . self::field('group', 'Группа цен', '', '', 'Например opt. Пусто: розница') . '</div><div class="card-actions"><button class="btn primary">Создать кабинет</button></div>'))
            . self::search('Название, почта, телефон или ИНН', $q) . self::table('Клиенты', ['Клиент', 'Телефон', 'ИНН', 'Куплено', 'Бонусы', 'Цены', ''], $rows, 'Клиентов пока нет.') . self::pager('/clients', ['q' => $q], $page, (int)Database::value("SELECT COUNT(*) FROM mod_shop_b2b_clients {$where}", $params)) . '</div>';
    }

    // Товары

    /** @param array<string,string> $post */
    private static function saveProduct(array $post): string
    {
        $item = ['sku' => $post['sku'] ?? '', 'active' => ($post['active'] ?? '1') !== '0', 'attrs' => self::lines($post['attrs'] ?? ''), 'kit' => self::lines($post['kit'] ?? ''), 'description' => $post['description'] ?? '', 'category' => $post['category'] ?? '', 'variants_of' => $post['variants_of'] ?? ''];
        foreach (['title', 'price', 'stock', 'weight'] as $key) {
            if (($post[$key] ?? '') !== '') {
                $item[$key] = $post[$key];
            }
        }
        $old = (int)Database::value('SELECT id FROM mod_shop_b2b_products WHERE sku = ?', [$item['sku']]);
        $item['prices'] = self::lines($post['prices'] ?? '');
        foreach (Database::rows('SELECT price_group FROM mod_shop_b2b_prices WHERE product_id = ?', [$old]) as $p) {
            $item['prices'] += [$p['price_group'] => null]; // строку стёрли: цены группы больше нет
        }
        Catalog::save([$item]);
        return 'Товар сохранён. На сайте изменение видно в течение пяти минут';
    }

    private static function savePhoto(ModuleRequest $request, int $id): string
    {
        $old = Database::row('SELECT image FROM mod_shop_b2b_products WHERE id = ?', [$id]);
        if ($old === null || $request->files === []) {
            throw new ValidationException(['Выберите файл и товар']);
        }
        $file = $request->files[0];
        $url = (new \AgeCMS\ModuleUpload('shop_b2b', $file->name, 'image', $file->mime, $file->size, $file->path, true))->toMedia();
        Database::write(static fn(\PDO $pdo) => Catalog::put($pdo, $id, ['image' => $url]));
        Catalog::dropImage((string)$old['image']);
        return 'Фото сохранено';
    }

    private static function products(string $q, int $page, int $id): string
    {
        $p = $id > 0 ? Database::row('SELECT * FROM mod_shop_b2b_products WHERE id = ?', [$id]) : null;
        $prices = [];
        foreach (Database::rows('SELECT * FROM mod_shop_b2b_prices ORDER BY price_group') as $row) {
            $prices[$row['product_id']][$row['price_group']] = (int)$row['price'];
        }
        $text = static fn(array $pairs): string => implode("\n", array_map(static fn(string|int $k, string|int $v): string => "{$k} = {$v}", array_keys($pairs), $pairs));
        $rub = static fn(int $kopecks): string => rtrim(rtrim(number_format($kopecks / 100, 2, '.', ''), '0'), '.');
        $category = $p === null ? '' : implode(' / ', array_column(Catalog::path((int)$p['category_id']), 'title'));
        $area = static fn(string $name, string $label, string $value, string $hint): string => '<label class="f"><span>' . $label . '</span><textarea class="in" name="' . $name . '" rows="3">' . ag_e($value) . '</textarea><small class="hint">' . $hint . '</small></label>';
        $form = self::form('<div class="fields">' . self::field('sku', 'Артикул', (string)($p['sku'] ?? ''), $p === null ? 'required' : 'required readonly') . self::field('title', 'Название', (string)($p['title'] ?? ''), 'required') . self::field('price', 'Цена, ₽', $p === null ? '' : $rub((int)$p['price']), 'required inputmode="decimal"')
                . self::field('stock', 'Остаток', (string)($p['stock'] ?? ''), 'type="number" min="0"') . self::field('weight', 'Вес, г', (string)($p['weight'] ?? ''), 'type="number" min="0"', 'По нему считается доставка') . '</div><div class="fields">' . self::field('category', 'Раздел', $category, '', 'Вложенный: Одежда / Футболки') . self::field('variants_of', 'Код вариантов', (string)($p['grp'] ?? ''), '', 'Одинаковый у цветов и размеров одной модели')
                . '<label class="f"><span>Показ</span><select class="in" name="active"><option value="1">В продаже</option><option value="0"' . ($p !== null && (int)$p['active'] === 0 ? ' selected' : '') . '>Скрыт</option></select></label></div><div class="fields">'
                . $area('attrs', 'Свойства', $p === null ? '' : $text(Catalog::attrs($p)), 'Строками: Цвет = синий') . $area('prices', 'Цены групп, ₽', $p === null ? '' : $text(array_map($rub, $prices[$id] ?? [])), 'Строками: opt = 900') . $area('kit', 'Состав набора', $p === null ? '' : $text(array_column(Catalog::kit($id), 'qty', 'sku')), 'Только для набора: артикул = количество') . '</div>'
                . '<label class="f"><span>Описание</span><textarea class="in" name="description" rows="4">' . ag_e($p['description'] ?? '') . '</textarea></label><div class="card-actions"><button class="btn primary">Сохранить</button>' . ($p === null ? '' : '<a class="btn" href="' . self::BASE . '/products">Новый товар</a><a class="btn" href="/katalog/' . $id . '" target="_blank" rel="noopener">На сайте</a>') . '</div>');
        $photo = $p === null ? '' : self::panel('Фото', ($p['image'] !== '' ? '<div class="photos"><figure class="photo"><img src="' . ag_e($p['image']) . '" alt=""></figure></div>' : '')
            . '<form class="photo-add" method="post" enctype="multipart/form-data" action="' . self::BASE . '/photo">' . ag_admin_csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><label class="f"><span>' . ($p['image'] !== '' ? 'Заменить фото' : 'Добавить фото') . '</span><input class="in" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label><button class="btn" type="submit">Загрузить</button></form>');
        $like = '%' . addcslashes(mb_strtolower($q), '\\%_') . '%';
        $where = "WHERE search LIKE ? ESCAPE '\\'";
        $rows = '';
        foreach (Database::rows("SELECT * FROM mod_shop_b2b_products {$where} ORDER BY title, id LIMIT " . self::PER_PAGE . ' OFFSET ' . ($page - 1) * self::PER_PAGE, [$like]) as $row) {
            $groups = [];
            foreach ($prices[$row['id']] ?? [] as $group => $price) {
                $groups[] = $group . ': ' . Catalog::money($price);
            }
            $rows .= '<tr><td><a class="cell-title" href="' . self::BASE . '/products?id=' . $row['id'] . '">' . ag_e($row['title']) . '</a><span class="cell-sub">' . ag_e($row['sku']) . '</span></td><td class="r num">' . Catalog::money((int)$row['price']) . '</td><td>' . ag_e(implode(', ', $groups)) . '</td><td class="r num">' . (int)$row['stock'] . '</td><td>'
                . ((int)$row['active'] === 0 ? '<span class="tag">скрыт</span>' : ((int)$row['price'] === 0 ? '<span class="tag warn">нет цены</span>' : '<span class="tag ok">в продаже</span>')) . '</td></tr>';
        }
        return '<div class="stack">' . self::panel($p === null ? 'Новый товар' : 'Товар ' . ag_e($p['sku']), $form) . $photo . self::search('Название или артикул', $q) . self::table('Товары', ['Товар', 'Розница', 'Цены групп', 'Остаток', 'Показ'], $rows, 'Товаров пока нет.')
            . self::pager('/products', ['q' => $q], $page, (int)Database::value("SELECT COUNT(*) FROM mod_shop_b2b_products {$where}", [$like])) . '</div>';
    }

    /** Строки «имя = значение». @return array<string,string> */
    private static function lines(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            [$name, $value] = array_map('trim', array_pad(explode('=', $line, 2), 2, ''));
            if ($name !== '' && $value !== '') {
                $out[$name] = $value;
            }
        }
        return $out;
    }

    // Обмен

    private static function exchange(string $do): string
    {
        return match ($do) {
            'moysklad' => 'МойСклад: ' . ag_e(MoySklad::sync()),
            'cdek' => Delivery::cdekCheck(),
            default => throw new ValidationException(['Неизвестное действие']),
        };
    }

    private static function exchangePage(): string
    {
        $tag = static fn(bool $on): string => $on ? '<span class="tag ok">включён</span>' : '<span class="tag">не настроен</span>';
        $site = Seo::siteUrl();
        $last = (array)State::get('onec:last');
        $sent = (array)State::get('onec:orders');
        $ms = (array)State::get('ms:last');
        $waiting = (int)Database::value('SELECT COUNT(*) FROM mod_shop_b2b_orders WHERE synced_rev < rev');
        $facts = static fn(array $pairs): string => '<dl class="facts">' . implode('', array_map(static fn(string $k, string $v): string => "<div><dt>{$k}</dt><dd>{$v}</dd></div>", array_keys($pairs), $pairs)) . '</dl>';
        $button = static fn(string $do, string $text): string => '<div class="card-actions">' . self::form('<input type="hidden" name="do" value="' . $do . '"><button class="btn">' . $text . '</button>') . '</div>';
        return '<div class="stack"><div class="notice"><div>Ключи и пароли задаются в «Системе», в настройках этого модуля. Включайте одну учётную систему: 1С или МойСклад.</div></div>'
            . self::panel('1С', $facts(['Обмен' => $tag(OneC::ready()), 'Адрес для 1С' => '<code>' . ag_e($site . '/api/shop/v1/1c') . '</code>', 'Товары пришли' => isset($last['at']) ? self::date((string)$last['at']) . ', строк: ' . (int)$last['rows'] : 'ещё не было', 'Заказы забраны' => isset($sent['at']) ? self::date((string)$sent['at']) : 'ещё не было', 'Ждут отправки' => (string)$waiting]))
            . self::panel('МойСклад', $facts(['Обмен' => $tag(MoySklad::ready()), 'Последний раз' => isset($ms['at']) ? self::date((string)$ms['at']) . ', ' . ag_e((string)$ms['text']) : 'ещё не было']) . (MoySklad::ready() ? $button('moysklad', 'Обменяться сейчас') : ''))
            . self::panel('СДЭК', $facts(['Расчёт доставки' => $tag(Conf::str('cdek_id') !== '')]) . (Conf::str('cdek_id') !== '' ? $button('cdek', 'Проверить ключи') : ''))
            . self::panel('Другие системы', $facts(['Товары: POST' => '<code>' . ag_e($site . '/api/shop/v1/products') . '</code>', 'Заказы: GET' => '<code>' . ag_e($site . '/api/shop/v1/orders?after=0') . '</code>', 'Прайс YML' => '<code>' . ag_e($site . '/api/shop/v1/yml') . '</code>', 'Уведомления ЮKassa' => '<code>' . ag_e($site . '/api/shop/v1/yookassa') . '</code>'])) . '</div>';
    }

    // Куски разметки

    private static function status(string $status): string
    {
        return '<span class="tag ' . self::COLORS[$status] . '">' . Orders::STATUSES[$status] . '</span>';
    }

    /** Время в поясе сайта. */
    private static function date(string $utc): string
    {
        return (new \DateTimeImmutable($utc))->setTimezone(\AgeCMS\Scheduler::zone())->format('d.m.Y H:i');
    }

    private static function search(string $label, string $q): string
    {
        return self::panel('Найти', '<form class="row" method="get"><label class="f"><span>' . $label . '</span><input class="in" name="q" value="' . ag_e($q) . '"></label><button class="btn">Показать</button></form>');
    }

    private static function field(string $name, string $label, string $value = '', string $attrs = '', string $hint = ''): string
    {
        return '<label class="f"><span>' . $label . '</span><input class="in" name="' . $name . '" value="' . ag_e($value) . '" ' . $attrs . '>' . ($hint === '' ? '' : '<small class="hint">' . $hint . '</small>') . '</label>';
    }

    private static function form(string $inner, string $class = ''): string
    {
        return '<form method="post"' . ($class === '' ? '' : ' class="' . $class . '"') . '>' . ag_admin_csrf_field() . $inner . '</form>';
    }

    private static function panel(string $title, string $body): string
    {
        return '<div class="panel"><div class="panel-h"><h2>' . $title . '</h2></div><div class="panel-b">' . $body . '</div></div>';
    }

    /** @param list<string> $head */
    private static function table(string $title, array $head, string $rows, string $empty): string
    {
        $right = ['Сумма', 'Цена', 'Сколько', 'Розница', 'Остаток', 'Куплено', 'Бонусы'];
        return $rows === '' ? self::panel($title, '<p class="empty">' . $empty . '</p>')
            : '<div class="panel"><div class="panel-h"><h2>' . $title . '</h2></div><div class="tbl-scroll"><table class="tbl"><thead><tr>' . implode('', array_map(static fn(string $h): string => '<th' . (in_array($h, $right, true) ? ' class="r"' : '') . ">{$h}</th>", $head)) . '</tr></thead><tbody>' . $rows . '</tbody></table></div></div>';
    }

    /** @param array<string,string> $query */
    private static function pager(string $path, array $query, int $page, int $total): string
    {
        $pages = (int)ceil($total / self::PER_PAGE);
        $link = static fn(int $n, string $text): string => '<a class="btn" href="' . ag_e(self::BASE . $path . '?' . http_build_query(array_filter($query) + ['page' => $n])) . "\">{$text}</a>";
        return $pages < 2 ? '' : '<div class="card-actions">' . ($page > 1 ? $link($page - 1, 'Назад') : '') . "<span>Страница {$page} из {$pages}</span>" . ($page < $pages ? $link($page + 1, 'Дальше') : '') . '</div>';
    }
}
