<?php
declare(strict_types=1);

namespace AgeCMS;

use Throwable;

/**
 * Module-as-a-Skill loader. A module is a folder in modules/ with a manifest.json and usually manifest.json.sig.
 * A signed module (the manifest lists every file with its sha256) is refused when the signature is wrong, when a
 * listed file changed, or when an executable file exists that the manifest does not list: that is what a planted
 * or altered file looks like. Signatures: hmac-sha256 with the site's own key (modules signed on this server by
 * bin/sign-module.php or the «Подписать» button), or ed25519 with a publisher key listed in config trusted_publishers.
 * A module without manifest.json.sig is a user module: it runs as it is ("signed" => null), the admin shows it
 * in red on every page, and config modules.allow_unsigned = false refuses such modules on a site that wants
 * only signed code. Config modules.disabled lists modules switched off in the admin.
 * Modules of OPTIONAL come with the core but are off until the owner switches them on (config modules.enabled).
 * A verified module may also declare "routes" (ModuleRoutes), "admin" pages (ModuleAdmin) and "migrations" (ModuleMigrator) in its manifest.
 */
final class SkillRegistry
{
    private const EXECUTABLE = ['php', 'phtml', 'phar', 'inc', 'php5', 'php7', 'php8', 'pht', 'htaccess'];

    /** Shipped modules that are needed rarely: off until they are named in config modules.enabled. Module => what the settings page says. */
    public const OPTIONAL = [
        'importer' => [
            'title' => 'Импорт сайта с другой CMS',
            'about' => 'Переносит страницы, картинки, меню и адреса со старого сайта: WordPress, Tilda, 1С-Битрикс и других. Нужен один раз, при переезде, поэтому по умолчанию выключен. После включения в меню слева появится «Импорт сайта». Перенесённые страницы остаются на сайте и после выключения.',
        ],
        'shop_b2b' => [
            'title' => 'Магазин, кабинет клиента и B2B',
            'about' => 'Каталог, корзина, заказы, личный кабинет, оптовые цены по группам, оплата через ЮKassa, доставка СДЭК, Почтой России и другими, обмен с 1С и МойСклад, бонусы. После включения в меню слева появятся «Заказы», «Клиенты», «Товары» и «Обмен», а на сайте страницы /katalog и /kabinet. Оплату, доставку и обмен настраивают в «Системе», «Настройки» у модуля.',
        ],
    ];

    /** @var array<string,array{status:string,reason:?string,manifest:?array<string,mixed>,signed:?string}>|null */
    private static ?array $modules = null;
    /** @var array<string,ModuleInterface> */
    private static array $instances = [];
    private static bool $booted = false;

    public static function modulesDir(): string
    {
        return defined('AGECMS_MODULES') ? AGECMS_MODULES : AGECMS_ROOT . '/modules';
    }

    public static function reset(): void
    {
        self::$modules = null;
        self::$instances = [];
        self::$booted = false;
    }

