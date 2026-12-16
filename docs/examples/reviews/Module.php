<?php
declare(strict_types=1);

namespace AgeCMS\Modules\Reviews;

use AgeCMS\{Actor, AdminModuleInterface, AgeCMSException, Database, EventBus, ModuleRequest, ModuleResponse, ModuleSettings, ModuleSitemap, SitemapModuleInterface};
use PDO;

/**
 * Reviews of visitors: a public page, a form, approval in the admin, tools for an agent. A complete small module to copy from.
 * Forms are protected by the core: same site, signed time token, limits per address. The module only checks its own fields.
 */
final class Module implements SitemapModuleInterface, AdminModuleInterface
{
    /** Subscriptions to events and tasks of the scheduler go here. This module only raises an event of its own. */
    public function register(): void
    {
    }

    /** Public addresses, see "routes" in manifest.json. The page is drawn inside the theme of the site. */
    public function handle(ModuleRequest $request): ModuleResponse
    {
        if ($request->path === '/otzyvy') {
            $html = '<section class="section"><h1>Отзывы</h1>';
            foreach ($this->items(true) as $r) {
                $html .= '<article><p>' . nl2br(ag_e($r['body'])) . '</p><p><b>' . ag_e($r['author']) . '</b>, ' . ag_e(substr((string)$r['created_at'], 0, 10)) . '</p></article>';
            }
            return ModuleResponse::html('Отзывы', $html . '<p><a href="/otzyvy/novyj">Оставить отзыв</a></p></section>')
                ->withDescription('Отзывы наших клиентов');
        }

        $author = trim((string)($request->body['author'] ?? ''));
        $body = trim((string)($request->body['body'] ?? ''));
        $error = '';
        if ($request->method === 'POST') {
            if ($author === '' || $body === '' || mb_strlen($author) > 80 || mb_strlen($body) > 2000) {
                $error = '<p role="alert">Напишите имя (до 80 знаков) и текст отзыва (до 2000 знаков).</p>';
            } else {
                Database::write(static fn(PDO $pdo) => $pdo->prepare('INSERT INTO mod_reviews_items (author, body, created_at) VALUES (?, ?, ?)')->execute([$author, $body, ag_now()]));
                EventBus::trigger('reviews.created', ['author' => $author, 'body' => $body]); // a webhook or another module may listen
                return ModuleResponse::html('Спасибо', '<section class="section"><h1>Спасибо!</h1><p>Отзыв появится после проверки.</p></section>');
            }
        }
        return ModuleResponse::html('Новый отзыв', '<section class="section"><h1>Новый отзыв</h1>' . $error
            . '<form method="post">' . ag_module_form_fields()
            . '<p><label>Имя<br><input name="author" maxlength="80" required value="' . ag_e($author) . '"></label></p>'
            . '<p><label>Отзыв<br><textarea name="body" rows="6" maxlength="2000" required>' . ag_e($body) . '</textarea></label></p>'
            . '<p><button type="submit">Отправить</button></p></form></section>', $error === '' ? 200 : 422);
    }

    /** Pages of the admin, see "admin" in manifest.json. The login, the right and CSRF are checked before this is called. */
    public function handleAdmin(ModuleRequest $request, Actor $actor): ModuleResponse
    {
        if ($request->method === 'POST') {
            $this->approve((int)($request->body['id'] ?? 0));
            return ModuleResponse::redirect('/admin/m/reviews/');
        }
        $rows = '';
        foreach ($this->items() as $r) {
            $rows .= '<tr><td>' . ag_e($r['author']) . '</td><td>' . ag_e($r['body']) . '</td><td>' . ($r['approved']
                ? '<span class="tag ok">на сайте</span>'
                : '<form method="post">' . ag_admin_csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn sm" type="submit">Опубликовать</button></form>') . '</td></tr>';
        }
        return ModuleResponse::html('Отзывы', '<div class="panel">' . ($rows === ''
            ? '<div class="panel-b"><p class="empty">Отзывов пока нет.</p></div>'
            : '<div class="tbl-scroll"><table class="tbl"><thead><tr><th>Автор</th><th>Отзыв</th><th>Состояние</th></tr></thead><tbody>' . $rows . '</tbody></table></div>') . '</div>');
    }

    /** Tools of an agent: reviews__list and reviews__approve, described in skills/*.json. */
    public function callSkill(string $skill, array $args, Actor $actor): array
    {
        return match ($skill) {
            'list' => ['reviews' => $this->items(isset($args['approved']) ? (bool)$args['approved'] : null)],
            'approve' => $this->approve((int)$args['id']),
            default => throw new AgeCMSException("Unknown skill {$skill}"),
        };
    }

    public function sitemapUrls(): iterable
    {
        yield ['path' => '/otzyvy'];
    }

    /** @return array{id:int,approved:bool} */
    private function approve(int $id): array
    {
        $found = Database::write(static function (PDO $pdo) use ($id): bool {
            $stmt = $pdo->prepare('UPDATE mod_reviews_items SET approved = 1 WHERE id = ?');
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        });
        if (!$found) {
            throw new AgeCMSException("Review {$id} not found");
        }
        ModuleSitemap::ping('reviews', ['/otzyvy']); // search engines learn about the new text at once
        return ['id' => $id, 'approved' => true];
    }

    /** @return list<array<string,mixed>> */
    private function items(?bool $approved = null): array
    {
        $limit = (int)ModuleSettings::get('reviews', 'per_page');
        return $approved === null
            ? Database::rows('SELECT * FROM mod_reviews_items ORDER BY id DESC LIMIT ?', [$limit])
            : Database::rows('SELECT * FROM mod_reviews_items WHERE approved = ? ORDER BY id DESC LIMIT ?', [(int)$approved, $limit]);
    }
}
