<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{AntiSpam, Database, Mailer, ModuleRequest, ModuleResponse, Security, Seo, ValidationException};

/** Витрина, корзина, оформление и страница заказа. Каталог публичный и кэшируется, поэтому в нём только розничная цена. */
final class Front
{
    public static function handle(ModuleRequest $request): ModuleResponse
    {
        $path = $request->path;
        $post = $request->method === 'POST';
        return match (true) {
            $path === '/katalog' => self::catalog(0, self::text($request->query, 'q'), max(1, (int)self::text($request->query, 'page'))),
            str_starts_with($path, '/katalog/razdel/') => self::catalog((int)$request->param('id'), '', max(1, (int)self::text($request->query, 'page'))),
            str_starts_with($path, '/katalog/') => self::product((int)$request->param('id')),
            $path === '/korzina' => $post ? self::putInCart($request) : self::cart($request),
            $path === '/oformlenie' => self::checkout($request),
            str_starts_with($path, '/zakaz/') => self::order($request),
            str_starts_with($path, '/r/') => self::invitation($request),
            default => Cabinet::handle($request),
        };
    }

    // Каталог

    private static function catalog(int $category, string $query, int $page): ModuleResponse
    {
        $path = $category > 0 ? Catalog::path($category) : [];
        if ($category > 0 && $path === []) {
            return self::page('Раздел не найден', '<h1>Раздел не найден</h1><p><a href="/katalog">В каталог</a></p>', 404);
        }
        $title = $path === [] ? ($query === '' ? 'Каталог' : 'Поиск: ' . $query) : (string)end($path)['title'];
        $found = Catalog::find('', $category, $query, $page);
        if ($page > 1 && $found['items'] === []) {
            return self::page('Страница не найдена', '<h1>Страница не найдена</h1><p><a href="/katalog">В каталог</a></p>', 404);
        }
        $sections = '';
        foreach (Catalog::categories() as $c) {
            if ((int)$c['parent_id'] === $category && $query === '') {
                $sections .= '<li><a href="/katalog/razdel/' . $c['id'] . '">' . ag_e($c['title']) . '</a></li>';
            }
        }
        $cards = '';
        foreach ($found['items'] as $p) {
            $cards .= '<a class="card" href="/katalog/' . $p['id'] . '">' . ($p['image'] !== '' ? '<img src="' . ag_e($p['image']) . '" alt="" loading="lazy">' : '')
                . '<span class="card-body"><strong>' . ag_e($p['title']) . '</strong><span>' . Catalog::money((int)$p['price']) . '</span><span class="card-text">' . ((int)$p['stock'] > 0 ? 'В наличии' : 'Нет в наличии') . '</span></span></a>';
        }
        $base = $category > 0 ? '/katalog/razdel/' . $category : '/katalog';
        $html = self::crumbs(array_slice($path, 0, -1), $category > 0 || $query !== '') . '<h1>' . ag_e($title) . '</h1>'
            . '<form class="search-form" method="get" action="/katalog"><input type="search" name="q" value="' . ag_e($query) . '" aria-label="Поиск по каталогу" placeholder="Название или артикул"><button class="btn" type="submit">Найти</button></form>'
            . ($sections === '' ? '' : "<nav aria-label=\"Разделы\"><ul class=\"chips\">{$sections}</ul></nav>")
            . ($cards === '' ? '<p>' . ($query === '' ? 'Товаров пока нет.' : 'Ничего не нашлось. Попробуйте другое слово.') . '</p>' : "<div class=\"cards\">{$cards}</div>")
            . self::pager($base, $query, $page, $found['total'], Catalog::PER_PAGE) . '<p><a href="/korzina">Корзина</a> · <a href="/kabinet">Кабинет</a></p>';
        return self::page($title . ($page > 1 ? ", страница {$page}" : ''), $html, 200, true)->withDescription($title . ': цены и наличие, ' . $found['total'] . ' товаров');
    }

