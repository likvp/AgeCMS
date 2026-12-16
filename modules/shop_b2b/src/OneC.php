<?php
declare(strict_types=1);

namespace AgeCMS\Modules\shop_b2b;

use AgeCMS\{AntiSpam, Database, Logger, ModuleRequest, ModuleResponse, ModuleUpload, Security, ValidationException};
use PDO;
use SimpleXMLElement;
use Throwable;
use XMLReader;
use XMLWriter;

/**
 * Обмен с 1С по стандартному протоколу «Обмен с сайтом» (CommerceML 2): его умеют «Управление торговлей», «Управление нашей
 * фирмой», «Розница», «Комплексная автоматизация», «ERP». В 1С указывают адрес https://сайт/api/shop/v1/1c, логин и пароль из настроек.
 *
 * Товары: 1С шлёт файлы частями (mode=file), затем просит разобрать каждый (mode=import). Разбор идёт порциями по времени: пока
 * не закончен, сайт отвечает progress и 1С спрашивает снова. Заказы: mode=query отдаёт новые и изменённые, mode=success
 * подтверждает, что 1С их записала. Из 1С назад приходят отгрузка, оплата и отмена.
 */
final class OneC
{
    private const SESSION = 4 * 3600;
    /** Номер «клиента» у сеансов обмена: настоящих клиентов с таким номером не бывает. */
    private const SESSION_OWNER = -1;
    private const CHUNK = 4194304;
    private const BATCH = 100;

    public static function ready(): bool
    {
        return Conf::str('onec_login') !== '' && strlen(Conf::str('onec_password')) >= 10;
    }