    /** @return array<string,array{status:string,reason:?string,manifest:?array<string,mixed>,signed:?string}> */
    public static function modules(): array
    {
        if (self::$modules !== null) {
            return self::$modules;
        }
        self::$modules = [];
        foreach (glob(self::modulesDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $signedFile = is_file($dir . '/manifest.json.sig');
            if (!self::enabled($name)) {
                self::$modules[$name] = ['status' => 'disabled', 'reason' => null, 'manifest' => null, 'signed' => null];
                continue;
            }
            try {
                if ($signedFile) {
                    self::$modules[$name] = ['status' => 'ok', 'reason' => null, 'manifest' => self::verify($dir, $name), 'signed' => self::signer($dir)];
                } elseif (Config::get('modules.allow_unsigned', true) !== true) {
                    throw new AgeCMSException('Not signed, and this site runs only signed modules (modules.allow_unsigned)');
                } else {
                    self::$modules[$name] = ['status' => 'ok', 'reason' => null, 'manifest' => self::unsignedManifest($dir, $name), 'signed' => null];
                }
            } catch (AgeCMSException $e) {
                self::$modules[$name] = ['status' => 'blocked', 'reason' => $e->getMessage(), 'manifest' => null, 'signed' => null];
                Logger::moduleBlocked($name, $e->getMessage());
            }
        }
        ModuleRoutes::validateAll(self::$modules);
        ModuleAdmin::validateAll(self::$modules);
        ModuleSettings::validateAll(self::$modules);
        return self::$modules;
    }

    /** Is the module switched on: an optional one only when the owner asked for it, any other unless it was switched off. */
    public static function enabled(string $name): bool
    {
        if (in_array($name, (array)Config::get('modules.disabled', []), true)) {
            return false;
        }
        return !isset(self::OPTIONAL[$name]) || in_array($name, (array)Config::get('modules.enabled', []), true);
    }

    /** Loads every verified module and lets it subscribe to events. Safe to call repeatedly. */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        foreach (self::modules() as $name => $info) {
            if ($info['status'] !== 'ok') {
                continue;
            }
            try {
                ModuleMigrator::run($name, $info['manifest'], self::modulesDir() . '/' . $name);
                $instance = self::instance($name);
                if (($info['manifest']['routes'] ?? []) !== [] && !$instance instanceof RoutedModuleInterface) {
                    throw new AgeCMSException("Module {$name} declares routes but does not implement RoutedModuleInterface");
                }
                if (($info['manifest']['admin'] ?? []) !== [] && !$instance instanceof AdminModuleInterface) {
                    throw new AgeCMSException("Module {$name} declares admin pages but does not implement AdminModuleInterface");
                }
                $instance->register();
            } catch (Throwable $e) {
                self::$modules[$name] = ['status' => 'blocked', 'reason' => 'load failed: ' . $e->getMessage(), 'manifest' => null, 'signed' => null];
                Logger::log('error', 'module.load_failed', ['module' => $name, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Skill descriptors of all verified modules.
     *
     * @return list<array{module:string,name:string,description:string,permission:string,inputSchema:array<string,mixed>}>
     */
    public static function skills(): array
    {
        $out = [];
        foreach (self::modules() as $module => $info) {
            if ($info['status'] !== 'ok') {
                continue;
            }
            foreach ($info['manifest']['skills'] ?? [] as $file) {
                $skill = json_decode((string)file_get_contents(self::modulesDir() . "/{$module}/{$file}"), true);
                if (!is_array($skill) || !isset($skill['name'], $skill['description'])) {
                    continue;
                }
                $out[] = [
                    'module' => $module,
                    'name' => (string)$skill['name'],
                    'description' => (string)$skill['description'],
                    'permission' => (string)($skill['permission'] ?? 'skills.run'),
                    'inputSchema' => (array)($skill['inputSchema'] ?? ['type' => 'object', 'properties' => new \stdClass()]),
                ];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public static function call(string $module, string $skill, array $args, Actor $actor): array
    {
        foreach (self::skills() as $descriptor) {
            if ($descriptor['module'] === $module && $descriptor['name'] === $skill) {
                Security::requirePermission($actor, $descriptor['permission']);
                self::boot();
                return self::instance($module)->callSkill($skill, $args, $actor);
            }
        }
        throw new NotFoundException("Skill {$module}/{$skill} not found or its module is blocked");
    }

    /** The module that answers its routes. Only a verified, migrated module is returned. */
    public static function routed(string $name): RoutedModuleInterface
    {
        self::boot();
        if ((self::modules()[$name]['status'] ?? '') !== 'ok') {
            throw new NotFoundException("Module {$name} is not available");
        }
        $instance = self::instance($name);
        if (!$instance instanceof RoutedModuleInterface) {
            throw new AgeCMSException("Module {$name} does not implement RoutedModuleInterface");
        }
        return $instance;
    }

    /** The module that answers its admin pages. Only a verified, migrated module is returned. */
    public static function admin(string $name): AdminModuleInterface
    {
        self::boot();
        if ((self::modules()[$name]['status'] ?? '') !== 'ok') {
            throw new NotFoundException("Module {$name} is not available");
        }
        $instance = self::instance($name);
        if (!$instance instanceof AdminModuleInterface) {
            throw new AgeCMSException("Module {$name} does not implement AdminModuleInterface");
        }
        return $instance;
    }

    private static function instance(string $name): ModuleInterface
    {
        if (isset(self::$instances[$name])) {
            return self::$instances[$name];
        }
        $manifest = self::$modules[$name]['manifest'] ?? null;
        if ($manifest === null) {
            throw new NotFoundException("Module {$name} is not available");
        }
        require_once self::modulesDir() . "/{$name}/" . ($manifest['entry'] ?? 'Module.php');
        $class = (string)($manifest['class'] ?? '');
        if (!class_exists($class) || !is_subclass_of($class, ModuleInterface::class)) {
            throw new AgeCMSException("Module {$name}: class {$class} does not implement ModuleInterface");
        }
        return self::$instances[$name] = new $class();
    }

    /** @return array<string,mixed> the verified manifest */
    public static function verify(string $dir, string $name): array
    {
        $manifestFile = $dir . '/manifest.json';
        $sigFile = $dir . '/manifest.json.sig';
        if (!is_file($manifestFile) || !is_file($sigFile)) {
            throw new AgeCMSException('manifest.json or manifest.json.sig is missing');
        }
        $bytes = (string)file_get_contents($manifestFile);
        $sig = json_decode((string)file_get_contents($sigFile), true);
        if (!is_array($sig) || !isset($sig['alg'], $sig['sig'])) {
            throw new AgeCMSException('Signature file is malformed');
        }
        if (!self::signatureValid($bytes, $sig)) {
            throw new AgeCMSException('Signature does not match the manifest');
        }

        $manifest = json_decode($bytes, true);
        if (!is_array($manifest) || ($manifest['name'] ?? null) !== $name || preg_match('/^[a-z0-9_]{1,40}$/', $name) !== 1) {
            throw new AgeCMSException('Manifest name does not match the folder name');
        }
        $files = (array)($manifest['files'] ?? []);
        foreach ($files as $path => $hash) {
            if (!is_string($path) || preg_match('~^[A-Za-z0-9_./-]+$~', $path) !== 1 || str_contains($path, '..') || $path[0] === '/') {
                throw new AgeCMSException("Unsafe file path in manifest: {$path}");
            }
            $full = $dir . '/' . $path;
            if (!is_file($full)) {
                throw new AgeCMSException("Listed file is missing: {$path}");
            }
            if (!hash_equals((string)$hash, hash_file('sha256', $full))) {
                throw new AgeCMSException("File changed after signing: {$path}");
            }
        }
        foreach ((array)($manifest['skills'] ?? []) as $skillFile) {
            if (!isset($files[$skillFile])) {
                throw new AgeCMSException("Skill file is not covered by the manifest: {$skillFile}");
            }
        }
        $migrations = $manifest['migrations'] ?? [];
        if (!is_array($migrations) || !array_is_list($migrations)) {
            throw new AgeCMSException('migrations must be a list of files');
        }
        foreach ($migrations as $migration) {
            if (!is_string($migration) || preg_match('~^migrations/[A-Za-z0-9_.-]+\.sql$~', $migration) !== 1 || !isset($files[$migration])) {
                throw new AgeCMSException('Migration file is not covered by the manifest: ' . (is_string($migration) ? $migration : 'invalid entry'));
            }
        }

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = ltrim(substr($file->getPathname(), strlen($dir)), '/');
            $ext = strtolower($file->getExtension());
            if ($relative !== 'manifest.json' && $relative !== 'manifest.json.sig' && !isset($files[$relative])
                && (in_array($ext, self::EXECUTABLE, true) || $file->getFilename() === '.htaccess')) {
                throw new AgeCMSException("Unlisted executable file: {$relative}");
            }
        }
        return $manifest;
    }

    /** @return list<string> names of user modules that run without a signature */
    public static function unsigned(): array
    {
        return array_keys(array_filter(self::modules(), static fn(array $m): bool => $m['status'] === 'ok' && $m['signed'] === null));
    }

    /**
     * The manifest of a module without a signature, filled the way bin/sign-module.php would fill it:
     * every file with its hash, skills/*.json, migrations/*.sql in name order.
     *
     * @return array<string,mixed>
     */
    public static function unsignedManifest(string $dir, string $name): array
    {
        $manifest = json_decode((string)@file_get_contents($dir . '/manifest.json'), true);
        if (!is_array($manifest)) {
            throw new AgeCMSException('manifest.json is missing or is not JSON');
        }
        if (($manifest['name'] ?? null) !== $name || preg_match('/^[a-z0-9_]{1,40}$/', $name) !== 1) {
            throw new AgeCMSException('Manifest name does not match the folder name');
        }
        $entry = (string)($manifest['entry'] ?? 'Module.php');
        if (preg_match('~^[A-Za-z0-9_./-]+\.php$~', $entry) !== 1 || str_contains($entry, '..') || !is_file($dir . '/' . $entry)) {
            throw new AgeCMSException("Entry file is missing: {$entry}");
        }
        ['files' => $files, 'skills' => $skills, 'migrations' => $migrations] = ModuleSigner::scan($dir);
        return ['files' => $files, 'skills' => $skills, 'migrations' => $migrations] + $manifest;
    }

    /** 'site' for the site's own key, 'publisher:<key id>' for a trusted publisher. Called after verify(). */
    private static function signer(string $dir): string
    {
        $sig = json_decode((string)file_get_contents($dir . '/manifest.json.sig'), true);
        return ($sig['alg'] ?? '') === 'ed25519' ? 'publisher:' . (string)($sig['key_id'] ?? '') : 'site';
    }

    /** @param array<string,mixed> $sig */
    private static function signatureValid(string $bytes, array $sig): bool
    {
        if ($sig['alg'] === 'hmac-sha256') {
            return Security::verify('module', $bytes, (string)$sig['sig']);
        }
        if ($sig['alg'] === 'ed25519' && function_exists('sodium_crypto_sign_verify_detached')) {
            $publishers = (array)Config::get('trusted_publishers', []);
            $public = base64_decode((string)($publishers[(string)($sig['key_id'] ?? '')] ?? ''), true);
            $signature = base64_decode((string)$sig['sig'], true);
            return $public !== false && $signature !== false
                && strlen($public) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($signature, $bytes, $public);
        }
        return false;
    }
}
