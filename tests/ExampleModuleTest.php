<?php
declare(strict_types=1);

require_once __DIR__ . '/support/HttpCase.php';

use AgeCMS\{Actor, Api, Config, ModuleInstaller, Security, Seo, SkillRegistry};

/** docs/examples/reviews is what people and agents copy a new module from: it has to work on the present core. */
final class ExampleModuleTest extends HttpCase
{
    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    public function testTheExampleWorksFromTheFormToTheSite(): void
    {
        $this->boot();
        $root = dirname(__DIR__) . '/docs/examples/reviews';
        $files = [];
        foreach (['manifest.json', 'Module.php', 'migrations/001_init.sql', 'skills/list.json', 'skills/approve.json'] as $name) {
            $files[$name] = (string)file_get_contents($root . '/' . $name);
        }
        $done = ModuleInstaller::install($files, false, 'test');
        $this->assertSame(['ok', null], [$done['status'], $done['reason']]);

        // A visitor: a broken form first, then a review with a tag in it.
        $this->assertContains('name="author"', $this->http('GET', '/otzyvy/novyj')['body']);
        $issued = (string)(time() - 5);
        $token = $issued . '.' . Security::sign('form', $issued);
        $send = fn(array $f): array => $this->http('POST', '/otzyvy/novyj', http_build_query($f + ['token' => $token, 'website_hp' => '']), self::FORM);
        $this->assertSame(422, $send(['author' => '', 'body' => 'x'])['status']);
        $this->assertContains('Спасибо', $send(['author' => 'Анна <b>', 'body' => 'Всё хорошо'])['body']);
        $this->assertNotContains('Всё хорошо', $this->http('GET', '/otzyvy')['body'], 'not before approval');

        // The admin sees it, an agent publishes it.
        $this->http('POST', '/admin/index.php', http_build_query(['action' => 'login', 'username' => 'admin', 'password' => 'Passw0rd-test-1']), self::FORM, true);
        $page = $this->http('GET', '/admin/m/reviews/', null, [], true);
        $this->assertSame(200, $page['status']);
        $this->assertContains('Анна &lt;b&gt;', $page['body']);
        $this->assertContains('Опубликовать', $page['body']);
        SkillRegistry::reset();
        $list = Api::call(Actor::agent('a', 'viewer'), 'reviews__list', ['approved' => false])['reviews'];
        $this->assertSame(1, count($list));
        $this->assertSame(['id' => 1, 'approved' => true], Api::call(Actor::agent('a', 'editor'), 'reviews__approve', ['id' => (int)$list[0]['id']]));

        $site = $this->http('GET', '/otzyvy')['body'];
        $this->assertContains('Всё хорошо', $site);
        $this->assertContains('Анна &lt;b&gt;', $site);
        $this->assertContains('/otzyvy</loc>', Seo::sitemap());

        // And from the admin with the button.
        $send(['author' => 'Пётр', 'body' => 'Второй']);
        preg_match('/name="csrf" value="([^"]+)"/', $this->http('GET', '/admin/m/reviews/', null, [], true)['body'], $m);
        $this->assertSame(303, $this->http('POST', '/admin/m/reviews/', http_build_query(['csrf' => $m[1], 'id' => 2]), self::FORM, true)['status']);
        $this->assertContains('Второй', $this->http('GET', '/otzyvy')['body']);
        Config::reset();
    }
}
