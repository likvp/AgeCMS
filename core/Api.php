<?php
declare(strict_types=1);

namespace AgeCMS;

/**
 * One tool registry for both front doors: the REST endpoint used by the in-page editor (admin/api.php)
 * and the MCP endpoint used by agents (admin/mcp.php). Writes always go through the queue.
 */
final class Api
{
    /** Tool name => [permission, description, JSON schema of arguments]. */
    private static function definitions(): array
    {
        $slug = ['type' => 'string', 'description' => 'Page slug, "index" is the home page'];
        $obj = static fn(array $props, array $required): array => ['type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false];
        return [
            'get_site_structure' => ['content.read', 'Pages, settings, menus, theme block schemas, modules and the freeze state. Call this first.', $obj([], [])],
            'get_page' => ['content.read', 'Full document of one page: meta fields and blocks.', $obj(['slug' => $slug], ['slug'])],
            'search_pages' => ['search', 'Full-text search over published pages.', $obj(['q' => ['type' => 'string']], ['q'])],
            'update_block_field' => ['content.write', 'Set one text field of one block. field_path is dotted, e.g. "h1" or "items.2.title".', $obj(['slug' => $slug, 'block_id' => ['type' => 'string'], 'field_path' => ['type' => 'string'], 'value' => ['type' => 'string']], ['slug', 'block_id', 'field_path', 'value'])],
            'update_block_data' => ['content.write', 'Merge new values into a block (top-level fields of its data).', $obj(['slug' => $slug, 'block_id' => ['type' => 'string'], 'payload' => ['type' => 'object']], ['slug', 'block_id', 'payload'])],
            'add_block' => ['content.write', 'Add a block of a type from the theme (see block_types in get_site_structure). after: id of the block it follows, "" puts it first, omitted puts it last. Without data the block gets placeholder text in its required fields; a type with a required image needs data. Returns block_id.', $obj(['slug' => $slug, 'type' => ['type' => 'string'], 'after' => ['type' => 'string'], 'data' => ['type' => 'object']], ['slug', 'type'])],
            'move_block' => ['content.write', 'Move a block to stand right after another one (after: its id), or first (after: "").', $obj(['slug' => $slug, 'block_id' => ['type' => 'string'], 'after' => ['type' => 'string']], ['slug', 'block_id', 'after'])],
            'duplicate_block' => ['content.write', 'Copy a block right behind itself. Returns block_id of the copy.', $obj(['slug' => $slug, 'block_id' => ['type' => 'string']], ['slug', 'block_id'])],
            'delete_block' => ['content.write', 'Remove a block from a page. It stays in history and comes back with rollback_revision.', $obj(['slug' => $slug, 'block_id' => ['type' => 'string']], ['slug', 'block_id'])],
            'create_page' => ['content.write', 'Create a page. fields: title (required), meta_title, meta_description, parent_slug, schema_type, published_at (date of a post: YYYY-MM-DD or YYYY-MM-DDTHH:MM:SS), blocks.', $obj(['slug' => $slug, 'fields' => ['type' => 'object']], ['slug', 'fields'])],
            'batch_create_pages' => ['content.write', 'Create up to 100 pages in order. Each item is {slug, ...page fields}. Stops at the first failure.', $obj(['pages' => ['type' => 'array', 'items' => ['type' => 'object']]], ['pages'])],
            'update_page' => ['content.write', 'Change meta fields and/or replace the whole blocks list of a page.', $obj(['slug' => $slug, 'fields' => ['type' => 'object']], ['slug', 'fields'])],
            'rename_page' => ['content.write', 'Move a page to another address. The old address redirects (301) to the new one, child pages and menu entries follow. Not for the home page.', $obj(['slug' => $slug, 'new_slug' => ['type' => 'string', 'description' => 'New address, lowercase latin letters, digits, - and _, parts separated by /']], ['slug', 'new_slug'])],
            'delete_page' => ['content.write', 'Delete a page (not the home page, not a page with children). It stays in history and can be restored.', $obj(['slug' => $slug], ['slug'])],
            'restore_page' => ['content.write', 'Restore a deleted page to its last state.', $obj(['slug' => $slug], ['slug'])],
            'list_deleted_pages' => ['content.read', 'Deleted pages that can be restored.', $obj([], [])],
            'set_menu' => ['content.write', 'Replace a menu ("header" or "footer"). items: [{title, url}].', $obj(['name' => ['type' => 'string'], 'items' => ['type' => 'array', 'items' => ['type' => 'object']]], ['name', 'items'])],
            'add_redirects' => ['content.write', 'Permanent (301) redirects from addresses of the old site to pages of this one, up to ' . Redirects::MAX_BATCH . ' per call. items: [{from, to}]. from: a path with an optional query, "/old/post/?p=12" (a full address is cut to its path, the trailing slash and utm_ keys do not matter, Cyrillic is fine). to: the path of an existing page ("/blog/post") or a full https address of another site. A source may not be the address of an existing page or of the system; all or nothing: one bad item refuses the list. Returns added, updated, unchanged.', $obj(['items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']], 'required' => ['from', 'to']]]], ['items'])],
            'list_redirects' => ['content.read', 'Redirects of the site, newest first: imported ones (kind "import") and the ones moved pages left behind (kind "rename"). search filters by a part of the address.', $obj(['limit' => ['type' => 'integer'], 'offset' => ['type' => 'integer'], 'search' => ['type' => 'string']], [])],
            'remove_redirects' => ['content.write', 'Remove redirects by their source address (as given to add_redirects or shown by list_redirects). Returns removed and missing.', $obj(['from' => ['type' => 'array', 'items' => ['type' => 'string']]], ['from'])],
            'set_settings' => ['system.manage', 'Change settings of the site, values is {key: string}; empty string clears a setting. Keys: site_name (the title of every page); the organisation: org_logo (image path /assets/uploads/...), org_phone, org_phone2, org_email, org_inn (10 or 12 digits), org_legal_name, org_address (all go to the Organization JSON-LD, the theme shows them where it wants); site_description (default meta description), og_image (default picture for link previews, path /assets/uploads/... or https URL, used on pages without their own og_image), llms_text (free Markdown for language models, published in /llms.txt); the cookie notice: cookie_banner ("1" shown, the default, "0" hidden), cookie_text, cookie_policy_url; lead_consent ("1": a lead without the agreement of the visitor to the processing of personal data, the form field "consent", is refused; the time and address of the agreement are kept with every lead that has it); analytics: yandex_metrika_id (counter number, digits), yandex_metrika_options (comma list of webvisor, clickmap, trackLinks, accurateTrackBounce, trackHash), yandex_metrika_load ("now" starts the counter with the page; empty or "delay", the default, starts it a few seconds after the page is loaded), yandex_webmaster (verification code) and verification_tags (lines name=value, meta tags for Google, Bing and others; Yandex Direct needs no code, it uses the Metrika counter). Fields of the header and footer that the theme declares are theme.<section>.<field>, see theme_settings in get_site_structure; a bool takes true/false or "1"/"0". Administrators only.', $obj(['values' => ['type' => 'object']], ['values'])],
            'list_revisions' => ['content.read', 'Revision history of a page, newest first.', $obj(['slug' => $slug, 'limit' => ['type' => 'integer']], ['slug'])],
            'rollback_revision' => ['content.write', 'Restore a page to its state right after the given revision. Creates a new revision.', $obj(['slug' => $slug, 'revision_id' => ['type' => 'integer']], ['slug', 'revision_id'])],
            'import_image' => ['content.write', 'Download a public image by http(s) URL, convert it to WebP and return its site path for use in og_image, url fields or <img src> of richtext. The same picture imported again returns the path stored the first time.', $obj(['url' => ['type' => 'string']], ['url'])],
            'clear_cache' => ['cache.clear', 'Drop all cached pages. They are rebuilt on the next visit.', $obj([], [])],
            'check_core_update' => ['system.manage', 'Ask the update source now: installed core version, the newest one, its notes, whether update_core can install it here (blockers says why not), auto-update state and the last install attempt. Administrators only.', $obj([], [])],
            'update_core' => ['system.manage', 'Install the newer core found by check_core_update: signed package only, database and old files are backed up first, a failed write puts the old files back. Pages, uploads, settings, modules and own themes are not touched. Tell the owner before you call it. Administrators only.', $obj([], [])],
            'rollback_core' => ['system.manage', 'Put back the core files saved before the last update_core (the database stays as it is). Administrators only.', $obj([], [])],
            'set_core_updates' => ['system.manage', 'Change where updates are checked (url: https address of release.json, empty switches checks off) and/or auto (true installs new signed versions by itself within a day). Administrators only.', $obj(['url' => ['type' => 'string'], 'auto' => ['type' => 'boolean']], [])],
            'list_modules' => ['system.manage', 'Installed modules: status (ok, disabled, blocked), signed (site, publisher:<key>, or null for a user module without a signature), reason when blocked. Administrators only.', $obj([], [])],
            'install_module' => ['system.manage', 'Install a module from files: {"manifest.json": "...", "Module.php": "...", "skills/x.json": "..."} as text, or zip_base64. manifest.json needs name, class, entry (see docs/MODULES.md in the core). Without manifest.json.sig the module runs at once as a user module and the owner sees it in red. replace: true overwrites a module with the same name (the old one is kept in data/module-backups). The code runs on the server with the site rights: tell the owner what it does before you install it. Administrators only.', $obj(['files' => ['type' => 'object'], 'zip_base64' => ['type' => 'string'], 'replace' => ['type' => 'boolean']], [])],
            'enable_module' => ['system.manage', 'Switch a module back on. Administrators only.', $obj(['name' => ['type' => 'string']], ['name'])],
            'disable_module' => ['system.manage', 'Switch a module off without deleting it. Administrators only.', $obj(['name' => ['type' => 'string']], ['name'])],
            'delete_module' => ['system.manage', 'Remove a module: its folder moves to data/module-backups, its tables mod_<name>_* stay. Administrators only.', $obj(['name' => ['type' => 'string']], ['name'])],
        ];
    }

    /**
     * Tool descriptors the caller is allowed to use, in MCP format.
     *
     * @return list<array{name:string,description:string,inputSchema:array<string,mixed>}>
     */
    public static function tools(Actor $actor): array
    {
        $tools = [];
        foreach (self::definitions() as $name => [$permission, $description, $schema]) {
            if ($actor->can($permission)) {
                $tools[] = ['name' => $name, 'description' => $description, 'inputSchema' => $schema];
            }
        }
        foreach (SkillRegistry::skills() as $skill) {
            if ($actor->can($skill['permission'])) {
                $tools[] = ['name' => $skill['module'] . '__' . $skill['name'], 'description' => '[module ' . $skill['module'] . '] ' . $skill['description'], 'inputSchema' => $skill['inputSchema']];
            }
        }
        return $tools;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function call(Actor $actor, string $tool, array $args): array
    {
        if (str_contains($tool, '__')) {
            [$module, $skill] = explode('__', $tool, 2);
            return SkillRegistry::call($module, $skill, $args, $actor);
        }
        $definitions = self::definitions();
        if (!isset($definitions[$tool])) {
            throw new NotFoundException("Unknown tool '{$tool}'");
        }
        Security::requirePermission($actor, $definitions[$tool][0]);
        Audit::as($actor);

        return match ($tool) {
            'get_site_structure' => self::structure(),
            'get_page' => self::page(self::string($args, 'slug')),
            'search_pages' => ['results' => Search::query(self::string($args, 'q'))],
            'update_block_field' => Queue::submit($actor, 'update_block_field', [
                'slug' => self::string($args, 'slug'), 'block_id' => self::string($args, 'block_id'),
                'field_path' => self::string($args, 'field_path'), 'value' => $args['value'] ?? '',
            ]),
            'update_block_data' => Queue::submit($actor, 'update_block_data', [
                'slug' => self::string($args, 'slug'), 'block_id' => self::string($args, 'block_id'), 'payload' => self::object($args, 'payload'),
            ]),
            'add_block' => Queue::submit($actor, 'add_block', array_filter([
                'slug' => self::string($args, 'slug'), 'type' => self::string($args, 'type'),
                'after' => array_key_exists('after', $args) ? (string)$args['after'] : null,
                'data' => isset($args['data']) ? self::object($args, 'data') : null,
            ], static fn($v): bool => $v !== null)),
            'move_block' => Queue::submit($actor, 'move_block', ['slug' => self::string($args, 'slug'), 'block_id' => self::string($args, 'block_id'), 'after' => (string)($args['after'] ?? '')]),
            'duplicate_block' => Queue::submit($actor, 'duplicate_block', ['slug' => self::string($args, 'slug'), 'block_id' => self::string($args, 'block_id')]),
            'delete_block' => Queue::submit($actor, 'delete_block', ['slug' => self::string($args, 'slug'), 'block_id' => self::string($args, 'block_id')]),
            'create_page' => Queue::submit($actor, 'create_page', self::pageArgs($args)),
            'batch_create_pages' => self::batchCreate($actor, $args),
            'update_page' => Queue::submit($actor, 'update_page', self::pageArgs($args)),
            'rename_page' => Queue::submit($actor, 'rename_page', ['slug' => self::string($args, 'slug'), 'new_slug' => self::string($args, 'new_slug')]),
            'delete_page' => Queue::submit($actor, 'delete_page', ['slug' => self::string($args, 'slug')]),
            'restore_page' => Queue::submit($actor, 'restore_page', ['slug' => self::string($args, 'slug')]),
            'list_deleted_pages' => ['pages' => Pages::deleted()],
            'set_menu' => Queue::submit($actor, 'set_menu', ['name' => self::string($args, 'name'), 'items' => self::object($args, 'items')]),
            'add_redirects' => Queue::submit($actor, 'add_redirects', ['items' => self::object($args, 'items')], 30000),
            'list_redirects' => ['total' => Redirects::count(), 'redirects' => Redirects::listing((int)($args['limit'] ?? 1000), (int)($args['offset'] ?? 0), is_string($args['search'] ?? null) ? $args['search'] : '')],
            'remove_redirects' => Queue::submit($actor, 'remove_redirects', ['from' => self::object($args, 'from')], 30000),
            'set_settings' => Queue::submit($actor, 'set_settings', ['values' => self::object($args, 'values')]),
            'list_revisions' => ['revisions' => Revisions::history(self::string($args, 'slug'), (int)($args['limit'] ?? 50))],
            'rollback_revision' => Queue::submit($actor, 'rollback', ['slug' => self::string($args, 'slug'), 'revision_id' => (int)($args['revision_id'] ?? 0)]),
            'import_image' => ['path' => Media::importUrl(self::string($args, 'url'))],
            'clear_cache' => self::clearCache(),
            'check_core_update' => self::coreUpdate(true),
            'update_core' => self::updateCore($actor),
            'rollback_core' => Updater::rollback() + ['note' => 'Files are back. The database was not rolled back.'],
            'set_core_updates' => self::setCoreUpdates($args),
            'list_modules' => ['modules' => self::moduleList()],
            'install_module' => self::installModule($actor, $args),
            'enable_module', 'disable_module' => self::toggleModule($actor, $tool === 'enable_module', self::string($args, 'name')),
            'delete_module' => ['kept_in' => 'data/module-backups/' . basename(ModuleInstaller::delete(self::string($args, 'name'), $actor->type . ':' . $actor->name)), 'modules' => self::moduleList()],
        };
    }

    /** @return array<string,mixed> */
    private static function structure(): array
    {
        $menus = [];
        foreach (Database::rows('SELECT name, items_json FROM menus ORDER BY name') as $row) {
            $menus[$row['name']] = json_decode((string)$row['items_json'], true);
        }
        $theme = Theme::active();
        return [
            'site_url' => Seo::siteUrl(),
            'core' => ['version' => Updates::version(), 'newer' => Updates::available()['version'] ?? null],
            // What the web server's PHP lacks (the command-line PHP can differ): an agent that installed the site fixes this list.
            'environment' => ['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'missing_required' => array_column(array_filter(Installer::checks(), static fn(array $c): bool => !$c['ok'] && $c['level'] === 'required'), 'label'), 'missing_recommended' => array_column(array_filter(Installer::checks(), static fn(array $c): bool => !$c['ok'] && $c['level'] === 'recommended'), 'label')],
            'scheduler' => ['cron' => ['ok' => 'ok', 'warn' => 'silent', 'none' => 'never'][Cron::status()['level']], 'last_run' => Cron::status()['last'], 'tasks' => Scheduler::counts()],
            // Search engines are told about every saved page by itself: nothing to call. "failing" is for the owner.
            'indexnow' => ['enabled' => IndexNow::enabled(), 'waiting' => IndexNow::waiting(), 'failing' => IndexNow::state()['fails'] > 0, 'last_ok' => IndexNow::state()['ok_at'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', IndexNow::state()['ok_at']) : null],
            'active_theme' => $theme,
            'pages' => Pages::listing(),
            'settings' => Seo::settings(),
            'menus' => $menus,
            'block_types' => Theme::blocks($theme),
            // Header and footer fields of the theme, changed with set_settings under theme.<section>.<field>.
            'theme_settings' => Theme::settings($theme),
            'modules' => self::moduleList(),
            'frozen' => CircuitBreaker::frozenInfo(),
            'token' => Auth::currentToken(),
        ];
    }

    /** @return array<string,array{status:string,signed:?string,reason:?string}> */
    private static function moduleList(): array
    {
        return array_map(static fn(array $m): array => ['status' => $m['status'], 'signed' => $m['signed'], 'reason' => $m['reason']], SkillRegistry::modules());
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function installModule(Actor $actor, array $args): array
    {
        if (is_string($args['zip_base64'] ?? null) && $args['zip_base64'] !== '') {
            $bytes = base64_decode($args['zip_base64'], true);
            if ($bytes === false) {
                throw new AgeCMSException('zip_base64 is not base64');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'agecms-module');
            file_put_contents($tmp, $bytes);
            try {
                $files = ModuleInstaller::filesFromZip($tmp);
            } finally {
                @unlink($tmp);
            }
        } elseif (is_array($args['files'] ?? null) && $args['files'] !== []) {
            $files = [];
            foreach ($args['files'] as $path => $text) {
                if (!is_string($text)) {
                    throw new AgeCMSException("files.{$path} must be the file text");
                }
                $files[(string)$path] = $text;
            }
        } else {
            throw new AgeCMSException('Pass files (path => text) or zip_base64');
        }
        $done = ModuleInstaller::install($files, ($args['replace'] ?? false) === true, $actor->type . ':' . $actor->name);
        return $done + ['note' => $done['signed'] === null && $done['status'] === 'ok' ? 'Runs without a signature: the owner sees it in red and can sign it in «Система» after checking the code.' : ''];
    }

    /** @return array<string,mixed> */
    private static function toggleModule(Actor $actor, bool $on, string $name): array
    {
        ModuleInstaller::setEnabled($name, $on, $actor->type . ':' . $actor->name);
        return ['name' => $name, 'modules' => self::moduleList()];
    }

    /** @return array<string,mixed> */
    private static function coreUpdate(bool $checkNow): array
    {
        $state = $checkNow && Updates::sourceUrl() !== '' ? Updates::check() : Updates::state();
        $newer = Updates::available();
        $blockers = $newer === null ? [] : array_values(array_filter(array_merge([Updater::verifyRelease($newer)], Updater::preflight())));
        return [
            'version' => Updates::version(),
            'source' => Updates::sourceUrl(),
            'checked_at' => $state['checked_at'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $state['checked_at']) : null,
            'check_error' => $state['error'] !== '' ? $state['error'] : null,
            'latest' => $state['latest']['version'] ?? null,
            'newer' => $newer === null ? null : ['version' => $newer['version'], 'date' => $newer['date'], 'notes' => $newer['notes'], 'url' => $newer['url']],
            'can_install' => $newer !== null && $blockers === [],
            'blockers' => $blockers,
            'auto' => Updater::autoEnabled(),
            'last_attempt' => Updater::last(),
        ];
    }

    /** @return array<string,mixed> */
    private static function updateCore(Actor $actor): array
    {
        $state = Updates::check();
        if ($state['error'] !== '') {
            throw new AgeCMSException('Update check failed: ' . $state['error']);
        }
        return Updater::install(null, $actor->type . ':' . $actor->name) + ['note' => 'Installed. The next request runs the new core; call get_site_structure to see core.version.'];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function setCoreUpdates(array $args): array
    {
        if (array_key_exists('url', $args)) {
            $url = trim((string)$args['url']);
            if ($url !== '' && (strlen($url) > 500 || preg_match('~^https://[^\s"<>]+$~', $url) !== 1)) {
                throw new AgeCMSException('url must be an https address or empty');
            }
            Config::set('updates.url', $url);
        }
        if (array_key_exists('auto', $args)) {
            Config::set('updates.auto', $args['auto'] === true);
        }
        if (Updates::sourceUrl() === '') {
            Config::set('updates.auto', false);
        }
        Audit::record(Audit::CORE, 'Обновления ядра: адрес ' . (Updates::sourceUrl() ?: 'не задан') . ', автоустановка ' . (Updater::autoEnabled() ? 'включена' : 'выключена'));
        return self::coreUpdate(array_key_exists('url', $args));
    }

    /** @return array<string,mixed> */
    private static function clearCache(): array
    {
        $cleared = Cache::clearAll();
        Audit::record(Audit::SYSTEM, "Очищен кэш страниц (файлов: {$cleared})");
        return ['cleared' => $cleared];
    }

    /** @return array<string,mixed> */
    private static function page(string $slug): array
    {
        $doc = Pages::doc($slug);
        if ($doc === null) {
            throw new NotFoundException("Page '{$slug}' not found");
        }
        return ['slug' => $slug, 'page' => $doc];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function batchCreate(Actor $actor, array $args): array
    {
        $pages = $args['pages'] ?? null;
        if (!is_array($pages) || !array_is_list($pages) || $pages === [] || count($pages) > 100) {
            throw new ValidationException(['pages must be a list of 1-100 items']);
        }
        $created = [];
        foreach ($pages as $i => $item) {
            if (!is_array($item) || !isset($item['slug']) || !is_string($item['slug'])) {
                throw new ValidationException(["pages[{$i}] needs a string slug"]);
            }
            $slug = $item['slug'];
            unset($item['slug']);
            try {
                Queue::submit($actor, 'create_page', ['slug' => $slug, 'fields' => $item]);
                $created[] = $slug;
            } catch (AgeCMSException $e) {
                // Report what was done so the agent can continue from here instead of starting over.
                throw new AgeCMSException("pages[{$i}] ('{$slug}') failed after " . count($created) . ' created: ' . $e->getMessage());
            }
        }
        return ['created' => $created, 'count' => count($created)];
    }

    /** @param array<string,mixed> $args */
    /**
     * slug plus fields for create_page and update_page. A page field given next to the slug instead of inside
     * `fields` (is_published, title, blocks...) is refused: silently dropping it once published a page meant to stay hidden.
     *
     * @return array{slug:string,fields:array<string,mixed>}
     */
    private static function pageArgs(array $args): array
    {
        $misplaced = array_values(array_intersect(array_keys($args), SchemaValidator::PAGE_FIELDS));
        if ($misplaced !== []) {
            throw new ValidationException(["Put " . implode(', ', $misplaced) . " inside 'fields', next to the slug is not read: {\"slug\": \"...\", \"fields\": {\"" . $misplaced[0] . "\": ...}}"]);
        }
        return ['slug' => self::string($args, 'slug'), 'fields' => self::object($args, 'fields')];
    }

    private static function string(array $args, string $key): string
    {
        $value = $args[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new ValidationException(["'{$key}' is required and must be a non-empty string"]);
        }
        return $value;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<int|string,mixed>
     */
    private static function object(array $args, string $key): array
    {
        $value = $args[$key] ?? null;
        if (!is_array($value)) {
            throw new ValidationException(["'{$key}' is required and must be an object or list"]);
        }
        return $value;
    }

    /** HTTP status for an exception raised by a tool. */
    public static function statusFor(\Throwable $e): int
    {
        return match (true) {
            $e instanceof ValidationException => 422,
            $e instanceof NotFoundException => 404,
            $e instanceof ForbiddenException => 403,
            $e instanceof FrozenException => 423,
            $e instanceof CircuitBreakerException => 409,
            $e instanceof AgeCMSException => 400,
            default => 500,
        };
    }
}
