<?php
declare(strict_types=1);

// Admin panel: sign in, pages with a block editor, menus, site settings, history with rollback, leads, system.
// All writes are POST with a CSRF token, or JSON to admin/api.php with the X-CSRF-Token header.
// Content changes go through the same queue and the same validation as the agent API.
require __DIR__ . '/../core/bootstrap.php';

use AgeCMS\{AgeCMSException, AntiSpam, Audit, Auth, Backup, Background, Cache, CircuitBreaker, Config, Cron, Database, ForbiddenException, Installer, Mailer, Media, ModuleInstaller, Pages, Queue, Embedding, IndexNow, Scheduler, Security, Seo, ServerSetup, SkillRegistry, Slug, TelegramProxies, Tokens, Updater, Updates};

header('Cache-Control: no-store');
foreach (require __DIR__ . '/../core/security-headers.php' as $name => $value) {
    header($name . ': ' . $value);
}

if (!Installer::installed() || !Database::exists()) {
    http_response_code(503);
    echo 'AgeCMS is not installed. Run php bin/install.php';
    exit;
}

// After the page is sent: finish queued work, ping search engines, re-cache the pages that changed. No cron needed.
Background::afterResponse(true);

$flash = '';
$error = '';
$newToken = '';
$newPassword = null;
$newAgent = null;
$envResult = null;
$proxyCheck = null;
$recoveryCodes = null;
$notice = '';
$user = Auth::user();
// Set by the router for /admin/m/<module>/...: a page that a module declared in its manifest (ModuleAdmin).
$adminModule = $GLOBALS['AGECMS_ADMIN_MODULE'] ?? null;
$moduleReply = null;
$section = in_array($_GET['s'] ?? '', ['overview', 'pages', 'edit', 'media', 'trash', 'menus', 'settings', 'history', 'leads', 'users', 'agents', 'system', 'module_settings', 'forgot', 'reset'], true) ? (string)$_GET['s'] : 'overview';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $adminModule === null) {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'login') {
            $signedIn = Auth::login((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
            if ($signedIn === null) {
                $error = 'Неверный логин или пароль';
            } elseif (empty($signedIn['second_factor'])) {
                header('Location: /admin/');
                exit;
            }
        } elseif ($action === 'login_2fa') {
            if (Auth::completeSecondFactor((string)($_POST['code'] ?? '')) === null) {
                $error = Auth::pendingSecondFactor() === null ? 'Время входа истекло, начните заново' : 'Код не подошёл';
            } else {
                header('Location: /admin/');
                exit;
            }
        } elseif ($action === 'login_2fa_cancel') {
            Auth::cancelSecondFactor();
        } elseif ($action === 'forgot') {
            // Same answer whether or not the account exists. The link goes only to the address stored for it.
            Auth::requestReset((string)($_POST['identifier'] ?? ''));
            $notice = 'Если такой пользователь есть и для него указана почта, мы отправили письмо со ссылкой. Она действует один час.';
            $section = 'forgot';
        } elseif ($action === 'reset_password') {
            if ((string)($_POST['new_password'] ?? '') !== (string)($_POST['new_password2'] ?? '')) {
                $section = 'reset';
                $_GET['token'] = (string)($_POST['token'] ?? '');
                throw new AgeCMSException('Пароли не совпадают');
            }
            try {
                Auth::completeReset((string)($_POST['token'] ?? ''), (string)($_POST['new_password'] ?? ''));
            } catch (AgeCMSException $e) {
                $section = 'reset';
                $_GET['token'] = (string)($_POST['token'] ?? '');
                throw $e;
            }
            header('Location: /admin/?reset=ok');
            exit;
        } elseif ($user !== null) {
            if (!Auth::checkCsrf($_POST['csrf'] ?? null)) {
                throw new AgeCMSException('Сессия устарела, обновите страницу');
            }
            $actor = Auth::actor();
            switch ($action) {
                case 'logout':
                    Auth::logout();
                    header('Location: /admin/');
                    exit;
                case 'page_create':
                    $slug = trim((string)($_POST['slug'] ?? ''), " \t/");
                    if ($slug === '') {
                        // The address is optional: it is made from the title (Cyrillic transliterated), under the parent page if one is chosen.
                        $slug = Slug::free((string)($_POST['title'] ?? ''), (string)($_POST['parent_slug'] ?? ''));
                    }
                    $fields = ['title' => (string)($_POST['title'] ?? ''), 'schema_type' => (string)($_POST['schema_type'] ?? 'WebPage'), 'is_published' => 0, 'blocks' => []];
                    if (($_POST['parent_slug'] ?? '') !== '') {
                        $fields['parent_slug'] = (string)$_POST['parent_slug'];
                    }
                    Queue::submit($actor, 'create_page', ['slug' => $slug, 'fields' => $fields]);
                    header('Location: /admin/?s=edit&slug=' . rawurlencode($slug) . '&new=1');
                    exit;
                case 'settings_save':
                    // Each tab of the settings page posts its own keys; a form without a tab is the older one with name and description.
                    $keys = match ((string)($_POST['tab'] ?? '')) {
                        'main' => ['site_name', 'org_logo', 'org_phone', 'org_phone2', 'org_email', 'org_inn', 'org_legal_name', 'org_address'],
                        'site' => ['site_description', 'og_image', 'llms_text'],
                        default => ['site_name', 'site_description', 'llms_text'],
                    };
                    $values = [];
                    foreach ($keys as $key) {
                        if (isset($_POST[$key])) {
                            $values[$key] = (string)$_POST[$key];
                        }
                    }
                    $logo = admin_uploaded('org_logo_file');
                    if ($logo !== null && in_array('org_logo', $keys, true)) {
                        $values['org_logo'] = $logo;
                    }
                    $preview = admin_uploaded('og_image_file');
                    if ($preview !== null && in_array('og_image', $keys, true)) {
                        $values['og_image'] = $preview;
                    }
                    $result = Queue::submit($actor, 'set_settings', ['values' => $values]);
                    $flash = $result['changed'] ? 'Настройки сохранены, ревизия #' . $result['revision_id'] : 'Без изменений';
                    $section = 'settings';
                    break;
                case 'cookie_save':
                    $result = Queue::submit($actor, 'set_settings', ['values' => [
                        'cookie_banner' => isset($_POST['cookie_banner']) ? '1' : '0',
                        'cookie_text' => (string)($_POST['cookie_text'] ?? ''),
                        'cookie_policy_url' => (string)($_POST['cookie_policy_url'] ?? ''),
                    ]]);
                    $flash = $result['changed'] ? 'Плашка о cookie сохранена, ревизия #' . $result['revision_id'] : 'Без изменений';
                    $section = 'settings';
                    break;
                case 'consent_save':
                    $result = Queue::submit($actor, 'set_settings', ['values' => ['lead_consent' => isset($_POST['lead_consent']) ? '1' : '0']]);
                    $flash = $result['changed'] ? 'Настройка согласия сохранена, ревизия #' . $result['revision_id'] : 'Без изменений';
                    $section = 'settings';
                    break;
                case 'theme_settings_save':
                    // Fields of the active theme (theme.json "settings"), the tab is the section: theme.header.*, theme.footer.*
                    $part = (string)($_POST['tab'] ?? '');
                    $declared = \AgeCMS\Theme::settings(\AgeCMS\Theme::active())[$part]['fields'] ?? [];
                    $values = [];
                    foreach ($declared as $name => $spec) {
                        $posted = $_POST['t'][$name] ?? null;
                        if (is_string($posted)) {
                            $values["theme.{$part}.{$name}"] = $posted;
                        }
                        $file = !empty($spec['media']) ? admin_uploaded('tf_' . $name) : null;
                        if ($file !== null) {
                            $values["theme.{$part}.{$name}"] = $file;
                        }
                    }
                    $result = Queue::submit($actor, 'set_settings', ['values' => $values]);
                    $flash = $result['changed'] ? 'Настройки сохранены, ревизия #' . $result['revision_id'] : 'Без изменений';
                    $section = 'settings';
                    break;
                case 'analytics_save':
                    $options = array_values(array_intersect(array_keys(\AgeCMS\Analytics::METRIKA_OPTIONS), (array)($_POST['yandex_metrika_options'] ?? [])));
                    $result = Queue::submit($actor, 'set_settings', ['values' => [
                        'yandex_metrika_id' => trim((string)($_POST['yandex_metrika_id'] ?? '')),
                        'yandex_metrika_options' => implode(',', $options),
                        'yandex_metrika_load' => isset($_POST['yandex_metrika_now']) ? 'now' : '',
                        'yandex_webmaster' => trim((string)($_POST['yandex_webmaster'] ?? '')),
                        'verification_tags' => (string)($_POST['verification_tags'] ?? ''),
                    ]]);
                    $flash = $result['changed'] ? 'Аналитика и подтверждения сохранены, ревизия #' . $result['revision_id'] : 'Без изменений';
                    $section = 'settings';
                    break;
                case 'page_delete':
                    $slug = (string)($_POST['slug'] ?? '');
                    Queue::submit($actor, 'delete_page', ['slug' => $slug]);
                    $flash = 'Страница /' . $slug . ' перенесена в корзину. Вернуть её можно в разделе «Корзина».';
                    $section = 'pages';
                    break;
                case 'page_restore':
                    $slug = (string)($_POST['slug'] ?? '');
                    Queue::submit($actor, 'restore_page', ['slug' => $slug]);
                    header('Location: /admin/?s=edit&slug=' . rawurlencode($slug) . '&restored=1');
                    exit;
                case 'page_rename':
                    $slug = (string)($_POST['slug'] ?? '');
                    $newSlug = trim((string)($_POST['new_slug'] ?? ''), " \t/");
                    Queue::submit($actor, 'rename_page', ['slug' => $slug, 'new_slug' => $newSlug]);
                    header('Location: /admin/?s=edit&slug=' . rawurlencode($newSlug) . '&renamed=' . rawurlencode($slug));
                    exit;
                case 'media_upload':
                    Security::requirePermission($actor, 'content.write');
                    $files = $_FILES['files'] ?? null;
                    $done = 0;
                    if (is_array($files) && is_array($files['name'] ?? null)) {
                        foreach (array_keys($files['name']) as $i) {
                            if ((int)$files['error'][$i] === UPLOAD_ERR_NO_FILE) {
                                continue;
                            }
                            Media::saveUpload(['name' => $files['name'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]]);
                            $done++;
                        }
                    }
                    if ($done === 0) {
                        throw new AgeCMSException('Выберите картинку');
                    }
                    $flash = 'Загружено: ' . $done;
                    $section = 'media';
                    break;
                case 'media_delete':
                    Security::requirePermission($actor, 'content.write');
                    Media::trash((string)($_POST['name'] ?? ''));
                    $flash = 'Картинка перенесена в корзину. Вернуть её можно в разделе «Корзина».';
                    $section = 'media';
                    break;
                case 'media_restore':
                    Security::requirePermission($actor, 'content.write');
                    Media::restore((string)($_POST['name'] ?? ''));
                    $flash = 'Картинка возвращена в медиатеку';
                    $section = 'trash';
                    break;
                case 'media_purge':
                    Security::requirePermission($actor, 'system.manage');
                    Media::purge((string)($_POST['name'] ?? ''));
                    $flash = 'Картинка удалена навсегда';
                    $section = 'trash';
                    break;
                case 'redirect_add':
                    $result = Queue::submit($actor, 'add_redirects', ['items' => [['from' => trim((string)($_POST['from'] ?? '')), 'to' => trim((string)($_POST['to'] ?? ''))]]]);
                    $flash = $result['changed'] ? 'Редирект сохранён' : 'Такой редирект уже есть';
                    $section = 'settings';
                    $_GET['tab'] = 'redirects';
                    break;
                case 'redirect_remove':
                    $result = Queue::submit($actor, 'remove_redirects', ['from' => [(string)($_POST['from'] ?? '')]]);
                    $flash = $result['changed'] ? 'Редирект удалён' : 'Такого редиректа уже нет';
                    $section = 'settings';
                    $_GET['tab'] = 'redirects';
                    break;
                case 'page_purge':
                    $slug = (string)($_POST['slug'] ?? '');
                    Queue::submit($actor, 'purge_page', ['slug' => $slug]);
                    $flash = 'Страница /' . $slug . ' удалена навсегда';
                    $section = 'trash';
                    break;
                case 'user_create':
                    Security::requirePermission($actor, 'system.manage');
                    $own = ($_POST['password_mode'] ?? 'generate') === 'own';
                    $password = $own ? (string)($_POST['password'] ?? '') : Auth::generatePassword();
                    Auth::createUser((string)($_POST['username'] ?? ''), $password, (string)($_POST['role'] ?? 'editor'), (string)($_POST['email'] ?? ''));
                    if (!$own) {
                        $newPassword = ['user' => (string)$_POST['username'], 'value' => $password];
                    }
                    $flash = 'Пользователь ' . (string)$_POST['username'] . ' создан';
                    $section = 'users';
                    break;
                case 'user_email':
                    Security::requirePermission($actor, 'system.manage');
                    Auth::setEmail((int)($_POST['id'] ?? 0), (string)($_POST['email'] ?? ''));
                    $flash = 'Почта сохранена';
                    $section = 'users';
                    break;
                case 'email_change':
                    Auth::changeOwnEmail((int)$user['id'], (string)($_POST['current_password'] ?? ''), (string)($_POST['email'] ?? ''));
                    $flash = 'Почта сохранена';
                    $section = 'users';
                    break;
                case 'mail_save':
                    Security::requirePermission($actor, 'system.manage');
                    $from = trim((string)($_POST['mail_from'] ?? ''));
                    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
                        throw new AgeCMSException('Адрес отправителя записан неверно');
                    }
                    $transport = (string)($_POST['mail_transport'] ?? 'mail');
                    $secure = (string)($_POST['smtp_secure'] ?? 'ssl');
                    $old = (array)Config::get('mail.smtp', []);
                    $pass = (string)($_POST['smtp_pass'] ?? '');
                    $leadsTo = [];
                    foreach (preg_split('~[,;\s]+~', (string)($_POST['leads_to'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $addr) {
                        if (filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
                            throw new AgeCMSException('Адрес для заявок записан неверно: ' . $addr);
                        }
                        $leadsTo[] = $addr;
                    }
                    Config::set('mail', [
                        'leads_notify' => isset($_POST['leads_notify']),
                        'leads_to' => implode(', ', array_slice($leadsTo, 0, 5)),
                        'transport' => in_array($transport, ['mail', 'smtp'], true) ? $transport : 'mail',
                        'from' => $from,
                        'from_name' => mb_substr(trim((string)($_POST['mail_from_name'] ?? '')), 0, 80),
                        'smtp' => [
                            'host' => trim((string)($_POST['smtp_host'] ?? '')),
                            'port' => max(1, min(65535, (int)($_POST['smtp_port'] ?? 465))),
                            'secure' => in_array($secure, ['ssl', 'tls', ''], true) ? $secure : 'ssl',
                            'user' => trim((string)($_POST['smtp_user'] ?? '')),
                            'pass' => $pass !== '' ? $pass : (string)($old['pass'] ?? ''),
                        ],
                    ]);
                    Audit::record(Audit::MAIL, 'Настройки почты: ' . ($transport === 'smtp' ? "отправка через SMTP {$_POST['smtp_host']}" : 'отправка средствами сервера') . ', заявки ' . (isset($_POST['leads_notify']) ? 'на почту' : 'не отправляются'));
                    $flash = 'Настройки почты сохранены';
                    $section = 'settings';
                    break;
                case 'mail_test':
                    Security::requirePermission($actor, 'system.manage');
                    $to = (string)($user['email'] ?? '');
                    if ($to === '') {
                        throw new AgeCMSException('Сначала укажите свою почту в разделе «Пользователи»');
                    }
                    Audit::record(Audit::MAIL, 'Отправлено тестовое письмо на ' . Mailer::mask($to));
                    Mailer::send($to, 'Проверка почты AgeCMS', "Это тестовое письмо. Если вы его читаете, сброс пароля по почте будет работать.\n");
                    $flash = 'Тестовое письмо отправлено на ' . Mailer::mask($to);
                    $section = 'settings';
                    break;
                case 'user_role':
                    Security::requirePermission($actor, 'system.manage');
                    Auth::changeRole((int)($_POST['id'] ?? 0), (string)($_POST['role'] ?? ''), (int)$user['id']);
                    $flash = 'Роль изменена';
                    $section = 'users';
                    break;
                case 'user_delete':
                    Security::requirePermission($actor, 'system.manage');
                    Auth::deleteUser((int)($_POST['id'] ?? 0), (int)$user['id']);
                    $flash = 'Пользователь удалён';
                    $section = 'users';
                    break;
                case 'user_reset':
                    Security::requirePermission($actor, 'system.manage');
                    $target = Database::row('SELECT id, username FROM users WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
                    if ($target === null) {
                        throw new AgeCMSException('Пользователь не найден');
                    }
                    $password = Auth::generatePassword();
                    Auth::resetPassword((int)$target['id'], $password);
                    $newPassword = ['user' => $target['username'], 'value' => $password];
                    $flash = 'Новый пароль для ' . $target['username'] . ' создан';
                    $section = 'users';
                    break;
                case 'password_change':
                    if ((string)($_POST['new_password'] ?? '') !== (string)($_POST['new_password2'] ?? '')) {
                        throw new AgeCMSException('Новые пароли не совпадают');
                    }
                    Auth::changeOwnPassword((int)$user['id'], (string)($_POST['current_password'] ?? ''), (string)($_POST['new_password'] ?? ''));
                    $flash = 'Пароль изменён';
                    $section = 'users';
                    break;
                case 'rollback':
                    $result = Queue::submit($actor, 'rollback', ['slug' => (string)$_POST['slug'], 'revision_id' => (int)$_POST['revision']]);
                    $flash = 'Откат выполнен, новая ревизия #' . ($result['revision_id'] ?? '-');
                    $section = 'history';
                    break;
                case 'unfreeze':
                    Security::requirePermission($actor, 'system.manage');
                    CircuitBreaker::unfreeze();
                    $flash = 'Запись снова разрешена';
                    break;
                case 'backup':
                    Security::requirePermission($actor, 'system.manage');
                    $backup = basename(Backup::create());
                    Audit::record(Audit::BACKUP, "Создан бэкап {$backup}");
                    $flash = 'Бэкап создан: ' . $backup;
                    $section = 'system';
                    break;
                case 'clear_cache':
                    Security::requirePermission($actor, 'cache.clear');
                    $cleared = Cache::clearAll();
                    Audit::record(Audit::SYSTEM, "Очищен кэш страниц (файлов: {$cleared})");
                    $flash = 'Кэш очищен, файлов: ' . $cleared;
                    $section = 'system';
                    break;
                case 'agent_access_save':
                    Security::requirePermission($actor, 'system.manage');
                    Config::set('agent_access.self_issue', isset($_POST['self_issue']));
                    Config::set('backup.before_agent', isset($_POST['before_agent']));
                    $days = (int)($_POST['token_days'] ?? 90);
                    if ($days < 0 || $days > 3650) {
                        throw new AgeCMSException('Срок токена: от 0 (без срока) до 3650 дней');
                    }
                    Config::set('agent_access.token_days', $days);
                    Audit::record(Audit::TOKENS, 'Доступ агентов: токены на ' . ($days > 0 ? $days . ' дн.' : 'без срока') . ', самостоятельная выдача ' . (isset($_POST['self_issue']) ? 'разрешена' : 'запрещена') . ', бэкап перед правкой агента ' . (isset($_POST['before_agent']) ? 'включён' : 'выключен'));
                    $flash = 'Настройки доступа для агентов сохранены';
                    $section = 'agents';
                    break;
                case 'updates_save':
                    Security::requirePermission($actor, 'system.manage');
                    $url = trim((string)($_POST['updates_url'] ?? ''));
                    if ($url !== '' && (strlen($url) > 500 || preg_match('~^https://[^\s"<>]+$~', $url) !== 1)) {
                        throw new AgeCMSException('Адрес проверки обновлений должен начинаться с https://');
                    }
                    Config::set('updates.url', $url);
                    Config::set('updates.auto', $url !== '' && isset($_POST['updates_auto']));
                    Audit::record(Audit::CORE, $url === '' ? 'Проверка обновлений ядра выключена' : 'Обновления ядра: адрес ' . $url . ', автоустановка ' . (isset($_POST['updates_auto']) ? 'включена' : 'выключена'));
                    $state = $url !== '' ? Updates::check() : null;
                    $flash = $url === '' ? 'Проверка обновлений выключена' : ($state['error'] !== '' ? 'Адрес сохранён, но проверить не вышло: ' . $state['error'] : 'Настройки обновлений сохранены');
                    $section = 'system';
                    break;
                case 'frame_save':
                    Security::requirePermission($actor, 'system.manage');
                    $parsed = Embedding::parse((string)($_POST['frame_ancestors'] ?? ''));
                    if ($parsed['invalid'] !== []) {
                        throw new AgeCMSException('Не принято: ' . implode(', ', array_map(static fn(string $v): string => mb_substr($v, 0, 60), array_slice($parsed['invalid'], 0, 5))) . '. Нужно слово telegram или адрес сайта вида https://example.com');
                    }
                    Config::set('security.frame_ancestors', $parsed['sources']);
                    Audit::record(Audit::SYSTEM, $parsed['sources'] === [] ? 'Показ сайта во фрейме чужих сайтов выключен' : 'Показ сайта во фрейме разрешён: ' . implode(' ', $parsed['sources']));
                    $flash = $parsed['sources'] === [] ? 'Показ сайта во фрейме выключен' : 'Список сайтов для фрейма сохранён';
                    $section = 'system';
                    break;
                case 'indexnow_save':
                    Security::requirePermission($actor, 'system.manage');
                    $on = isset($_POST['indexnow']);
                    IndexNow::switch($on);
                    Audit::record(Audit::SYSTEM, $on ? 'IndexNow включён: поисковики узнают об изменениях страниц сразу' : 'IndexNow выключен');
                    $flash = $on ? 'IndexNow включён' : 'IndexNow выключен: поисковики узнают об изменениях при обычном обходе';
                    $section = 'system';
                    break;
                case 'indexnow_all':
                    Security::requirePermission($actor, 'system.manage');
                    if (IndexNow::enabled() && ($keyProblem = IndexNow::checkKey()) !== '') {
                        throw new AgeCMSException('Не отправлено: ' . $keyProblem);
                    }
                    $queued = IndexNow::queueAll();
                    $sent = IndexNow::flush();
                    Audit::record(Audit::SYSTEM, 'IndexNow: отправлен весь сайт, адресов ' . $queued);
                    $flash = $sent > 0 ? 'Поисковики приняли адресов: ' . $sent . ($queued > $sent ? ' из ' . $queued . ', остальные уйдут сами' : '') : 'Адресов в очереди: ' . $queued . '. Сейчас поисковики их не приняли, сайт повторит сам';
                    $section = 'system';
                    break;
                case 'tg_proxy_add':
                    Security::requirePermission($actor, 'system.manage');
                    $added = array_map([TelegramProxies::class, 'label'], TelegramProxies::add((string)($_POST['proxies'] ?? '')));
                    Audit::record(Audit::SYSTEM, 'Прокси для Telegram: добавлены ' . implode(', ', $added));
                    $flash = count($added) === 1 ? 'Прокси добавлен' : 'Добавлено прокси: ' . count($added);
                    $section = 'system';
                    break;
                case 'tg_proxy_delete':
                    Security::requirePermission($actor, 'system.manage');
                    Audit::record(Audit::SYSTEM, 'Прокси для Telegram: удалён ' . TelegramProxies::remove((string)($_POST['id'] ?? '')));
                    $flash = 'Прокси удалён';
                    $section = 'system';
                    break;
                case 'tg_proxy_up':
                    Security::requirePermission($actor, 'system.manage');
                    Audit::record(Audit::SYSTEM, 'Прокси для Telegram: поднят выше ' . TelegramProxies::raise((string)($_POST['id'] ?? '')));
                    $flash = 'Порядок прокси изменён';
                    $section = 'system';
                    break;
                case 'tg_proxy_check':
                    Security::requirePermission($actor, 'system.manage');
                    $proxyCheck = TelegramProxies::check();
                    $flash = 'Отвечают прокси: ' . count(array_filter($proxyCheck, static fn(array $r): bool => $r['ok'])) . ' из ' . count($proxyCheck);
                    $section = 'system';
                    break;
                case 'task_retry':
                    Security::requirePermission($actor, 'system.manage');
                    Scheduler::retry((int)($_POST['id'] ?? 0));
                    Audit::record(Audit::SYSTEM, 'Планировщик: задача #' . (int)($_POST['id'] ?? 0) . ' поставлена на повтор');
                    $flash = 'Задача выполнится при следующем запуске планировщика';
                    $section = 'system';
                    break;
                case 'task_remove':
                    Security::requirePermission($actor, 'system.manage');
                    $task = Scheduler::remove((int)($_POST['id'] ?? 0));
                    Audit::record(Audit::SYSTEM, 'Планировщик: убрана задача ' . $task);
                    $flash = 'Задача убрана';
                    $section = 'system';
                    break;
                case 'cron_url_on':
                    Security::requirePermission($actor, 'system.manage');
                    $had = Cron::urlEnabled();
                    Cron::renewKey();
                    Audit::record(Audit::SYSTEM, $had ? 'Планировщик: адрес запуска сменён' : 'Планировщик: адрес запуска включён');
                    $flash = $had ? 'Адрес запуска сменён, прежний больше не работает' : 'Адрес запуска включён';
                    $section = 'system';
                    break;
                case 'cron_url_off':
                    Security::requirePermission($actor, 'system.manage');
                    Cron::disableUrl();
                    Audit::record(Audit::SYSTEM, 'Планировщик: адрес запуска выключен');
                    $flash = 'Адрес запуска выключен';
                    $section = 'system';
                    break;
                case 'env_install':
                    Security::requirePermission($actor, 'system.manage');
                    $which = (string)($_POST['which'] ?? '');
                    $wanted = $which === '*' ? array_column(array_filter(Installer::checks(), static fn(array $c): bool => !$c['ok']), 'label') : [$which];
                    $envResult = ServerSetup::install($wanted);
                    $flash = $envResult['ok'] ? $envResult['title'] : '';
                    $error = $envResult['ok'] ? $error : $envResult['title'];
                    $section = 'system';
                    break;
                case 'updates_check':
                    Security::requirePermission($actor, 'system.manage');
                    $state = Updates::check();
                    if ($state['error'] !== '') {
                        throw new AgeCMSException('Проверить не вышло: ' . $state['error']);
                    }
                    $flash = Updates::available() !== null ? 'Есть новая версия ' . Updates::available()['version'] : 'У вас последняя версия ' . Updates::version();
                    $section = 'system';
                    break;
                case 'module_upload':
                    Security::requirePermission($actor, 'system.manage');
                    $up = $_FILES['module_zip'] ?? null;
                    if (!is_array($up) || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$up['tmp_name'])) {
                        throw new AgeCMSException('Выберите zip-архив модуля (до 12 МБ)');
                    }
                    $done = ModuleInstaller::install(ModuleInstaller::filesFromZip((string)$up['tmp_name']), isset($_POST['replace']), (string)$user['username']);
                    $flash = 'Модуль ' . $done['name'] . ($done['replaced'] ? ' заменён' : ' установлен') . ': '
                        . ($done['status'] === 'ok' ? ($done['signed'] === null ? 'работает без подписи. Проверили код и доверяете ему? Нажмите «Подписать этим сайтом» у модуля в списке выше, и красная плашка исчезнет' : 'подпись проверена') : ($done['status'] === 'disabled' ? 'сейчас выключен' : 'заблокирован (' . $done['reason'] . ')'));
                    $section = 'system';
                    break;
                case 'module_enable':
                case 'module_disable':
                    Security::requirePermission($actor, 'system.manage');
                    ModuleInstaller::setEnabled((string)($_POST['module'] ?? ''), $action === 'module_enable', (string)$user['username']);
                    $flash = 'Модуль ' . ($_POST['module'] ?? '') . ($action === 'module_enable' ? ' включён' : ' выключен');
                    $section = 'system';
                    break;
                case 'optional_modules_save':
                    Security::requirePermission($actor, 'system.manage');
                    $module = (string)($_POST['module'] ?? '');
                    if (!isset(SkillRegistry::OPTIONAL[$module])) {
                        throw new AgeCMSException('Такой возможности нет');
                    }
                    $on = isset($_POST['enabled']);
                    if ($on === SkillRegistry::enabled($module)) {
                        $flash = 'Без изменений';
                    } else {
                        ModuleInstaller::setEnabled($module, $on, (string)$user['username']);
                        $flash = '«' . SkillRegistry::OPTIONAL[$module]['title'] . '»: ' . ($on ? 'включено, раздел появился в меню' : 'выключено, раздел убран из меню');
                    }
                    $section = 'settings';
                    break;
                case 'module_delete':
                    Security::requirePermission($actor, 'system.manage');
                    ModuleInstaller::delete((string)($_POST['module'] ?? ''), (string)$user['username']);
                    $flash = 'Модуль ' . ($_POST['module'] ?? '') . ' удалён. Копия папки лежит в data/module-backups, его данные в базе остались';
                    $section = 'system';
                    break;
                case 'module_sign':
                    Security::requirePermission($actor, 'system.manage');
                    ModuleInstaller::sign((string)($_POST['module'] ?? ''), (string)$user['username']);
                    $flash = 'Модуль ' . ($_POST['module'] ?? '') . ' подписан ключом этого сайта. Теперь любое изменение его файлов заблокирует модуль';
                    $section = 'system';
                    break;
                case 'core_update':
                    Security::requirePermission($actor, 'system.manage');
                    $state = Updates::check();
                    if ($state['error'] !== '') {
                        throw new AgeCMSException('Проверить не вышло: ' . $state['error']);
                    }
                    $done = Updater::install(null, (string)$user['username']);
                    // The new files are in place: show the result with the new code, not with what this request loaded.
                    header('Location: ' . admin_url('system', ['updated' => $done['to'], 'files' => $done['files']]), true, 303);
                    exit;
                case 'invite_create':
                    Security::requirePermission($actor, 'system.manage');
                    $role = (string)($_POST['role'] ?? 'editor');
                    $days = (int)($_POST['token_days'] ?? Config::get('agent_access.token_days', 90));
                    $code = Auth::createInvite($role, $days, (string)($_POST['note'] ?? ''), (string)$user['username']);
                    $newAgent = ['kind' => 'invite', 'secret' => $code, 'text' => agent_invite_text($code), 'hours' => max(1, (int)Config::get('agent_access.invite_hours', 24))];
                    $flash = 'Код подключения создан';
                    $section = 'agents';
                    break;
                case 'agent_user_create':
                    Security::requirePermission($actor, 'system.manage');
                    $login = 'agent-' . substr(bin2hex(random_bytes(3)), 0, 5);
                    $password = Auth::generatePassword();
                    Auth::createUser($login, $password, 'editor', '');
                    $newAgent = ['kind' => 'user', 'secret' => $password, 'text' => agent_user_text($login, $password), 'user' => $login];
                    $flash = 'Пользователь ' . $login . ' для агента создан';
                    $section = 'users';
                    break;
                case 'totp_start':
                    Auth::totpStart($user);
                    $section = 'users';
                    break;
                case 'totp_enable':
                    $recoveryCodes = Auth::totpEnable($user, (string)($_POST['code'] ?? ''));
                    $flash = 'Двухфакторный вход включён';
                    $section = 'users';
                    break;
                case 'totp_disable':
                    Auth::totpDisable($user, (string)($_POST['current_password'] ?? ''));
                    $flash = 'Двухфакторный вход выключен';
                    $section = 'users';
                    break;
                case 'user_totp_reset':
                    Security::requirePermission($actor, 'system.manage');
                    $target = Database::row('SELECT id, username FROM users WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
                    if ($target === null) {
                        throw new AgeCMSException('Пользователь не найден');
                    }
                    Auth::totpReset((int)$target['id']);
                    $flash = 'Второй шаг входа для ' . $target['username'] . ' убран, его сеансы закрыты';
                    $section = 'users';
                    break;
                case 'user_block':
                    Security::requirePermission($actor, 'system.manage');
                    $block = (string)($_POST['blocked'] ?? '1') === '1';
                    Auth::setBlocked((int)($_POST['id'] ?? 0), $block, (int)$user['id']);
                    $flash = $block ? 'Пользователь заблокирован: вход и его токены не работают' : 'Пользователь разблокирован';
                    $section = 'users';
                    break;
                case 'module_settings_save':
                    Security::requirePermission($actor, 'system.manage');
                    $module = (string)($_POST['module'] ?? '');
                    $section = 'module_settings';
                    $_GET['m'] = $module;
                    $input = [];
                    foreach ($_POST as $k => $v) {
                        if (is_string($k) && str_starts_with($k, 'f_')) {
                            $input[substr($k, 2)] = $v;
                        } elseif (is_string($k) && str_starts_with($k, 'clear_f_')) {
                            $input['clear_' . substr($k, 8)] = $v;
                        }
                    }
                    $changed = \AgeCMS\ModuleSettings::save($module, $input);
                    $flash = $changed === [] ? 'Без изменений' : 'Настройки сохранены: ' . implode(', ', \AgeCMS\ModuleSettings::labels($module, $changed));
                    break;
                case 'token_create':
                    Security::requirePermission($actor, 'system.manage');
                    $newToken = Auth::createToken((string)$_POST['name'], (string)$_POST['role'], max(0, (int)($_POST['days'] ?? 0)));
                    $flash = 'Токен создан. Скопируйте его сейчас, второй раз он не показывается.';
                    $section = 'agents';
                    break;
                case 'token_revoke':
                    Security::requirePermission($actor, 'system.manage');
                    isset($_POST['id']) ? Tokens::revoke((int)$_POST['id']) : Auth::revokeToken((string)($_POST['name'] ?? ''));
                    $flash = 'Токен отозван: агент сразу потерял доступ';
                    $section = 'agents';
                    break;
                case 'token_freeze':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::freeze((int)($_POST['id'] ?? 0), (int)($_POST['hours'] ?? 24), (string)($_POST['reason'] ?? ''));
                    $flash = 'Токен заморожен: агент получит отказ до конца срока, потом снова сможет работать';
                    $section = 'agents';
                    break;
                case 'token_unfreeze':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::unfreeze((int)($_POST['id'] ?? 0));
                    $flash = 'Токен разморожен';
                    $section = 'agents';
                    break;
                case 'token_block':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::block((int)($_POST['id'] ?? 0), (string)($_POST['reason'] ?? ''));
                    $flash = 'Токен заблокирован: агент не сможет работать, пока вы не снимете блокировку';
                    $section = 'agents';
                    break;
                case 'token_unblock':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::unblock((int)($_POST['id'] ?? 0));
                    $flash = 'Токен разблокирован';
                    $section = 'agents';
                    break;
                case 'token_role':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::setRole((int)($_POST['id'] ?? 0), (string)($_POST['role'] ?? ''));
                    $flash = 'Роль токена изменена';
                    $section = 'agents';
                    break;
                case 'agents_freeze':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::freezeAll((int)($_POST['hours'] ?? 24), (string)($_POST['reason'] ?? ''));
                    $flash = 'Все ИИ-агенты заморожены. Люди работают как обычно';
                    $section = 'agents';
                    break;
                case 'agents_unfreeze':
                    Security::requirePermission($actor, 'system.manage');
                    Tokens::unfreezeAll();
                    $flash = 'Агенты разморожены';
                    $section = 'agents';
                    break;
            }
        }
    }
} catch (ForbiddenException $e) {
    $error = $section === 'forgot' || ($_POST['action'] ?? '') === 'forgot' ? 'Слишком много запросов. Попробуйте через час.' : $e->getMessage();
    $section = ($_POST['action'] ?? '') === 'forgot' ? 'forgot' : $section;
} catch (AgeCMSException $e) {
    $error = $e->getMessage();
}
$user = Auth::user();
if ($user !== null && $section === 'system' && preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', (string)($_GET['updated'] ?? '')) === 1 && $flash === '' && $error === '') {
    $flash = 'Ядро обновлено до ' . $_GET['updated'] . ', файлов: ' . (int)($_GET['files'] ?? 0) . '. Копия базы и прежних файлов сохранена.';
}
if ($user !== null && in_array($section, ['forgot', 'reset'], true)) {
    $section = 'overview';
}
if ($adminModule !== null) {
    $section = 'module';
    if ($user === null) {
        // Not signed in: no page of any module is shown, a person is sent to the sign-in, anything else is refused.
        if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
            header('Location: /admin/');
        } else {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Sign in first\n";
        }
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'];
    // data-ag-poll / data-ag-step of admin.js: the answer is the bare HTML fragment of the module (or its JSON).
    $modulePoll = ($_SERVER['HTTP_X_AGECMS_POLL'] ?? '') === '1';
    // A body larger than post_max_size reaches PHP empty: say that, not "the session expired".
    $postLimit = \AgeCMS\ModuleUpload::iniBytes((string)ini_get('post_max_size'));
    $tooLarge = $method === 'POST' && $_POST === [] && $_FILES === [] && $postLimit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $postLimit;
    if (!AntiSpam::rateLimit('admmod:' . (int)$user['id'], 300, 60)) {
        $moduleReply = \AgeCMS\ModuleResponse::html('Слишком много запросов', '<div class="notice error">Подождите минуту и повторите.</div>', 429);
    } elseif ($tooLarge) {
        $moduleReply = \AgeCMS\ModuleResponse::html('Файл слишком большой', '<div class="notice error">Запрос больше, чем принимает сервер (post_max_size ' . ag_e((string)ini_get('post_max_size')) . ', upload_max_filesize ' . ag_e((string)ini_get('upload_max_filesize')) . '). Увеличьте эти значения в настройках PHP или передайте файл другим способом.</div>', 413);
    } elseif ($method === 'POST' && !Auth::checkCsrf($_POST['csrf'] ?? null)) {
        $moduleReply = \AgeCMS\ModuleResponse::html('Сессия устарела', '<div class="notice error">Сессия устарела, обновите страницу и повторите.</div>', 403);
    } else {
        $input = $_POST;
        unset($input['csrf']);
        $moduleReply = \AgeCMS\ModuleAdmin::run($adminModule, $method, (string)$adminModule['path'], $_GET, $input, Auth::actor(), $_FILES, $modulePoll);
    }
    if ($moduleReply->kind === 'redirect') {
        http_response_code($moduleReply->status);
        header('Location: ' . $moduleReply->body);
        exit;
    }
    if ($moduleReply->kind === 'json') {
        http_response_code($moduleReply->status);
        header('Content-Type: application/json; charset=utf-8');
        echo $moduleReply->body;
        exit;
    }
    if ($modulePoll) {
        // Only the body of the module page; admin.js puts it in place of the polled element. The header tells admin.js that
        // this is a fragment and not, say, the sign-in page after the session ended.
        http_response_code($moduleReply->status);
        header('Content-Type: text/html; charset=utf-8');
        header('X-AgeCMS-Fragment: 1');
        header('Vary: X-AgeCMS-Poll');
        echo $moduleReply->body;
        exit;
    }
    http_response_code($moduleReply->status);
}

/** @param mixed $v */
function h($v): string
{
    return ag_e($v);
}

/** @param array<string,mixed> $vars */
function admin_view(string $name, array $vars = []): void
{
    extract($vars, EXTR_SKIP);
    require __DIR__ . '/../core/views/admin/' . $name . '.php';
}

/** URL of an admin file with ?v=mtime: browsers keep it for weeks, a core update must still reach them. */
function admin_asset(string $file): string
{
    $path = AGECMS_ROOT . '/assets/admin/' . $file;
    return '/assets/admin/' . $file . '?v=' . (is_file($path) ? filemtime($path) : 1);
}

/** Inline SVG icon from the sprite. */
function icon(string $name): string
{
    static $sprite = null;
    $sprite ??= admin_asset('icons.svg');
    return '<svg class="i" aria-hidden="true"><use href="' . $sprite . '#' . $name . '"/></svg>';
}

/** Compact timestamp in the time zone of the site (config "timezone", Europe/Moscow by default): 2026-10-27 09:15. Stored values are UTC. */
function admin_date(?string $v): string
{
    if ($v === null) {
        return '';
    }
    $plain = str_replace('T', ' ', substr($v, 0, 16));
    try {
        $zone = new DateTimeZone((string)Config::get('timezone', 'Europe/Moscow'));
        return h((new DateTimeImmutable($plain, new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i'));
    } catch (Throwable) {
        return h($plain);
    }
}

/**
 * An image from a form field of the settings page, saved to the media library (WebP). Null when nothing was chosen.
 * @throws AgeCMSException when the upload failed
 */
function admin_uploaded(string $field): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new AgeCMSException('Картинка не загрузилась: файл больше, чем разрешает сервер, или передача прервалась');
    }
    return Media::saveUpload($file);
}

/** A field for a picture: the address, a preview and a file to upload instead. $input is the ready text input. */
function admin_media_field(string $label, string $input, string $fileField, string $value, string $hint = ''): string
{
    $preview = $value !== '' && preg_match('~^/(?!/)~', $value) === 1
        ? '<img class="media-prev" src="' . h($value) . '" alt="">'
        : '<span class="media-prev empty">' . icon('image') . '</span>';
    return '<div class="f"><span class="lbl">' . h($label) . '</span><div class="media-pick">' . $preview . '<div class="grow">' . $input
        . '<label class="media-file"><span>или загрузите картинку:</span> <input type="file" name="' . h($fileField) . '" accept="image/png,image/jpeg,image/webp,image/gif"></label></div></div>' . $hint . '</div>';
}

/** Hidden CSRF + action fields for a POST form. */
function admin_post_fields(string $csrf, string $action): string
{
    return '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

/** The message the owner pastes into the chat with an agent: address and a one-time code, no password. */
function agent_invite_text(string $code): string
{
    $url = Seo::siteUrl();
    return "Нужно поправить сайт {$url}. Инструкция для тебя: {$url}/AGENT.md\nКод подключения: {$code}\nОн одноразовый и действует сутки: обменяй его на свой токен, как написано в инструкции.";
}

/** The same for an agent that gets its own login and password instead of a code. */
function agent_user_text(string $login, string $password): string
{
    $url = Seo::siteUrl();
    return "Нужно поправить сайт {$url}. Инструкция для тебя: {$url}/AGENT.md\nЛогин: {$login}\nПароль: {$password}\nВыдай себе токен по инструкции и дальше работай только с ним.";
}

/**
 * Title of the browser tab: the open section first (a narrow tab keeps the beginning), then the name of the site, so that
 * the tabs of several sites and sections can be told apart. The sign-in screens end with the site name.
 *
 * @param array<string,mixed>|null $user
 * @param array<string,mixed>|null $module
 */
function admin_title(string $section, ?array $user, ?array $module, ?\AgeCMS\ModuleResponse $reply): string
{
    $label = match ($section) {
        'login' => 'Вход',
        'login2' => 'Код из приложения',
        'forgot' => 'Восстановление пароля',
        'reset' => 'Новый пароль',
        'pages' => 'Страницы',
        'edit' => admin_edited_page_title(),
        'media' => 'Медиа',
        'trash' => 'Корзина',
        'menus', 'settings' => 'Настройки',
        'history' => 'История',
        'leads' => 'Заявки',
        'users' => ($user['role'] ?? '') === 'admin' ? 'Пользователи' : 'Профиль',
        'agents' => 'ИИ-агенты',
        'system' => 'Система',
        'module_settings' => 'Настройки модуля',
        'module' => trim((string)($reply?->title ?? '')) ?: (string)($module['page']['title'] ?? 'Модуль'),
        default => 'Обзор',
    };
    $site = trim((string)(Seo::settings()['site_name'] ?? ''));
    $parts = [$label];
    if ($site !== '' && strcasecmp($site, 'AgeCMS') !== 0) {
        $parts[] = $site;
    }
    if ($user !== null || count($parts) === 1) {
        $parts[] = 'AgeCMS';
    }
    return implode(' - ', $parts);
}

/** The title of the page open in the block editor: several editor tabs differ by it. */
function admin_edited_page_title(): string
{
    $slug = (string)($_GET['slug'] ?? '');
    $doc = Pages::slugValid($slug) ? Pages::doc($slug) : null;
    return trim((string)($doc['title'] ?? '')) ?: 'Редактор страницы';
}

/** URL of an admin section. @param array<string,string> $params */
function admin_url(string $section, array $params = []): string
{
    return '/admin/?' . http_build_query(['s' => $section] + $params, '', '&', PHP_QUERY_RFC3986);
}

// Menus became a tab of the settings page; the old address still works.
if ($user !== null && $section === 'menus' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: ' . admin_url('settings', ['tab' => 'menu']));
    exit;
}

// The header goes out before the first byte of the page: without output buffering (php.ini default on many hosts) a later header() is too late.
if ($user === null && $section === 'reset') {
    header('Referrer-Policy: no-referrer'); // the link carries the secret
}

$view = $user !== null ? 'layout' : (in_array($section, ['forgot', 'reset'], true) ? $section : (Auth::pendingSecondFactor() !== null ? 'login2' : 'login'));
$title = admin_title($user !== null ? $section : $view, $user, $adminModule, $moduleReply);

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($title) ?></title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23cf4a17'/%3E%3Ctext x='16' y='22' text-anchor='middle' font-family='monospace' font-size='18' font-weight='700' fill='white'%3EA%3C/text%3E%3C/svg%3E">
    <link rel="stylesheet" href="<?= h(admin_asset('admin.css')) ?>">
    <script src="<?= h(admin_asset('theme.js')) ?>"></script>
</head>
<body>
<?php
if ($user === null) {
    admin_view($view, ['error' => $error, 'notice' => $notice, 'resetDone' => ($_GET['reset'] ?? '') === 'ok']);
} else {
    $csrf = Auth::csrf();
    $isAdmin = Security::can($user['role'], 'system.manage');
    $canWrite = Security::can($user['role'], 'content.write');
    admin_view('layout', compact('user', 'csrf', 'isAdmin', 'canWrite', 'section', 'flash', 'error', 'newToken', 'newPassword', 'newAgent', 'envResult', 'proxyCheck', 'recoveryCodes', 'adminModule', 'moduleReply'));
}
?>
<div class="toasts" id="toasts" role="status" aria-live="polite"></div>
<script src="<?= h(admin_asset('admin.js')) ?>" defer></script>
</body>
</html>