    private static function product(int $id): ModuleResponse
    {
        $p = Catalog::one($id);
        if ($p === null) {
            return self::page('Товар не найден', '<h1>Товар не найден</h1><p><a href="/katalog">В каталог</a></p>', 404);
        }
        $rows = '';
        foreach (Catalog::attrs($p) as $name => $value) {
            $rows .= '<tr><th>' . ag_e($name) . '</th><td>' . ag_e($value) . '</td></tr>';
        }
        $list = static fn(string $title, string $items): string => $items === '' ? '' : "<h2>{$title}</h2><ul>{$items}</ul>";
        $variants = $kit = $places = '';
        foreach (Catalog::variants($p) as $v) {
            $variants .= '<li><a href="/katalog/' . $v['id'] . '">' . ag_e($v['title']) . '</a>, ' . Catalog::money((int)$v['price']) . ((int)$v['stock'] > 0 ? '' : ', нет в наличии') . '</li>';
        }
        foreach (Catalog::kit($id) as $k) {
            $kit .= '<li>' . ag_e($k['title']) . ' × ' . (int)$k['qty'] . '</li>';
        }
        foreach (Catalog::places($id) as $s) {
            $places .= '<li>' . ag_e($s['place']) . ': ' . ((int)$s['qty'] > 0 ? (int)$s['qty'] . ' шт.' : 'нет') . '</li>';
        }
        $price = number_format($p['price'] / 100, 2, '.', '');
        $html = '<div itemscope itemtype="https://schema.org/Product">' . self::crumbs(Catalog::path((int)$p['category_id']), true) . '<div class="product">'
            . ($p['image'] !== '' ? '<img class="product-pic" itemprop="image" src="' . ag_e($p['image']) . '" alt="' . ag_e($p['title']) . '">' : '')
            . '<div><h1 itemprop="name">' . ag_e($p['title']) . '</h1><div itemprop="offers" itemscope itemtype="https://schema.org/Offer"><span class="price">' . Catalog::money((int)$p['price']) . '</span>'
            . '<p>' . ((int)$p['stock'] > 0 ? 'В наличии' : 'Нет в наличии') . ', артикул ' . ag_e($p['sku']) . '</p>'
            . '<meta itemprop="price" content="' . $price . '"><meta itemprop="priceCurrency" content="RUB"><link itemprop="availability" href="https://schema.org/' . ((int)$p['stock'] > 0 ? 'InStock' : 'OutOfStock') . '"></div><meta itemprop="sku" content="' . ag_e($p['sku']) . '">'
            . ((int)$p['stock'] > 0 ? '<form class="lead-form" method="post" action="/korzina">' . ag_module_form_fields() . '<input type="hidden" name="add" value="1"><label>Количество<br><input class="qty" type="number" name="qty[' . $id . ']" value="1" min="1" max="' . (int)$p['stock'] . '"></label><button class="btn" type="submit">В корзину</button></form>' : '')
            . '</div></div>'
            . ($p['description'] !== '' ? '<div itemprop="description">' . nl2br(ag_e($p['description']), false) . '</div>' : '')
            . $list('Варианты', $variants) . $list('В наборе', $kit) . $list('Где есть', $places)
            . ($rows === '' ? '' : "<h2>Характеристики</h2><div class=\"rich scroll\"><table><tbody>{$rows}</tbody></table></div>") . '</div><p><a href="/korzina">Корзина</a> · <a href="/kabinet">Кабинет</a></p>';
        $page = self::page((string)$p['title'], $html, 200, true)->withDescription(mb_substr($p['title'] . ', артикул ' . $p['sku'] . ', ' . Catalog::money((int)$p['price']), 0, 200))
            ->withMeta('og:type', 'product')->withMeta('product:price:amount', $price)->withMeta('product:price:currency', 'RUB');
        return str_starts_with((string)$p['image'], '/assets/uploads/') ? $page->withImage((string)$p['image']) : $page;
    }

