<?php
/**
 * «Система», proxies for Telegram.
 *
 * @var string $csrf
 * @var array<string,array{ok:bool,ms:int,error:string}>|null $proxyCheck
 */
defined('AGECMS_BOOTED') || exit;

use AgeCMS\TelegramProxies;

$proxies = TelegramProxies::all();
$back = admin_url('system') . '#telegram-proxies'; // the answer is in the list, so come back to it
?>
<section class="panel" id="telegram-proxies">
    <div class="panel-h"><h2>Прокси для Telegram</h2><span class="tag plain"><?= $proxies === [] ? 'напрямую' : 'в списке ' . count($proxies) ?></span></div>
    <div class="panel-b">
        <p class="muted">Нужны, если хостинг не пускает сайт к Telegram. Через них уходят заявки, оповещения и резервные копии. Сайт пробует прокси сверху вниз, а если не соединился ни один, идёт напрямую. Остальные запросы сайта прокси не используют.</p>
        <?php if ($proxies !== []): ?>
        <ol class="plist">
            <?php foreach ($proxies as $i => $proxy): $id = TelegramProxies::id($proxy); $label = TelegramProxies::label($proxy); $res = $proxyCheck[$id] ?? null; ?>
            <li><span class="num muted"><?= $i + 1 ?></span>
                <div class="grow"><b class="mono"><?= h($label) ?></b>
                    <p><?php if ($res !== null): ?><span class="tag <?= $res['ok'] ? 'ok' : 'err' ?>"><?= $res['ok'] ? 'работает, ' . (int)$res['ms'] . ' мс' : 'не отвечает' ?></span> <?php endif; ?><small class="muted"><?= str_contains($proxy, '@') ? 'с логином' : 'без логина' ?><?= $res !== null && !$res['ok'] && $res['error'] !== '' ? '. ' . h($res['error']) : '' ?></small></p></div>
                <div class="actions-row">
                    <?php if ($i > 0): ?><form method="post" action="<?= h($back) ?>" class="inline"><?= admin_post_fields($csrf, 'tg_proxy_up') ?><input type="hidden" name="id" value="<?= h($id) ?>"><button class="btn sm" type="submit" aria-label="Поднять выше: <?= h($label) ?>"><?= icon('caret-up') ?>Выше</button></form><?php endif; ?>
                    <form method="post" action="<?= h($back) ?>" class="inline" data-confirm="Удалить прокси?" data-confirm-text="<?= h($label) ?>" data-confirm-ok="Удалить"><?= admin_post_fields($csrf, 'tg_proxy_delete') ?><input type="hidden" name="id" value="<?= h($id) ?>"><button class="btn sm danger" type="submit" aria-label="Удалить: <?= h($label) ?>"><?= icon('trash') ?>Удалить</button></form>
                </div></li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
        <form method="post">
            <?= admin_post_fields($csrf, 'tg_proxy_add') ?>
            <label class="f"><span>Добавить прокси <small>(по одному в строке)</small></span><textarea class="in mono" name="proxies" rows="3" maxlength="8000" required autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="socks5h://логин:пароль@хост:порт"></textarea><small class="hint">Подходит и запись хост:порт:логин:пароль. Типы: socks5h (если тип не указан), socks5, http, https. Логин и пароль после сохранения не показываются.</small></label>
            <div class="row center">
                <button class="btn primary" type="submit"><?= icon('plus') ?>Добавить</button>
                <?php if ($proxies !== []): ?><button class="btn" type="submit" name="action" value="tg_proxy_check" formaction="<?= h($back) ?>" formnovalidate><?= icon('magnifying-glass') ?>Проверить все</button><?php endif; ?>
            </div>
        </form>
    </div>
</section>