    public static function handle(ModuleRequest $request): ModuleResponse
    {
        $type = self::query($request, 'type');
        $mode = self::query($request, 'mode');
        if (!self::ready()) {
            return self::fail('Обмен с 1С не включён: задайте логин и пароль от 10 знаков в настройках модуля', 403);
        }
        if ($mode === 'checkauth') {
            if (!self::password($request)) {
                return self::fail('Неверный логин или пароль', 401);
            }
            return ModuleResponse::text("success\nshop_b2b_exchange\n" . self::startSession());
        }
        if (!self::session($request) && !self::password($request)) {
            return self::fail('Сеанс обмена закончился, начните с checkauth', 401);
        }
        try {
            return match (true) {
                $mode === 'init' => self::init($type),
                $mode === 'file' && $request->method === 'POST' => self::file($type, self::query($request, 'filename'), $request->raw),
                $mode === 'import' => ModuleResponse::text(self::import($type, self::query($request, 'filename'))),
                $mode === 'query' && $type === 'sale' => ModuleResponse::text(self::orders(), 200, 'application/xml'),
                $mode === 'success' && $type === 'sale' => self::confirmed(),
                // Полная выгрузка просит скрыть всё, чего в ней не было. Не делаем: оборванный обмен спрятал бы половину магазина.
                in_array($mode, ['complete', 'deactivate'], true) => ModuleResponse::text('success'),
                default => self::fail('Неизвестный запрос'),
            };
        } catch (ValidationException $e) {
            return self::fail($e->getMessage());
        } catch (Throwable $e) {
            Logger::log('error', 'shop_b2b.onec_failed', ['mode' => $mode, 'error' => mb_substr($e->getMessage(), 0, 300), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            return self::fail('Ошибка сайта, подробности в его журнале');
        }
    }

    // Вход

    private static function password(ModuleRequest $request): bool
    {
        $bucket = 'shop_b2b:onec:' . AntiSpam::ipHash($request->ip);
        $header = $request->header('authorization');
        if (!str_starts_with($header, 'Basic ') || AntiSpam::count($bucket, 900) >= 10) {
            return false;
        }
        $ok = hash_equals(Conf::str('onec_login') . ':' . Conf::str('onec_password'), (string)base64_decode(substr($header, 6), true));
        $ok ? AntiSpam::clear($bucket) : AntiSpam::hit($bucket);
        return $ok;
    }

    private static function startSession(): string
    {
        $token = Security::token();
        Database::write(static function (PDO $pdo) use ($token): void {
            $pdo->prepare('DELETE FROM mod_shop_b2b_sessions WHERE expires_at < ?')->execute([time()]);
            $pdo->prepare('INSERT INTO mod_shop_b2b_sessions (token_hash, client_id, expires_at) VALUES (?, ?, ?)')->execute([Security::hashToken($token), self::SESSION_OWNER, time() + self::SESSION]);
        });
        return $token;
    }

    private static function session(ModuleRequest $request): bool
    {
        $token = $request->cookie('exchange');
        return $token !== '' && (bool)Database::value('SELECT 1 FROM mod_shop_b2b_sessions WHERE token_hash = ? AND client_id = ? AND expires_at > ?', [Security::hashToken($token), self::SESSION_OWNER, time()]);
    }

    // Файлы

    public static function dir(): string
    {
        return AGECMS_DATA . '/module_files/shop_b2b/exchange';
    }

    private static function init(string $type): ModuleResponse
    {
        if ($type === 'catalog') {
            foreach (glob(self::dir() . '/*') ?: [] as $old) {
                @unlink($old);
            }
        }
        $post = trim((string)ini_get('post_max_size'));
        $bytes = (int)$post * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($post, -1))] ?? 1);
        return ModuleResponse::text("zip=no\nfile_limit=" . ($bytes > 0 ? min(self::CHUNK, $bytes) : self::CHUNK));
    }

    /** Файл приходит частями с одним именем, части дописываются. Имя на диске своё: присланному пути доверять нельзя. */
    private static function file(string $type, string $name, string $bytes): ModuleResponse
    {
        $path = self::path($name);
        if ($bytes === '') {
            throw new ValidationException(['Пришёл пустой файл. Проверьте post_max_size в настройках PHP']);
        }
        if (!is_dir(self::dir()) && !@mkdir(self::dir(), 0700, true) && !is_dir(self::dir())) {
            throw new ValidationException(['Нет прав на папку data/module_files']);
        }
        if (@file_put_contents($path, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) {
            throw new ValidationException(['Файл не записан: проверьте место на диске']);
        }
        // Старые конфигурации после документов не просят import, поэтому целый файл разбираем сразу, а часть ждёт продолжения.
        if ($type === 'sale' && str_contains(substr((string)file_get_contents($path), -200), '</КоммерческаяИнформация>')) {
            self::documents($path);
        }
        return ModuleResponse::text('success');
    }

    private static function path(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        if (strlen($name) > 400 || str_contains($name, '..') || preg_match('/\.(xml|jpe?g|png|gif|webp)$/i', $name, $m) !== 1) {
            throw new ValidationException(['Такой файл сайт не принимает: ' . mb_substr($name, 0, 100)]);
        }
        return self::dir() . '/' . sha1(mb_strtolower(ltrim($name, '/'))) . strtolower($m[0]);
    }

    // Разбор каталога

    private static function import(string $type, string $name): string
    {
        $path = self::path($name);
        if (!is_file($path)) {
            return $type === 'sale' ? 'success' : "failure\nФайла {$name} на сайте нет";
        }
        if ($type === 'sale') {
            self::documents($path);
            return 'success';
        }
        $key = 'onec:pos:' . basename($path);
        $done = (int)(State::get($key) ?? 0);
        $limit = (int)ini_get('max_execution_time');
        $until = microtime(true) + ($limit > 0 ? min(20.0, $limit / 3) : 20.0);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = self::open($path);
        $seen = 0;
        $batch = [];
        $flush = static function () use (&$batch, &$done, $key): void {
            if ($batch !== []) {
                Database::write(static function (PDO $pdo) use ($batch): void {
                    foreach ($batch as [$what, $node]) {
                        $what === 'Товар' ? self::product($pdo, $node) : self::offer($pdo, $node);
                    }
                });
                $done += count($batch);
                $batch = [];
                State::set($key, $done, 86400);
            }
        };
        try {
            $more = $reader->read();
            while ($more) {
                $what = $reader->nodeType === XMLReader::ELEMENT ? $reader->localName : '';
                if ($reader->depth === 2 && in_array($what, ['Группы', 'Свойства', 'ТипыЦен', 'Склады'], true)) {
                    if ($done === 0) {
                        self::directory($what, self::node($reader));
                    }
                    $more = $reader->next();
                    continue;
                }
                if ($reader->depth === 3 && ($what === 'Товар' || $what === 'Предложение')) {
                    if (++$seen > $done + count($batch)) {
                        $batch[] = [$what, self::node($reader)];
                        if (count($batch) >= self::BATCH) {
                            $flush();
                            if (microtime(true) > $until) {
                                return "progress\nОбработано {$done}";
                            }
                        }
                    }
                    $more = $reader->next();
                    continue;
                }
                $more = $reader->read();
            }
            foreach (libxml_get_errors() as $error) {
                if ($error->level >= LIBXML_ERR_ERROR) {
                    throw new ValidationException(["Файл {$name} повреждён: " . trim($error->message)]);
                }
            }
            $flush();
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        State::forget($key);
        @unlink($path);
        State::set('onec:last', ['at' => ag_now(), 'file' => basename(str_replace('\\', '/', $name)), 'rows' => $done]);
        return 'success';
    }

    private static function open(string $path): XMLReader
    {
        // Описания типов в файлах 1С не бывает, а в чужом файле это способ читать файлы сервера.
        if (stripos((string)file_get_contents($path, false, null, 0, 4096), '<!DOCTYPE') !== false) {
            throw new ValidationException(['Файл с DOCTYPE не принимается']);
        }
        $reader = new XMLReader();
        if (!$reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new ValidationException(['Файл не открылся']);
        }
        return $reader;
    }

    private static function node(XMLReader $reader): SimpleXMLElement
    {
        $xml = simplexml_load_string((string)preg_replace('/\sxmlns(:\w+)?="[^"]*"/u', '', $reader->readOuterXml()), SimpleXMLElement::class, LIBXML_NONET);
        return $xml === false ? throw new ValidationException(['Файл повреждён рядом с «' . $reader->localName . '»']) : $xml;
    }

    /** Справочники: разделы, свойства, типы цен, склады. Помним их между файлами: предложения приходят отдельно от товаров. */
    private static function directory(string $what, SimpleXMLElement $node): void
    {
        if ($what === 'Группы') {
            Database::write(static fn(PDO $pdo) => self::groups($pdo, $node, 0, 0));
            return;
        }
        $item = ['Свойства' => 'Свойство', 'ТипыЦен' => 'ТипЦены', 'Склады' => 'Склад'][$what];
        $map = (array)(State::get('onec:' . $what) ?? []);
        foreach ($node->{$item} as $x) {
            $entry = trim((string)$x->Наименование);
            if ($what === 'Свойства') {
                $values = [];
                foreach ($x->ВариантыЗначений->Справочник ?? [] as $v) {
                    $values[(string)$v->ИдЗначения] = trim((string)$v->Значение);
                }
                $entry = ['name' => $entry, 'values' => $values];
            }
            $map[(string)$x->Ид] = $entry;
        }
        State::set('onec:' . $what, $map);
    }

    private static function groups(PDO $pdo, SimpleXMLElement $node, int $parent, int $depth): void
    {
        foreach ($node->Группа as $g) {
            $ext = (string)$g->Ид;
            $title = mb_substr(trim((string)$g->Наименование), 0, 100);
            if ($ext === '' || $title === '') {
                continue;
            }
            $id = Database::value('SELECT id FROM mod_shop_b2b_categories WHERE ext_id = ?', [$ext]);
            if ($id) {
                $pdo->prepare('UPDATE mod_shop_b2b_categories SET title = ?, parent_id = ? WHERE id = ?')->execute([$title, $parent, $id]);
            } else {
                $pdo->prepare('INSERT INTO mod_shop_b2b_categories (parent_id, title, ext_id) VALUES (?, ?, ?)')->execute([$parent, $title, $ext]);
                $id = $pdo->lastInsertId();
            }
            if (isset($g->Группы) && $depth < 8) {
                self::groups($pdo, $g->Группы, (int)$id, $depth + 1);
            }
        }
    }

    private static function product(PDO $pdo, SimpleXMLElement $x): void
    {
        $ext = trim((string)$x->Ид);
        if ($ext === '') {
            return;
        }
        $old = Database::row('SELECT id, sku, image FROM mod_shop_b2b_products WHERE ext_id = ?', [$ext]);
        if ((string)$x['Статус'] === 'Удален' || (string)$x->ПометкаУдаления === 'true') {
            if ($old !== null) {
                Catalog::put($pdo, (int)$old['id'], ['active' => 0]);
            }
            return;
        }
        $details = [];
        foreach ($x->ЗначенияРеквизитов->ЗначениеРеквизита ?? [] as $r) {
            $details[(string)$r->Наименование] = trim((string)$r->Значение);
        }
        $sku = trim((string)$x->Артикул) ?: ($details['Код'] ?? '');
        if ($old === null && $sku !== '') {
            // Товар завели на сайте раньше, чем включили обмен: узнаём его по артикулу, а не создаём второй.
            $old = Database::row('SELECT id, sku, image FROM mod_shop_b2b_products WHERE sku = ? AND ext_id IS NULL', [$sku]);
        }
        $f = ['ext_id' => $ext, 'ext_type' => '1c', 'sku' => $old !== null && $sku === '' ? (string)$old['sku'] : Catalog::freeSku($sku, $ext, $old === null ? null : (int)$old['id']), 'title' => mb_substr(trim((string)$x->Наименование), 0, 200) ?: $ext];
        if (isset($x->Описание)) {
            $f['description'] = mb_substr(trim(strip_tags((string)$x->Описание)), 0, 20000);
        }
        if (isset($x->Группы->Ид)) {
            $f['category_id'] = (int)Database::value('SELECT id FROM mod_shop_b2b_categories WHERE ext_id = ?', [(string)$x->Группы->Ид]);
        }
        if ((float)str_replace(',', '.', $details['Вес'] ?? '0') > 0) {
            $f['weight'] = (int)round((float)str_replace(',', '.', $details['Вес']) * 1000);
        }
        $attrs = [];
        if (trim((string)($x->Изготовитель->Наименование ?? '')) !== '') {
            $attrs['Производитель'] = trim((string)$x->Изготовитель->Наименование);
        }
        $known = (array)(State::get('onec:Свойства') ?? []);
        foreach ($x->ЗначенияСвойств->ЗначенияСвойства ?? [] as $v) {
            $property = $known[(string)$v->Ид] ?? null;
            $value = trim((string)$v->Значение);
            $value = $property['values'][$value] ?? $value;
            if ($property !== null && $value !== '') {
                $attrs[$property['name']] = mb_substr($value, 0, 300);
            }
        }
        if ($attrs !== [] || isset($x->ЗначенияСвойств)) {
            $f['attrs'] = $attrs;
        }
        $image = isset($x->Картинка[0]) ? self::image((string)$x->Картинка[0]) : '';
        if ($image !== '') {
            $f['image'] = $image;
        }
        $id = Catalog::put($pdo, $old === null ? null : (int)$old['id'], $f);
        if ($image !== '') {
            Catalog::dropImage((string)($old['image'] ?? ''));
        }
        // Цвета и размеры этого товара живут отдельными строками и показывают его же описание и раздел.
        foreach (Database::rows('SELECT id, image FROM mod_shop_b2b_products WHERE grp = ? AND id <> ?', [$ext, $id]) as $variant) {
            Catalog::put($pdo, (int)$variant['id'], array_intersect_key($f, ['category_id' => 1, 'description' => 1, 'image' => 1]));
        }
    }

    /** Фото из обмена кладём в медиатеку модуля; битый файл не мешает товару. */
    private static function image(string $name): string
    {
        try {
            $path = self::path($name);
            if (!is_file($path)) {
                return '';
            }
            $mime = (string)(getimagesize($path)['mime'] ?? '');
            $url = in_array($mime, ModuleUpload::KINDS['image'], true) ? (new ModuleUpload('shop_b2b', basename($path), 'image', $mime, (int)filesize($path), $path, true))->toMedia() : '';
            @unlink($path);
            return $url;
        } catch (Throwable $e) {
            Logger::log('warning', 'shop_b2b.onec_image', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            return '';
        }
    }

    /** Предложение: цены и остатки товара или его варианта (Ид вида «товар#характеристика»). */
    private static function offer(PDO $pdo, SimpleXMLElement $x): void
    {
        $ext = trim((string)$x->Ид);
        [$base, $variant] = array_pad(explode('#', $ext, 2), 2, '');
        $product = Database::row('SELECT id FROM mod_shop_b2b_products WHERE ext_id = ?', [$ext]);
        if ($product === null && $variant !== '') {
            $parent = Database::row('SELECT * FROM mod_shop_b2b_products WHERE ext_id = ?', [$base]);
            if ($parent === null) {
                return;
            }
            $attrs = [];
            foreach ($x->ХарактеристикиТовара->ХарактеристикаТовара ?? [] as $c) {
                $attrs[trim((string)$c->Наименование)] = mb_substr(trim((string)$c->Значение), 0, 300);
            }
            $title = $attrs === [] ? (trim((string)$x->Наименование) ?: $parent['title']) : $parent['title'] . ' (' . implode(', ', $attrs) . ')';
            $product = ['id' => Catalog::put($pdo, null, ['ext_id' => $ext, 'ext_type' => '1c', 'grp' => $base, 'sku' => Catalog::freeSku(mb_substr((string)$parent['sku'], 0, 40) . '-' . substr(sha1($variant), 0, 6), $ext),
                'title' => mb_substr($title, 0, 200), 'attrs' => $attrs + Catalog::attrs($parent), 'category_id' => $parent['category_id'], 'description' => $parent['description'], 'image' => $parent['image'], 'weight' => $parent['weight']])];
        }
        if ($product === null) {
            return;
        }
        $id = (int)$product['id'];
        if (isset($x->Цены->Цена)) {
            $types = (array)(State::get('onec:ТипыЦен') ?? []);
            foreach ($x->Цены->Цена as $p) {
                $type = (string)$p->ИдТипаЦены;
                $group = Conf::priceGroup((string)($types[$type] ?? $type), max(1, count($types)));
                $kopecks = Catalog::kopecks((string)$p->ЦенаЗаЕдиницу, 'Цена');
                if ($group === '') {
                    Catalog::put($pdo, $id, ['price' => $kopecks]);
                } elseif ($group !== null) {
                    Catalog::price($pdo, $id, $group, $kopecks);
                }
            }
        }
        $names = (array)(State::get('onec:Склады') ?? []);
        $places = [];
        $sum = null;
        foreach ($x->Склад as $s) {
            $places[$names[(string)$s['ИдСклада']] ?? 'Склад'] = self::number((string)$s['КоличествоНаСкладе']);
        }
        foreach ($x->Склады->Склад ?? [] as $s) {
            $places[$names[(string)$s['ИдСклада']] ?? 'Склад'] = self::number((string)$s['КоличествоНаСкладе']);
        }
        foreach ($x->Остатки->Остаток ?? [] as $s) {
            if (isset($s->Склад)) {
                foreach ($s->Склад as $w) {
                    $places[$names[(string)$w->Ид] ?? 'Склад'] = self::number((string)$w->Количество);
                }
            } else {
                $sum = self::number((string)$s->Количество);
            }
        }
        if (isset($x->Количество)) {
            $sum = self::number((string)$x->Количество);
        }
        if ($places !== []) {
            Catalog::stocks($pdo, $id, $places);
            $sum ??= array_sum($places);
        }
        if ($sum !== null) {
            Catalog::put($pdo, $id, ['stock' => max(0, $sum - Orders::unsent($id, !Conf::on('onec_reserve')))]);
        }
    }

    private static function number(string $s): int
    {
        return max(0, (int)floor((float)str_replace([' ', "\u{a0}", ','], ['', '', '.'], $s)));
    }

    // Заказы

    private static function orders(): string
    {
        $rows = Database::rows('SELECT o.*, c.company, c.inn FROM mod_shop_b2b_orders o LEFT JOIN mod_shop_b2b_clients c ON c.id = o.client_id WHERE o.synced_rev < o.rev ORDER BY o.id LIMIT 300');
        $w = new XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('КоммерческаяИнформация');
        $w->writeAttribute('ВерсияСхемы', '2.05');
        $w->writeAttribute('ДатаФормирования', gmdate('Y-m-d\TH:i:s'));
        $el = static fn(string $name, mixed $value) => $w->writeElement($name, (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string)$value));
        $sum = static fn(int $kopecks): string => number_format($kopecks / 100, 2, '.', '');
        $details = static function (array $pairs) use ($w, $el): void {
            $w->startElement('ЗначенияРеквизитов');
            foreach ($pairs as $name => $value) {
                $w->startElement('ЗначениеРеквизита');
                $el('Наименование', $name);
                $el('Значение', $value);
                $w->endElement();
            }
            $w->endElement();
        };
        foreach ($rows as $o) {
            $who = (string)($o['company'] ?? '') !== '' ? (string)$o['company'] : (string)$o['name'];
            $w->startElement('Документ');
            $el('Ид', $o['id']);
            $el('Номер', $o['id']);
            $el('Дата', substr((string)$o['created_at'], 0, 10));
            $el('Время', substr((string)$o['created_at'], 11, 8));
            $el('ХозОперация', 'Заказ товара');
            $el('Роль', 'Продавец');
            $el('Валюта', 'руб');
            $el('Курс', '1');
            $el('Сумма', $sum((int)$o['total']));
            $w->startElement('Контрагенты');
            $w->startElement('Контрагент');
            $el('Ид', (int)$o['client_id'] > 0 ? 'client-' . $o['client_id'] : 'guest-' . substr(sha1((string)$o['phone']), 0, 16));
            $el('Наименование', $who);
            $el('Роль', 'Покупатель');
            $el('ПолноеНаименование', $who);
            if ((string)$o['inn'] !== '') {
                $el('ИНН', $o['inn']);
            }
            $w->startElement('АдресРегистрации');
            $el('Представление', trim($o['postcode'] . ' ' . $o['city'] . ' ' . $o['address']));
            $w->endElement();
            $w->startElement('Контакты');
            foreach (['ТелефонРабочий' => $o['phone'], 'Почта' => $o['email']] as $type => $value) {
                if ($value !== '') {
                    $w->startElement('Контакт');
                    $el('Тип', $type);
                    $el('Значение', $value);
                    $w->endElement();
                }
            }
            $w->endElement();
            $w->endElement();
            $w->endElement();
            $el('Комментарий', trim($o['comment'] . "\n" . $o['delivery_title'] . ', ' . trim($o['postcode'] . ' ' . $o['city'] . ' ' . $o['address']) . "\nОплата: " . Payments::METHODS[$o['pay_method']] . ($o['tracking'] !== '' ? "\nНакладная: " . $o['tracking'] : '')));
            $w->startElement('Товары');
            foreach (Orders::accounting($o, '1c') as $i) {
                $w->startElement('Товар');
                $el('Ид', $i['ext'] !== '' ? $i['ext'] : 'site-' . $i['product_id']);
                $el('Артикул', $i['sku']);
                $el('Наименование', $i['title']);
                $w->startElement('БазоваяЕдиница');
                $w->writeAttribute('Код', '796');
                $w->writeAttribute('НаименованиеПолное', 'Штука');
                $w->text('шт');
                $w->endElement();
                $el('ЦенаЗаЕдиницу', $sum($i['price']));
                $el('Количество', $i['qty']);
                $el('Сумма', $sum($i['sum']));
                $off = $i['price'] * $i['qty'] - $i['sum'];
                if ($off > 0) {
                    $w->startElement('Скидки');
                    $w->startElement('Скидка');
                    $el('Наименование', 'Скидка и бонусы');
                    $el('Сумма', $sum($off));
                    $el('УчтеноВСумме', 'true');
                    $w->endElement();
                    $w->endElement();
                }
                $details(['ВидНоменклатуры' => 'Товар', 'ТипНоменклатуры' => 'Товар']);
                $w->endElement();
            }
            if ((int)$o['delivery'] > 0) {
                $w->startElement('Товар');
                $el('Ид', 'ORDER_DELIVERY');
                $el('Наименование', 'Доставка заказа');
                $el('ЦенаЗаЕдиницу', $sum((int)$o['delivery']));
                $el('Количество', 1);
                $el('Сумма', $sum((int)$o['delivery']));
                $details(['ВидНоменклатуры' => 'Услуга', 'ТипНоменклатуры' => 'Услуга']);
                $w->endElement();
            }
            $w->endElement();
            $details(['Метод оплаты' => Payments::METHODS[$o['pay_method']], 'Заказ оплачен' => Orders::due($o) === 0 ? 'true' : 'false', 'Доставка разрешена' => $o['status'] === 'confirmed' ? 'true' : 'false',
                'Отменен' => $o['status'] === 'cancelled' ? 'true' : 'false', 'Финальный статус' => $o['status'] === 'done' ? 'true' : 'false', 'Статус заказа' => Orders::STATUSES[$o['status']]]);
            $w->endElement();
        }
        $w->endElement();
        $w->endDocument();
        // Помним, какую именно версию заказа отдали: изменившийся за это время заказ уйдёт в следующий раз.
        Database::write(static function (PDO $pdo) use ($rows): void {
            foreach ($rows as $o) {
                $pdo->prepare('UPDATE mod_shop_b2b_orders SET sent_rev = ? WHERE id = ?')->execute([$o['rev'], $o['id']]);
            }
        });
        return $w->outputMemory();
    }

    private static function confirmed(): ModuleResponse
    {
        Database::write(static fn(PDO $pdo) => $pdo->exec('UPDATE mod_shop_b2b_orders SET synced_rev = sent_rev WHERE sent_rev > synced_rev'));
        State::set('onec:orders', ['at' => ag_now()]);
        return ModuleResponse::text('success');
    }

    /** Документы из 1С: отгрузка, оплата, отмена. */
    private static function documents(string $path): void
    {
        $reader = self::open($path);
        $more = $reader->read();
        while ($more) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Документ') {
                $more = $reader->read();
                continue;
            }
            $x = self::node($reader);
            $more = $reader->next();
            $id = (int)(ctype_digit((string)$x->Ид) ? (string)$x->Ид : (string)$x->Номер);
            if (!Database::value('SELECT 1 FROM mod_shop_b2b_orders WHERE id = ?', [$id])) {
                continue;
            }
            $d = [];
            foreach ($x->ЗначенияРеквизитов->ЗначениеРеквизита ?? [] as $r) {
                $d[(string)$r->Наименование] = trim((string)$r->Значение);
            }
            $named = array_search(mb_strtolower($d['Статус заказа'] ?? ''), Orders::STATUSES, true);
            $status = match (true) {
                ($d['ПометкаУдаления'] ?? '') === 'true' || ($d['Отменен'] ?? '') === 'true' => 'cancelled',
                is_string($named) && $named !== 'new' => $named,
                ($d['Номер отгрузки по 1С'] ?? '') !== '' || ($d['Дата отгрузки по 1С'] ?? '') !== '' || ($d['Отгружен'] ?? '') === 'true' => 'shipped',
                ($d['Проведен'] ?? '') === 'true' => 'confirmed',
                default => '',
            };
            Orders::fromAccounting($id, $status, ($d['Дата оплаты по 1С'] ?? '') !== '' || ($d['Номер оплаты по 1С'] ?? '') !== '', '1С');
        }
        $reader->close();
        @unlink($path);
    }

    private static function query(ModuleRequest $request, string $key): string
    {
        return is_string($request->query[$key] ?? null) ? $request->query[$key] : '';
    }

    private static function fail(string $text, int $status = 200): ModuleResponse
    {
        return ModuleResponse::text("failure\n" . $text, $status);
    }
}