    // Корзина

    private static function putInCart(ModuleRequest $request): ModuleResponse
    {
        $token = Cart::token($request);
        Cart::put($token, (array)($request->body['qty'] ?? []), self::text($request->body, 'add') === '1');
        return ModuleResponse::redirect('/korzina')->withCookie('cart', $token, Cart::TTL);
    }

    private static function cart(ModuleRequest $request): ModuleResponse
    {
        $client = Clients::current($request);
        $lines = Cart::lines(Cart::token($request), (string)($client['price_group'] ?? ''));
        if ($lines === []) {
            return self::page('Корзина', '<h1>Корзина</h1><p>Здесь пока пусто.</p><p><a class="btn" href="/katalog">В каталог</a></p>');
        }
        $rows = '';
        foreach ($lines as $l) {
            $short = (int)$l['qty'] > (int)$l['stock'] ? '<br><small role="alert">В наличии ' . max(0, (int)$l['stock']) . '</small>' : '';
            $rows .= '<tr><td><a href="/katalog/' . $l['id'] . '">' . ag_e($l['title']) . '</a>' . $short . '</td><td>' . Catalog::money((int)$l['price']) . '</td><td><input class="qty" type="number" min="0" name="qty[' . $l['id'] . ']" value="' . (int)$l['qty']
                . '" aria-label="Количество: ' . ag_e($l['title']) . '"></td><td>' . Catalog::money((int)$l['price'] * (int)$l['qty']) . '</td></tr>';
        }
        $t = Orders::totals($lines, $client);
        return self::page('Корзина', '<h1>Корзина</h1><form class="lead-form" method="post" action="/korzina">' . ag_module_form_fields()
            . self::table(['Товар', 'Цена', 'Сколько', 'Сумма'], $rows) . '<p>' . ($t['discount'] > 0 ? "Ваша скидка {$t['percent']}%: " . Catalog::money($t['discount']) . '<br>' : '') . '<strong>Товары: ' . Catalog::money($t['total']) . '</strong></p>'
            . '<div class="actions"><a class="btn" href="/oformlenie">Оформить заказ</a><button class="btn" type="submit">Пересчитать</button></div></form><p>Чтобы убрать товар, поставьте количество 0 и пересчитайте.</p>'
            . ($client === null ? '<p><a href="/kabinet/vhod">Войдите</a>, если у вас есть кабинет: там свои цены, скидки и бонусы.</p>' : ''), 200, true);
    }

    // Оформление: сначала куда везти, потом доставка с ценой, оплата и контакты

