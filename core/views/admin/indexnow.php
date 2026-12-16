<?php
/**
 * «Система», IndexNow: узнают ли поисковики об изменениях, что отправлено последним, отправка всего сайта.
 *
 * @var string $csrf
 */
defined('AGECMS_BOOTED') || exit;

use AgeCMS\IndexNow;

$inOn = IndexNow::enabled();
$inReach = IndexNow::reachable();
$inState = IndexNow::state();
$inAt = static fn(int $t): string => h(admin_date(gmdate('Y-m-d\TH:i:s\Z', $t)));
$inWaiting = IndexNow::waiting();
$inLast = $inState['last'];
[$inTag, $inText] = match (true) {
    !$inReach => ['plain', 'ждёт домена'],
    !$inOn => ['plain', 'выключен'],
    $inState['fails'] > 0 => ['warn', 'сбой'],
    default => ['ok', 'работает'],
};
?>
<section class="panel" id="indexnow">
    <div class="panel-h"><h2>IndexNow: быстрая индексация</h2><span class="tag <?= $inTag ?>"><?= $inText ?></span></div>
    <div class="panel-b">
        <p class="muted">Страницу сохранили, удалили или перенесли, и сайт сразу сообщает об этом Яндексу, Bing и другим поисковикам с IndexNow. Делать ничего не нужно. Google этот способ не поддерживает и приходит по <a href="/sitemap.xml" target="_blank" rel="noopener">карте сайта</a>.</p>
        <?php if (!$inReach): ?>
            <div class="notice"><?= icon('info') ?><div><p>Сайт открыт не на домене или без https, поисковики его не увидят. Когда он переедет на домен, всё заработает само, а кнопка здесь отправит сразу все страницы.</p></div></div>
        <?php elseif ($inOn && $inState['fails'] > 0): ?>
            <div class="notice warn" role="status"><?= icon('warning-circle') ?><div><p><b>Последняя отправка не прошла:</b> <?= h(IndexNow::explain((int)($inLast['status'] ?? 0))) ?>. Адреса не потеряны, сайт повторит сам<?= $inState['retry_at'] > time() ? ' после ' . $inAt((int)$inState['retry_at']) : '' ?>.</p></div></div>
        <?php endif; ?>
        <?php if ($inOn): ?>
        <dl class="facts">
            <div><dt>Последняя отправка</dt><dd><?= $inLast === null ? 'ещё не было' : $inAt((int)$inLast['at']) . ', адресов ' . (int)$inLast['count'] . ': ' . h(IndexNow::explain((int)$inLast['status'])) ?></dd></div>
            <div><dt>Всего принято адресов</dt><dd class="num"><?= (int)$inState['total'] ?></dd></div>
            <div><dt>Ждут отправки</dt><dd class="num"><?= $inWaiting ?></dd></div>
            <div><dt>Ключ сайта</dt><dd><a href="<?= h(IndexNow::keyUrl()) ?>" target="_blank" rel="noopener">открыть файл ключа</a></dd></div>
        </dl>
        <?php endif; ?>
        <?php if ($inReach): ?>
        <form method="post">
            <?= admin_post_fields($csrf, 'indexnow_save') ?>
            <label class="chk"><input type="checkbox" name="indexnow" value="1"<?= $inOn ? ' checked' : '' ?>><span>Сообщать поисковикам об изменениях <small>(выключите, если сайт закрыт от поиска)</small></span></label>
            <div class="row center">
                <button class="btn primary" type="submit">Сохранить</button>
                <?php if ($inOn): ?><button class="btn" type="submit" name="action" value="indexnow_all"><?= icon('upload-simple') ?>Отправить весь сайт</button><?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
    </div>
    <?php if ($inOn && $inState['log'] !== []): ?>
        <h3 class="task-h">Последние отправки</h3>
        <ul class="task-list">
        <?php foreach (array_slice($inState['log'], 0, 5) as $entry): $good = in_array((int)$entry['status'], [200, 202], true); $paths = array_map(static fn(string $u): string => (string)(parse_url($u, PHP_URL_PATH) ?: '/'), $entry['urls']); ?>
            <li>
                <div class="task-name"><b><?= h(implode(', ', array_slice($paths, 0, 3))) ?><?= (int)$entry['count'] > 3 ? ' и ещё ' . ((int)$entry['count'] - 3) : '' ?></b><small class="muted"><?= h(IndexNow::explain((int)$entry['status'])) ?></small></div>
                <div class="task-when"><span class="num"><?= $inAt((int)$entry['at']) ?></span></div>
                <span class="tag <?= $good ? 'ok' : 'warn' ?>"><?= (int)$entry['status'] ?: 'нет' ?></span>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
