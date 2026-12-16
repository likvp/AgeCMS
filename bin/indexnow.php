<?php
declare(strict_types=1);

// php bin/indexnow.php            print whether IndexNow works: what was sent last, what waits
// php bin/indexnow.php --check    also open the key file of the site the way a search engine does
// php bin/indexnow.php --all      tell search engines about every page of the site (after a move to its domain)
// php bin/indexnow.php --on | --off
//
// Saved, deleted and moved pages are sent by the site itself, without this script and without cron. Run it as the PHP user of the site.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../core/bootstrap.php';

use AgeCMS\{AgeCMSException, IndexNow, Scheduler, Seo};

$opts = getopt('', ['check', 'all', 'on', 'off']);
try {
    if (isset($opts['on']) || isset($opts['off'])) {
        IndexNow::switch(isset($opts['on']));
    }
    if (!IndexNow::enabled()) {
        echo 'indexnow: off (' . (IndexNow::reachable() ? 'switched off in the settings, switch on: --on' : Seo::siteUrl() . ' is not a public https address') . ")\n";
        exit(isset($opts['all']) || isset($opts['check']) ? 1 : 0);
    }
    if (isset($opts['check']) || isset($opts['all'])) {
        $problem = IndexNow::checkKey();
        echo 'key file: ' . ($problem === '' ? 'ok' : $problem) . "\n";
        if ($problem !== '') {
            exit(1);
        }
    }
    if (isset($opts['all'])) {
        $queued = IndexNow::queueAll();
        $sent = 0;
        while (($n = IndexNow::flush()) > 0) {
            $sent += $n;
        }
        echo "queued={$queued} sent={$sent}\n";
    }
    $state = IndexNow::state();
    $when = static fn(int $t): string => (new DateTimeImmutable('@' . $t))->setTimezone(Scheduler::zone())->format('Y-m-d H:i:s');
    echo 'indexnow: ' . ($state['fails'] > 0 ? 'failing' : 'on') . ' waiting=' . IndexNow::waiting() . ' total=' . $state['total'] . "\n";
    if ($state['last'] !== null) {
        $last = $state['last'];
        echo 'last: ' . $when((int)$last['at']) . ", {$last['count']} addresses, code {$last['status']} ({$last['via']}), " . IndexNow::explain((int)$last['status']) . "\n";
    }
    if ($state['retry_at'] > time()) {
        echo 'next try: ' . $when((int)$state['retry_at']) . "\n";
    }
    exit($state['fails'] > 0 ? 1 : 0);
} catch (AgeCMSException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