    private static function checkout(ModuleRequest $request): ModuleResponse
    {
        $token = Cart::token($request);
        $client = Clients::current($request);
        $body = $request->body;
        if ($request->method === 'POST' && self::text($body, 'step') === 'address') {
            Cart::address($token, self::text($body, 'city'), self::text($body, 'postcode'), self::text($body, 'address'));
            return ModuleResponse::redirect('/oformlenie?shag=2');
        }
        $lines = Cart::lines($token, (string)($client['price_group'] ?? ''));
        if ($lines === []) {
            // Повтор уже принятой формы (двойное нажатие): корзина очищена, но заказ есть.
            $same = Database::value('SELECT access FROM mod_shop_b2b_orders WHERE form_key = ?', [self::text($body, 'form_key')]);
            return ModuleResponse::redirect($same ? '/zakaz/' . $same : '/korzina');
        }
        $place = Cart::place($token);
        if ($request->method !== 'POST' && self::text($request->query, 'shag') !== '2') {
            return self::page('Куда доставить', '<h1>Куда доставить</h1><p>По адресу посчитаем доставку. Для самовывоза оставьте поля пустыми.</p><form class="lead-form" method="post" action="/oformlenie">' . ag_module_form_fields()
                . '<input type="hidden" name="step" value="address">' . self::input('city', 'Город', $place['city'], 'autocomplete="address-level2" maxlength="100"') . self::input('postcode', 'Индекс', $place['postcode'], 'inputmode="numeric" autocomplete="postal-code" maxlength="6"')
                . self::input('address', 'Улица, дом, квартира', $place['address'], 'autocomplete="street-address" maxlength="250"') . '<button class="btn" type="submit">Дальше</button></form>');
        }
        $start = Orders::totals($lines, $client);
        $options = Delivery::options($place, $start['weight'], $start['goods'] - $start['discount']);
        $error = '';
        if ($request->method === 'POST') {
            $chosen = array_values(array_filter($options, static fn(array $o): bool => $o['code'] === self::text($body, 'delivery')))[0] ?? null;
            try {
                if ($chosen === null) {
                    throw new ValidationException(['Выберите доставку']);
                }
                $qty = [];
                foreach ($lines as $l) {
                    $qty[(int)$l['id']] = (int)$l['qty'];
                }
                $order = Orders::create([
                    'client' => $client, 'qty' => $qty, 'name' => self::text($body, 'name'), 'phone' => self::text($body, 'phone'), 'email' => self::text($body, 'email') ?: (string)($client['email'] ?? ''), 'comment' => self::text($body, 'comment'),
                    'form_key' => self::text($body, 'form_key'), 'pay' => self::text($body, 'pay'), 'option' => $chosen, 'point' => $chosen['needs'] === 'point' && is_array($body['point'] ?? null) ? self::text($body['point'], $chosen['code']) : '',
                    'place' => $place, 'bonus' => (int)self::text($body, 'bonus') * 100, 'expect' => (int)self::text($body, 'expect'), 'referrer' => Bonus::byCode($request->cookie('ref')), 'consent' => self::text($body, 'consent') === '1',
                ]);
                Cart::clear($token);
                if (Payments::payable($order) > 0) {
                    try {
                        Payments::start($order);
                    } catch (ValidationException) {
                        // Заказ принят; на его странице есть кнопка «Оплатить», можно попробовать ещё раз.
                    }
                }
                return ModuleResponse::redirect('/zakaz/' . $order['access']);
            } catch (ValidationException $e) {
                $error = $e->getMessage();
            }
        }
        return self::checkoutForm($lines, $client, $place, $options, $start, $body, $error);
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed>|null $client
     * @param array{city:string,postcode:string,address:string} $place
     * @param list<array<string,mixed>> $options
     * @param array<string,int> $t
     * @param array<string,mixed> $body
     */
    private static function checkoutForm(array $lines, ?array $client, array $place, array $options, array $t, array $body, string $error): ModuleResponse
    {
        $rows = '';
        foreach ($lines as $l) {
            $rows .= '<tr><td>' . ag_e($l['title']) . '</td><td>' . (int)$l['qty'] . '</td><td>' . Catalog::money((int)$l['price'] * (int)$l['qty']) . '</td></tr>';
        }
        $delivery = '';
        foreach ($options as $n => $o) {
            $points = '';
            foreach ($o['points'] as $code => $address) {
                $points .= '<option value="' . ag_e((string)$code) . '"' . ((string)$code === (is_array($body['point'] ?? null) ? self::text($body['point'], $o['code']) : '') ? ' selected' : '') . '>' . ag_e($address) . '</option>';
            }
            $delivery .= '<label class="choice"><input type="radio" name="delivery" value="' . ag_e($o['code']) . '" required' . (self::text($body, 'delivery') === $o['code'] || (!isset($body['delivery']) && $n === 0) ? ' checked' : '') . '> <span>' . ag_e($o['title']) . ', '
                . ((int)$o['price'] === 0 ? 'бесплатно' : Catalog::money((int)$o['price'])) . ($o['days'] !== '' ? ', дней: ' . ag_e($o['days']) : '') . '</span></label>'
                . ($points === '' ? '' : '<label class="choice-more">Пункт выдачи<br><select name="point[' . ag_e($o['code']) . ']"><option value="">Выберите пункт</option>' . $points . '</select></label>');
        }
        $pay = '';
        foreach (Payments::methods($client) as $code => $title) {
            $pay .= '<label class="choice"><input type="radio" name="pay" value="' . $code . '" required' . (self::text($body, 'pay') === $code || (!isset($body['pay']) && $pay === '') ? ' checked' : '') . '> <span>' . ag_e($title) . '</span></label>';
        }
        $goods = $t['goods'] - $t['discount'];
        $allowed = Bonus::allowed((int)($client['id'] ?? 0), $goods);
        $value = static fn(string $key, string $or = ''): string => isset($body[$key]) ? self::text($body, $key) : $or;
        $where = trim(implode(', ', array_filter([$place['postcode'], $place['city'], $place['address']])));
        $policy = Conf::str('policy_url');
        $html = '<h1>Оформление заказа</h1>' . self::alert($error) . self::table(['Товар', 'Сколько', 'Сумма'], $rows)
            . '<p>' . ($t['discount'] > 0 ? "Скидка {$t['percent']}%: " . Catalog::money($t['discount']) . '<br>' : '') . '<strong>Товары: ' . Catalog::money($goods) . '</strong>, доставка добавится к сумме.</p>'
            . '<p>Куда: ' . ($where === '' ? 'адрес не указан' : ag_e($where)) . ' · <a href="/oformlenie">изменить</a></p>';
        if ($options === [] || $pay === '') {
            return self::page('Оформление заказа', $html . '<p role="alert">Заказ через сайт сейчас не оформить, позвоните нам.</p>', 200, true);
        }
        $html .= '<form class="lead-form" method="post" action="/oformlenie">' . ag_module_form_fields() . '<input type="hidden" name="form_key" value="' . ag_e($value('form_key') ?: Security::token(18)) . '"><input type="hidden" name="expect" value="' . $goods . '">'
            . "<fieldset><legend>Доставка</legend>{$delivery}</fieldset><fieldset><legend>Оплата</legend>{$pay}</fieldset>"
            . self::input('name', 'Как к вам обращаться', $value('name', (string)($client['company'] ?? '')), 'required autocomplete="name" maxlength="150"') . self::input('phone', 'Телефон', $value('phone', (string)($client['phone'] ?? '')), 'type="tel" required autocomplete="tel" maxlength="25"')
            . self::input('email', 'Почта для писем о заказе', $value('email', (string)($client['email'] ?? '')), 'type="email" autocomplete="email" maxlength="120"')
            . ($allowed > 0 ? self::input('bonus', 'Списать бонусы, до ' . intdiv($allowed, 100), $value('bonus', '0'), 'type="number" min="0" max="' . intdiv($allowed, 100) . '"') : '')
            . '<label>Комментарий<br><textarea name="comment" maxlength="1000" rows="3">' . ag_e($value('comment')) . '</textarea></label>'
            . '<label class="choice"><input type="checkbox" name="consent" value="1" required' . ($value('consent') === '1' ? ' checked' : '') . '> <span>Согласен на обработку персональных данных' . ($policy === '' ? '' : ', <a href="' . ag_e($policy) . '">политика</a>') . '</span></label>'
            . '<button class="btn" type="submit">Оформить заказ</button></form>';
        return self::page('Оформление заказа', $html, $error === '' ? 200 : 422, true);
    }

    // Заказ по секретной ссылке: её получает и гость, и клиент

    private static function order(ModuleRequest $request): ModuleResponse
    {
        $order = Orders::byAccess($request->param('access'));
        if ($order === null) {
            return self::page('Заказ не найден', '<h1>Заказ не найден</h1><p>Проверьте ссылку из письма.</p>', 404);
        }
        $id = (int)$order['id'];
        $error = '';
        if ($request->method === 'POST') {
            try {
                Payments::start($order);
                return ModuleResponse::redirect('/zakaz/' . $order['access']);
            } catch (ValidationException $e) {
                $error = $e->getMessage();
            }
        } elseif (AntiSpam::rateLimit('shop_b2b:sync:' . $id, 10, 60)) {
            Payments::syncOrder($id); // покупатель вернулся с оплаты раньше, чем пришло уведомление
        }
        $order = Orders::need($id);
        $rows = $repeat = '';
        foreach (Orders::items($id) as $i) {
            $rows .= '<tr><td>' . ag_e($i['title']) . '</td><td>' . (int)$i['qty'] . '</td><td>' . Catalog::money((int)$i['price'] * (int)$i['qty']) . '</td></tr>';
            $repeat .= '<input type="hidden" name="qty[' . $i['product_id'] . ']" value="' . (int)$i['qty'] . '">';
        }
        $sums = '';
        foreach (['Скидка' => -$order['discount'], 'Бонусы' => -$order['bonus'], 'Доставка' => $order['delivery'], 'Итого' => $order['total'], 'Оплачено' => $order['paid']] as $name => $sum) {
            $sums .= (int)$sum === 0 ? '' : "<br>{$name}: " . ((int)$sum < 0 ? '-' : '') . Catalog::money(abs((int)$sum));
        }
        $pay = '';
        if (($amount = Payments::payable($order)) > 0) {
            $url = (string)Database::value("SELECT url FROM mod_shop_b2b_payments WHERE order_id = ? AND kind = 'online' AND status = 'pending' AND amount = ? ORDER BY id DESC LIMIT 1", [$id, $amount]);
            $what = (int)$order['paid'] === 0 && (int)$order['prepay'] < (int)$order['total'] ? 'Внести предоплату ' : 'Оплатить ';
            $pay = $url !== '' ? '<p><a class="btn" href="' . ag_e($url) . '" rel="noreferrer">' . $what . Catalog::money($amount) . '</a></p>'
                : '<form method="post">' . ag_module_form_fields() . '<p><button class="btn" type="submit">' . $what . Catalog::money($amount) . '</button></p></form>';
        }
        $html = "<h1>Заказ № {$id}</h1>" . self::alert($error) . '<p>Статус: <strong>' . Orders::STATUSES[$order['status']] . '</strong>' . ($order['tracking'] !== '' ? '<br>Накладная: ' . ag_e($order['tracking']) : '') . ($order['ship_status'] !== '' && $order['tracking'] !== '' ? '<br>' . ag_e($order['ship_status']) : '') . '</p>' . $pay
            . self::table(['Товар', 'Сколько', 'Сумма'], $rows) . '<p>Товары: ' . Catalog::money((int)$order['goods']) . $sums . '</p>'
            . '<p>Доставка: ' . ag_e($order['delivery_title']) . ($order['address'] !== '' ? ', ' . ag_e(trim($order['city'] . ', ' . $order['address'], ', ')) : '') . '<br>Оплата: ' . Payments::METHODS[$order['pay_method']] . '</p>'
            . '<form method="post" action="/korzina">' . ag_module_form_fields() . '<input type="hidden" name="add" value="1">' . $repeat . '<p><button class="btn" type="submit">Повторить заказ</button></p></form><p><a href="/katalog">В каталог</a> · <a href="/kabinet">Кабинет</a></p>';
        return self::page("Заказ № {$id}", $html, $error === '' ? 200 : 422);
    }

    /** Ссылка «пригласи друга»: помним, кто пригласил, и ведём в каталог. */
    private static function invitation(ModuleRequest $request): ModuleResponse
    {
        $response = ModuleResponse::redirect('/katalog');
        return Bonus::byCode($request->param('code')) > 0 ? $response->withCookie('ref', $request->param('code'), 30 * 86400) : $response;
    }

    // Письма. Адреса берутся из базы в момент отправки, в задаче лежит только номер

    public static function sendMail(int $orderId, string $what): void
    {
        $o = Orders::need($orderId);
        if (!Mailer::configured()) {
            return;
        }
        $items = implode("\n", array_map(static fn(array $i): string => "{$i['title']} ({$i['sku']}) × {$i['qty']}", Orders::items($orderId)));
        $text = "{$items}\nДоставка: {$o['delivery_title']} " . trim("{$o['city']} {$o['address']}") . "\nОплата: " . Payments::METHODS[$o['pay_method']] . "\nИтого: " . Catalog::money((int)$o['total']) . ', оплачено ' . Catalog::money((int)$o['paid']);
        $manager = Conf::str('orders_email');
        if ($what !== 'status' && filter_var($manager, FILTER_VALIDATE_EMAIL) !== false) {
            Mailer::send($manager, ($what === 'paid' ? 'Оплачен заказ № ' : 'Новый заказ № ') . $orderId, "{$o['name']}, {$o['phone']}\n{$text}\n{$o['comment']}\n\n" . Seo::siteUrl() . '/admin/m/shop_b2b/order?id=' . $orderId);
        }
        if ($o['email'] !== '') {
            $subject = match ($what) {
                'created' => "Заказ № {$orderId} принят",
                'paid' => "Заказ № {$orderId}: оплата получена",
                default => "Заказ № {$orderId}: " . Orders::STATUSES[$o['status']],
            };
            Mailer::send((string)$o['email'], $subject, "{$subject}\n\n{$text}" . ($o['tracking'] !== '' ? "\nНакладная: {$o['tracking']}" : '') . "\n\nСтраница заказа: " . Seo::siteUrl() . '/zakaz/' . $o['access']);
        }
    }

    // Куски разметки. Своя тема: поменяйте их здесь

    public static function page(string $title, string $html, int $status = 200, bool $wide = false): ModuleResponse
    {
        return ModuleResponse::html($title, '<section class="section shop"><div class="container' . ($wide ? '' : ' narrow') . '">' . $html . '</div></section>', $status);
    }

    public static function alert(string $error): string
    {
        return $error === '' ? '' : '<p role="alert">' . ag_e($error) . '</p>';
    }

    public static function input(string $name, string $label, string $value, string $attrs = ''): string
    {
        return '<label>' . $label . '<br><input name="' . $name . '" value="' . ag_e($value) . '" ' . $attrs . '></label>';
    }

    /** @param list<string> $head */
    public static function table(array $head, string $rows): string
    {
        return '<div class="rich scroll"><table><thead><tr><th>' . implode('</th><th>', $head) . "</th></tr></thead><tbody>{$rows}</tbody></table></div>";
    }

    public static function pager(string $base, string $query, int $page, int $total, int $per): string
    {
        $link = static fn(int $n, string $text): string => '<a href="' . ag_e($base . '?' . http_build_query(array_filter(['q' => $query, 'page' => $n]))) . "\">{$text}</a>";
        $pages = (int)ceil($total / $per);
        return $pages < 2 ? '' : '<nav aria-label="Страницы"><p>' . ($page > 1 ? $link($page - 1, 'Назад') . ' · ' : '') . "Страница {$page} из {$pages}" . ($page < $pages ? ' · ' . $link($page + 1, 'Дальше') : '') . '</p></nav>';
    }

    /** @param list<array<string,mixed>> $path */
    private static function crumbs(array $path, bool $show): string
    {
        return !$show ? '' : '<p class="crumbs"><a href="/katalog">Каталог</a>' . implode('', array_map(static fn(array $c): string => ' / <a href="/katalog/razdel/' . $c['id'] . '">' . ag_e($c['title']) . '</a>', $path)) . '</p>';
    }

    /** @param array<mixed> $from */
    public static function text(array $from, string $key): string
    {
        return is_scalar($from[$key] ?? null) ? (string)$from[$key] : '';
    }
}
