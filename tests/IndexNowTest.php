<?php
declare(strict_types=1);

use AgeCMS\{AgeCMSException, Api, Background, Config, Content, IndexNow, Queue, Router, Seo};

final class IndexNowTest extends TestCase
{
    private function site(): void
    {
        $this->freshSite();
        Config::set('site_url', 'https://site.ru');
    }

    /** @return list<string> paths that wait, sorted */
    private function waiting(): array
    {
        $out = array_map(static fn(string $f): string => substr((string)json_decode((string)file_get_contents($f), true)['url'], strlen('https://site.ru')), glob(Queue::dir() . '/ping/*.json') ?: []);
        sort($out);
        return $out;
    }

    private function clear(): void
    {
        array_map('unlink', glob(Queue::dir() . '/ping/*.json') ?: []);
    }

    /** @param list<array{status:int,body:string}|null> $answers */
    private function answers(array $answers, array &$calls): callable
    {
        return static function (string $to, array $body) use (&$answers, &$calls): ?array {
            $calls[] = [$to, $body];
            return array_shift($answers);
        };
    }

    public function testEveryChangeASearchEngineShouldSeeIsQueued(): void
    {
        $this->site();
        $this->createPage('a');
        $this->assertSame(['/a'], $this->waiting(), 'a new page');
        $this->clear();

        Content::updatePage($this->admin(), 'a', ['title' => 'Other']);
        Content::updatePage($this->admin(), 'a', ['title' => 'Another']);
        $this->assertSame(['/a'], $this->waiting(), 'two saves of one page are one address');
        $this->clear();

        Content::renamePage($this->admin(), 'a', 'b');
        $this->assertSame(['/a', '/b'], $this->waiting(), 'the old address redirects now, the new one is new');
        $this->clear();

        Content::updatePage($this->admin(), 'b', ['is_noindex' => 1]);
        $this->assertSame(['/b'], $this->waiting(), 'hidden from search');
        $this->clear();
        Content::updatePage($this->admin(), 'b', ['title' => 'Quiet']);
        $this->assertSame([], $this->waiting(), 'a hidden page is nobody\'s business');
        Content::updatePage($this->admin(), 'b', ['is_noindex' => 0]);
        $this->clear();

        Content::deletePage($this->admin(), 'b');
        $this->assertSame(['/b'], $this->waiting(), 'deleted');
        $this->clear();
        Content::restorePage($this->admin(), 'b');
        $this->assertSame(['/b'], $this->waiting(), 'restored');
        $this->clear();

        $this->createPage('draft', ['is_published' => 0]);
        Content::deletePage($this->admin(), 'draft');
        $this->assertSame([], $this->waiting(), 'a draft was never public');
    }

    public function testRequestFollowsTheProtocolAndEmptiesTheQueue(): void
    {
        $this->site();
        Seo::queuePing('index');
        Seo::queuePing('a');
        IndexNow::queue('https://evil.example/x');
        $calls = [];
        $this->assertSame(2, IndexNow::flush($this->answers([['status' => 200, 'body' => '']], $calls)));
        $this->assertSame('https://api.indexnow.org/indexnow', $calls[0][0]);
        $key = Config::get('indexnow_key');
        $this->assertSame(['host' => 'site.ru', 'key' => $key, 'keyLocation' => "https://site.ru/{$key}.txt"], array_diff_key($calls[0][1], ['urlList' => 1]));
        $urls = $calls[0][1]['urlList'];
        sort($urls);
        $this->assertSame(['https://site.ru/', 'https://site.ru/a'], $urls, 'another site never gets into the list');
        $this->assertSame([], $this->waiting());
        $state = IndexNow::state();
        $this->assertSame([2, 0, 200, 'api.indexnow.org'], [$state['total'], $state['fails'], $state['last']['status'], $state['last']['via']]);
        $this->assertSame(false, Background::pending());
    }

