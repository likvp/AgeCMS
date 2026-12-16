<?php
declare(strict_types=1);

use AgeCMS\{Actor, Api, Config, CopyPage, ModuleInstaller, SkillRegistry, Theme};

/** Modules that come with the core but are off until the owner switches them on (SkillRegistry::OPTIONAL): the importer. */
final class OptionalModulesTest extends HttpCase
{
    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    private function status(): string
    {
        return SkillRegistry::modules()['importer']['status'];
    }

    private function login(): string
    {
        $this->http('POST', '/admin/index.php', http_build_query(['action' => 'login', 'username' => 'admin', 'password' => 'Passw0rd-test-1']), self::FORM, true);
        preg_match('/name="csrf" value="([^"]+)"/', $this->http('GET', '/admin/', null, [], true)['body'], $m);
        return $m[1] ?? '';
    }

    public function testTheImporterIsOffUntilSwitchedOnAndOtherModulesAreOn(): void
    {
        $this->freshSite();
        $this->assertSame('disabled', $this->status());
        $this->assertSame('disabled', SkillRegistry::modules()['shop_b2b']['status'], 'the shop waits for the owner too');
        $this->assertSame('ok', SkillRegistry::modules()['telegram_leads']['status'], 'other modules work at once');
        $this->assertSame([], array_filter(SkillRegistry::skills(), static fn(array $s): bool => $s['module'] === 'importer'));

        ModuleInstaller::setEnabled('importer', true, 'test');
        $this->assertSame('ok', $this->status());
        $this->assertSame(['importer'], Config::get('modules.enabled'));
        ModuleInstaller::setEnabled('importer', true, 'test');
        $this->assertSame(['importer'], Config::get('modules.enabled'), 'no duplicates');

        ModuleInstaller::setEnabled('importer', false, 'test');
        $this->assertSame('disabled', $this->status());
        $this->assertSame([], Config::get('modules.enabled'));
        $agent = Actor::agent('root', 'admin');
        $this->assertSame('ok', Api::call($agent, 'enable_module', ['name' => 'importer'])['modules']['importer']['status'], 'an agent switches it on with the same tool');

        ModuleInstaller::setEnabled('telegram_leads', false, 'test');
        ModuleInstaller::setEnabled('telegram_leads', true, 'test');
        $this->assertSame(['importer'], Config::get('modules.enabled'), 'only optional modules are listed');
        $this->assertSame([], Config::get('modules.disabled'));
    }

    public function testAnUploadedImporterWorksAtOnceAndAReplacedOneKeepsItsState(): void
    {
        $this->freshSite();
        $files = [];
        $dir = AGECMS_MODULES . '/importer';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            $relative = substr($f->getPathname(), strlen($dir) + 1);
            if (!str_starts_with($relative, 'tests/') && $relative !== 'manifest.json.sig') {
                $files[$relative] = (string)file_get_contents($f->getPathname());
            }
        }
        $this->assertSame('disabled', ModuleInstaller::install($files, true, 'test')['status'], 'a new version does not switch it on');
        ModuleInstaller::delete('importer', 'test');
        $this->assertSame('ok', ModuleInstaller::install($files, false, 'test')['status'], 'the owner has just brought it');
    }

    public function testTheSwitchInTheSettings(): void
    {
        $this->boot();
        $csrf = $this->login();
        $tab = '/admin/?s=settings&tab=extra';
        $off = $this->http('GET', $tab, null, [], true)['body'];
        $this->assertContains('Импорт сайта с другой CMS', $off);
        $this->assertNotContains('href="/admin/m/importer/"', $off, 'not in the menu');
        $this->assertSame(404, $this->http('GET', '/admin/m/importer/', null, [], true)['status']);

        $save = fn(array $d): string => $this->http('POST', $tab, http_build_query($d + ['action' => 'optional_modules_save', 'module' => 'importer', 'tab' => 'extra', 'csrf' => $csrf]), self::FORM, true)['body'];
        $on = $save(['enabled' => '1']);
        $this->assertContains('раздел появился в меню', $on);
        $this->assertContains('href="/admin/m/importer/"', $on);
        $this->assertContains('name="enabled" value="1" checked', $on);
        $this->assertSame(200, $this->http('GET', '/admin/m/importer/', null, [], true)['status']);
        $this->assertContains('Без изменений', $save(['enabled' => '1']));
        $this->assertContains('Такой возможности нет', $save(['module' => 'telegram_leads']), 'the form switches optional modules only');
        $this->assertNotContains('href="/admin/m/importer/"', $save([]));
        $this->assertSame(404, $this->http('GET', '/admin/m/importer/', null, [], true)['status']);

        // Not for an editor.
        \AgeCMS\Auth::createUser('writer', 'long-enough-pass-1', 'editor');
        $this->http('POST', '/admin/index.php', http_build_query(['action' => 'logout', 'csrf' => $csrf]), self::FORM, true);
        $this->http('POST', '/admin/index.php', http_build_query(['action' => 'login', 'username' => 'writer', 'password' => 'long-enough-pass-1']), self::FORM, true);
        $page = $this->http('GET', $tab, null, [], true)['body'];
        $this->assertContains('меняет администратор', $page);
        preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
        $this->http('POST', $tab, http_build_query(['action' => 'optional_modules_save', 'module' => 'importer', 'enabled' => '1', 'csrf' => $m[1]]), self::FORM, true);
        $this->assertSame(404, $this->http('GET', '/admin/m/importer/', null, [], true)['status']);
        Config::reset();
        SkillRegistry::reset();
        $this->assertSame('disabled', $this->status());
        $this->stop();
    }

    public function testACopiedPageWithoutTheImporterIsShownAndSaysHowToEditIt(): void
    {
        $this->boot();
        $this->createPage('kopiya', ['blocks' => [['id' => CopyPage::BLOCK_ID, 'type' => Theme::COPY_BLOCK, 'data' => [
            'copy_html_attrs' => '', 'copy_body_attrs' => '', 'copy_head' => '<title>Копия</title>', 'copy_body' => '<h1>Скопировано</h1>', 'copy_text' => 'Скопировано', 'copy_mode' => 'source', 'copy_key' => str_repeat('a', 16),
        ]]]]);
        $this->assertContains('Скопировано', $this->http('GET', '/kopiya')['body'], 'visitors see the page');
        $this->login();
        $seen = $this->http('GET', '/kopiya', null, [], true)['body'];
        $this->assertContains('/admin/?s=edit&amp;slug=kopiya', $seen, 'the pencil leads to a page that exists');
        $this->assertNotContains('Править текст', $seen, 'no editor that could not save');
        $edit = $this->http('GET', '/admin/?s=edit&slug=kopiya', null, [], true)['body'];
        $this->assertContains('tab=extra', $edit);
        $this->assertNotContains('Править копию', $edit);

        ModuleInstaller::setEnabled('importer', true, 'test');
        $this->assertContains('Править копию', $this->http('GET', '/admin/?s=edit&slug=kopiya', null, [], true)['body']);
        $this->assertContains('Править текст', $this->http('GET', '/kopiya', null, [], true)['body']);
        $this->stop();
    }
}