    public function testNothingIsLostWhileEnginesAreSilent(): void
    {
        $this->site();
        Seo::queuePing('a');
        $calls = [];
        $now = time();
        $this->assertSame(0, IndexNow::flush($this->answers([null, ['status' => 503, 'body' => '']], $calls), $now));
        $this->assertSame(['api.indexnow.org', 'yandex.com'], array_map(static fn(array $c): string => (string)parse_url($c[0], PHP_URL_HOST), $calls), 'the second address is asked when the first is silent');
        $this->assertSame(['/a'], $this->waiting());
        $this->assertSame(1, IndexNow::state()['fails']);
        $this->assertSame(false, Background::pending(), 'visits are not kept busy during the pause');

        $calls = [];
        IndexNow::flush($this->answers([], $calls), $now + 60);
        $this->assertSame([], $calls, 'the pause is kept');
        $this->assertSame(0, IndexNow::flush($this->answers([['status' => 429, 'body' => '']], $calls), $now + 301));
        $this->assertSame($now + 301 + 900, IndexNow::state()['retry_at'], 'the pause grows');
        $this->assertSame(1, IndexNow::flush($this->answers([['status' => 202, 'body' => '']], $calls), $now + 1300));
        $this->assertSame([0, 0], [IndexNow::state()['fails'], IndexNow::state()['retry_at']]);

        Seo::queuePing('old');
        $this->assertSame(0, IndexNow::flush($this->answers([], $calls), $now + 8 * 86400));
        $this->assertSame([], $this->waiting(), 'a week later it is no news');
    }

    public function testRefusedListIsNotSentForever(): void
    {
        $this->site();
        Seo::queuePing('a');
        $calls = [];
        $this->assertSame(0, IndexNow::flush($this->answers([['status' => 422, 'body' => '']], $calls)));
        $this->assertSame([1, []], [count($calls), $this->waiting()]);
    }

    public function testPageSavedDuringTheRequestStaysInTheQueue(): void
    {
        $this->site();
        Seo::queuePing('a');
        IndexNow::flush(static function (): array {
            usleep(1000);
            Seo::queuePing('a');
            return ['status' => 200, 'body' => ''];
        });
        $this->assertSame(['/a'], $this->waiting());
    }

    public function testMoreThanOneBatchGoesInSeveralRequests(): void
    {
        $this->site();
        for ($i = 0; $i < 1003; $i++) {
            Seo::queuePing('p' . $i);
        }
        $calls = [];
        $post = $this->answers([['status' => 200, 'body' => ''], ['status' => 200, 'body' => '']], $calls);
        $this->assertSame([1000, 3, 0], [IndexNow::flush($post), IndexNow::flush($post), IndexNow::flush($post)]);
        $this->assertSame(1003, IndexNow::state()['total']);
    }

    public function testWholeSiteIsSentOnceInAWhileAndOnlyPublicPages(): void
    {
        $this->site();
        $this->createPage('a');
        $this->createPage('draft', ['is_published' => 0]);
        $this->createPage('private', ['is_noindex' => 1]);
        $this->clear();
        $this->assertSame(1, IndexNow::queueAll());
        $this->assertSame(['/a'], $this->waiting());
        $this->assertThrows(AgeCMSException::class, fn() => IndexNow::queueAll(), 'мин');
        $this->assertSame(1, IndexNow::queueAll(time() + 700));
    }

    public function testSwitchAndClosedSites(): void
    {
        $this->site();
        Seo::queuePing('a');
        IndexNow::switch(false);
        $this->assertSame([false, []], [IndexNow::enabled(), $this->waiting()]);
        Seo::queuePing('a');
        $this->assertSame([], $this->waiting());
        $this->assertThrows(AgeCMSException::class, fn() => IndexNow::queueAll(), 'выключен');
        Config::set('indexnow_key', '');
        IndexNow::switch(true);
        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', IndexNow::key()), 'an old site without a key gets one');
        foreach (['http://site.ru', 'https://localhost', 'https://10.0.0.5', 'https://site.test', 'https://intranet', 'https://site.local'] as $url) {
            Config::set('site_url', $url);
            $this->assertSame(false, IndexNow::enabled(), $url);
        }
    }

    public function testAgentSeesTheState(): void
    {
        $this->site();
        $now = Api::call($this->admin(), 'get_site_structure', [])['indexnow'];
        $this->assertSame(['enabled' => true, 'waiting' => 0, 'failing' => false, 'last_ok' => null], $now);
    }
}
