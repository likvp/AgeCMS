<?php
declare(strict_types=1);

namespace AgeCMS;

use InvalidArgumentException;
use PDO;

/**
 * The only place that writes pages and menus. Every operation checks the role, the freeze flag,
 * the schema and the circuit breaker, records a revision and then invalidates the cache by tags.
 * Normally called from the write queue, which makes sure only one writer runs at a time.
 */
final class Content
{
    public const DELETE_DESC = 'Удаление страницы';
    public const CREATE_DESC = 'Создание страницы';
    public const PURGE_DESC = 'Удаление навсегда';
    /** The last revision of an address a page moved away from reads "Перенос на /new-address". */
    public const MOVED_TO = 'Перенос на ';
    public const MOVED_FROM = 'Перенос с ';

    /**
     * Sets one field of one block. $path is dotted: "h1" or "items.2.title".
     *
     * @return array<string,mixed>
     */
    public static function updateBlockField(Actor $actor, string $slug, string $blockId, string $path, mixed $value): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $blockId, $path, $value): array {
            $before = self::requireDoc($slug);
            $after = $before;
            $index = self::blockIndex($after, $blockId);
            try {
                self::setPath($after['blocks'][$index]['data'], explode('.', $path), $value);
            } catch (InvalidArgumentException $e) {
                throw new ValidationException([$e->getMessage()]);
            }
            return self::commit($pdo, $actor, $slug, "Правка поля {$blockId}.{$path}", $before, SchemaValidator::document($after), false);
        });
    }

    /**
     * Merges $payload into the block's data (top-level keys only).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function updateBlockData(Actor $actor, string $slug, string $blockId, array $payload): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $blockId, $payload): array {
            if ($payload === []) {
                throw new ValidationException(['payload must not be empty']);
            }
            $before = self::requireDoc($slug);
            $after = $before;
            $index = self::blockIndex($after, $blockId);
            foreach ($payload as $key => $value) {
                $after['blocks'][$index]['data'][$key] = $value;
            }
            return self::commit($pdo, $actor, $slug, "Правка блока {$blockId}: " . implode(', ', array_keys($payload)), $before, SchemaValidator::document($after), false);
        });
    }

    /**
     * @param array<string,mixed> $fields page document fields, "title" is required
     * @return array<string,mixed>
     */
    /**
     * Adds a block of a type from the theme. $after is the id of the block it follows, '' puts it first, null last.
     * Without $data the block gets the placeholder text of its required fields (see BlockEditor::skeleton).
     *
     * @param array<string,mixed>|null $data
     * @return array<string,mixed> the usual result and block_id
     */
    public static function addBlock(Actor $actor, string $slug, string $type, ?string $after, ?array $data): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $type, $after, $data): array {
            $before = self::requireDoc($slug);
            $theme = $before['theme'] !== '' ? $before['theme'] : Theme::active();
            $schema = Theme::exists($theme) ? (Theme::blocks($theme)[$type] ?? null) : null;
            if ($schema === null) {
                throw new ValidationException(["Block type '{$type}' is not defined by theme '{$theme}'"]);
            }
            $id = BlockEditor::newId($before, $type);
            $block = ['id' => $id, 'type' => $type, 'data' => $data ?? BlockEditor::skeleton($schema['fields'] ?? [])];
            $next = $before;
            array_splice($next['blocks'], self::insertAt($before, $after), 0, [$block]);
            $result = self::commit($pdo, $actor, $slug, "Добавление блока {$id}", $before, SchemaValidator::document($next), false);
            return $result + ['block_id' => $id];
        });
    }

    /**
     * Moves a block behind $after ('' moves it to the top).
     *
     * @return array<string,mixed>
     */
    public static function moveBlock(Actor $actor, string $slug, string $blockId, string $after): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $blockId, $after): array {
            $before = self::requireDoc($slug);
            $index = self::blockIndex($before, $blockId);
            if ($after === $blockId) {
                throw new ValidationException(['A block cannot follow itself']);
            }
            $moved = $before;
            [$block] = array_splice($moved['blocks'], $index, 1);
            array_splice($moved['blocks'], self::insertAt($moved, $after), 0, [$block]);
            return self::commit($pdo, $actor, $slug, "Перенос блока {$blockId}", $before, SchemaValidator::document($moved), false);
        });
    }

    /**
     * Copies a block right behind itself under a new id.
     *
     * @return array<string,mixed> the usual result and block_id of the copy
     */
    public static function duplicateBlock(Actor $actor, string $slug, string $blockId): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $blockId): array {
            $before = self::requireDoc($slug);
            $index = self::blockIndex($before, $blockId);
            $copy = $before['blocks'][$index];
            $copy['id'] = BlockEditor::newId($before, $copy['type']);
            $after = $before;
            array_splice($after['blocks'], $index + 1, 0, [$copy]);
            $result = self::commit($pdo, $actor, $slug, "Копия блока {$blockId}", $before, SchemaValidator::document($after), false);
            return $result + ['block_id' => $copy['id']];
        });
    }

    /**
     * Removes a block. It stays in the history and comes back with rollback_revision.
     *
     * @return array<string,mixed>
     */
    public static function deleteBlock(Actor $actor, string $slug, string $blockId): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $blockId): array {
            $before = self::requireDoc($slug);
            $index = self::blockIndex($before, $blockId);
            $after = $before;
            array_splice($after['blocks'], $index, 1);
            return self::commit($pdo, $actor, $slug, "Удаление блока {$blockId}", $before, SchemaValidator::document($after), false);
        });
    }

    /** @param array<string,mixed> $doc */
    private static function insertAt(array $doc, ?string $after): int
    {
        if ($after === null) {
            return count($doc['blocks']);
        }
        return $after === '' ? 0 : self::blockIndex($doc, $after) + 1;
    }

    public static function createPage(Actor $actor, string $slug, array $fields): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $fields): array {
            if (!Pages::slugValid($slug)) {
                throw new ValidationException(["'{$slug}' is not a valid slug"]);
            }
            if (Pages::row($slug) !== null) {
                throw new ValidationException(["Page '{$slug}' already exists"]);
            }
            if (($owner = ModuleRoutes::claimedBy($slug)) !== null) {
                throw new ValidationException(["The address '/{$slug}' belongs to the module {$owner}"]);
            }
            return self::commit($pdo, $actor, $slug, self::CREATE_DESC, [], SchemaValidator::document($fields), true);
        });
    }

    /**
     * Changes meta fields and/or replaces the blocks list.
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    public static function updatePage(Actor $actor, string $slug, array $fields): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $fields): array {
            if ($fields === []) {
                throw new ValidationException(['No fields to update']);
            }
            $before = self::requireDoc($slug);
            $after = array_replace($before, $fields);
            return self::commit($pdo, $actor, $slug, 'Правка страницы: ' . implode(', ', array_keys($fields)), $before, SchemaValidator::document($after), false);
        });
    }

    /**
     * Restores the page to its state right after revision $revisionId. The rollback is itself a new revision.
     *
     * @return array<string,mixed>
     */
    public static function rollback(Actor $actor, string $slug, int $revisionId): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $revisionId): array {
            $before = Pages::doc($slug) ?? [];
            if ($before === [] && Database::value('SELECT action_desc FROM revisions WHERE page_slug = ? ORDER BY id DESC LIMIT 1', [$slug]) === self::PURGE_DESC) {
                throw new ValidationException(["Page '{$slug}' was deleted for good and cannot be brought back"]);
            }
            if ($before === [] && str_starts_with((string)Database::value('SELECT action_desc FROM revisions WHERE page_slug = ? ORDER BY id DESC LIMIT 1', [$slug]), self::MOVED_TO)) {
                throw new ValidationException(["Page '{$slug}' moved to another address, open the page at its new address"]);
            }
            $target = Revisions::stateAt($slug, $revisionId);
            if ($target === []) {
                throw new ValidationException(["Revision {$revisionId} is the deletion of the page, pick an earlier one or use restore_page"]);
            }
            try {
                $target = SchemaValidator::document(self::withoutMissingParent($target));
            } catch (ValidationException $e) {
                throw new ValidationException(["Revision {$revisionId} no longer fits the current theme schema: " . $e->getMessage()]);
            }
            $isNew = $before === [];
            return self::commit($pdo, $actor, $slug, $isNew ? "Восстановление страницы из ревизии #{$revisionId}" : "Откат к ревизии #{$revisionId}", $before, $target, $isNew);
        });
    }

    /**
     * Moves a page to another address and leaves a permanent redirect (301) at the old one. The page keeps its
     * content and settings, child pages follow it as their parent, menu entries are updated. History stays at the
     * old address up to the move and continues at the new one.
     *
     * @return array<string,mixed>
     */
    public static function renamePage(Actor $actor, string $slug, string $newSlug): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug, $newSlug): array {
            if ($slug === 'index') {
                throw new ValidationException(['The home page keeps its address']);
            }
            if ($newSlug === $slug) {
                throw new ValidationException(['The new address is the same as the current one']);
            }
            if (!Pages::slugValid($newSlug)) {
                throw new ValidationException(["'{$newSlug}' is not a valid slug"]);
            }
            $before = self::requireDoc($slug);
            if (Pages::row($newSlug) !== null) {
                throw new ValidationException(["Page '{$newSlug}' already exists"]);
            }
            if (($owner = ModuleRoutes::claimedBy($newSlug)) !== null) {
                throw new ValidationException(["The address '/{$newSlug}' belongs to the module {$owner}"]);
            }
            // An address that belongs to a deleted page stays reserved so that it can still be restored.
            $lastAtTarget = Database::value('SELECT action_desc FROM revisions WHERE page_slug = ? ORDER BY id DESC LIMIT 1', [$newSlug]);
            if ($lastAtTarget !== null && !str_starts_with((string)$lastAtTarget, self::MOVED_TO)) {
                throw new ValidationException(["The address '{$newSlug}' belongs to a deleted page, pick another"]);
            }
            $session = CircuitBreaker::ensureSession($pdo, $actor);
            CircuitBreaker::guardModify($pdo, $session, $slug);

            $created = (string)Database::value('SELECT created_at FROM pages WHERE slug = ?', [$slug]);
            $tags = array_merge(['page:' . $slug, 'page:' . $newSlug, 'children:' . $slug, 'children:' . $newSlug], self::childrenTags($before));

            $revisionId = Revisions::record($pdo, $newSlug, $actor, self::MOVED_FROM . '/' . $slug, [], $before);
            Pages::save($pdo, $newSlug, $before, true);
            $pdo->prepare('UPDATE pages SET created_at = ? WHERE slug = ?')->execute([$created, $newSlug]);

            Revisions::record($pdo, $slug, $actor, self::MOVED_TO . '/' . $newSlug, $before, []);
            Pages::delete($pdo, $slug);

            // Redirects: the old address points to the new one, earlier redirects to the old one follow along.
            $now = ag_now();
            $pdo->prepare('UPDATE redirects SET to_slug = ? WHERE to_slug = ?')->execute([$newSlug, $slug]);
            $pdo->prepare('INSERT OR REPLACE INTO redirects (from_slug, to_slug, created_at) VALUES (?, ?, ?)')->execute([$slug, $newSlug, $now]);

            // Children keep their own addresses and now point at the moved parent.
            $kids = $pdo->prepare('SELECT slug FROM pages WHERE parent_slug = ?');
            $kids->execute([$slug]);
            foreach ($kids->fetchAll(PDO::FETCH_COLUMN) as $child) {
                $childBefore = self::requireDoc((string)$child);
                $childAfter = $childBefore;
                $childAfter['parent_slug'] = $newSlug;
                if (Revisions::record($pdo, (string)$child, $actor, "Родитель перенесён: /{$slug} на /{$newSlug}", $childBefore, $childAfter) !== null) {
                    Pages::save($pdo, (string)$child, $childAfter, false);
                    $tags[] = 'page:' . $child;
                }
            }

            // Menu entries that pointed at the old address.
            $from = '/' . $slug;
            foreach ($pdo->query('SELECT name, items_json FROM menus')->fetchAll(PDO::FETCH_ASSOC) as $menu) {
                $items = json_decode((string)$menu['items_json'], true, 512, JSON_THROW_ON_ERROR);
                $changed = false;
                foreach ($items as &$item) {
                    $url = (string)($item['url'] ?? '');
                    if ($url === $from || str_starts_with($url, $from . '#') || str_starts_with($url, $from . '?')) {
                        $item['url'] = '/' . $newSlug . substr($url, strlen($from));
                        $changed = true;
                    }
                }
                unset($item);
                if ($changed) {
                    Revisions::record($pdo, '@menu/' . $menu['name'], $actor, "Меню {$menu['name']}: адрес /{$slug} заменён на /{$newSlug}", ['items' => json_decode((string)$menu['items_json'], true)], ['items' => $items]);
                    $pdo->prepare('UPDATE menus SET items_json = ? WHERE name = ?')->execute([json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $menu['name']]);
                    $tags[] = 'menu:' . $menu['name'];
                }
            }

            return [
                'slug' => $newSlug, 'old_slug' => $slug, 'revision_id' => $revisionId, 'changed' => true, 'tags' => $tags,
                // The old address answers with a redirect now: search engines should learn about both.
                'ping' => self::inSearch($before) ? [$slug, $newSlug] : [],
            ];
        });
    }

    /**
     * Deletes a page. The ledger keeps every revision, so restorePage() can bring it back.
     * The home page and pages that still have children cannot be deleted.
     *
     * @return array<string,mixed>
     */
    public static function deletePage(Actor $actor, string $slug): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug): array {
            if ($slug === 'index') {
                throw new ValidationException(['The home page cannot be deleted']);
            }
            $before = self::requireDoc($slug);
            $stmt = $pdo->prepare('SELECT slug FROM pages WHERE parent_slug = ? ORDER BY slug LIMIT 3');
            $stmt->execute([$slug]);
            $children = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if ($children !== []) {
                throw new ValidationException(["Page '{$slug}' has child pages (" . implode(', ', $children) . '): delete or move them first']);
            }
            $session = CircuitBreaker::ensureSession($pdo, $actor);
            CircuitBreaker::guardModify($pdo, $session, $slug);

            $revisionId = Revisions::record($pdo, $slug, $actor, self::DELETE_DESC, $before, []);
            Pages::delete($pdo, $slug);
            return ['slug' => $slug, 'revision_id' => $revisionId, 'changed' => true, 'tags' => array_merge(['page:' . $slug], self::childrenTags($before)), 'ping' => self::inSearch($before) ? [$slug] : []];
        });
    }

    /**
     * Undoes pages a session created: moves them to the trash (restorePage() brings them back) without counting them towards
     * the share of changed pages of the circuit breaker. Needs CircuitBreaker::allowRollback() for $session first (a person
     * with system.manage, or the agent token that owns the session). A page is removed only when $session created it (its
     * last creation at this address) and nobody outside that session changed it afterwards; children go before parents.
     * Every removal is a regular "Удаление страницы" revision of $actor in the history.
     *
     * @param list<string> $slugs pages to undo, usually what the job remembers it created
     * @return array{deleted:list<string>,missing:list<string>,kept:array<string,string>} kept: slug => why it stays
     */
    public static function rollbackSession(Actor $actor, string $session, array $slugs): array
    {
        Security::requirePermission($actor, 'content.write');
        if (CircuitBreaker::isFrozen()) {
            $info = CircuitBreaker::frozenInfo();
            throw new FrozenException('Writes are frozen since ' . ($info['since'] ?? '?') . ': ' . ($info['reason'] ?? 'circuit breaker') . '. An administrator must run bin/unfreeze.php.');
        }
        $slugs = array_values(array_unique(array_filter($slugs, 'is_string')));
        // Deeper addresses first: a child created by the session goes before its parent.
        usort($slugs, static fn(string $a, string $b): int => [substr_count($b, '/'), $a] <=> [substr_count($a, '/'), $b]);
        Backup::beforeAgentEdit($actor);
        $result = Database::write(static function (PDO $pdo) use ($actor, $session, $slugs): array {
            if (!CircuitBreaker::rollbackAllowed($pdo, $actor, $session)) {
                throw new ForbiddenException("Undoing session {$session} was not allowed: call CircuitBreaker::allowRollback() first");
            }
            $out = ['deleted' => [], 'missing' => [], 'kept' => [], 'tags' => [], 'ping' => []];
            foreach ($slugs as $slug) {
                if ($slug === 'index') {
                    $out['kept'][$slug] = 'главная страница не удаляется';
                    continue;
                }
                $before = Pages::doc($slug);
                if ($before === null) {
                    $out['missing'][] = $slug;
                    continue;
                }
                $stmt = $pdo->prepare('SELECT MAX(id) FROM revisions WHERE page_slug = ? AND session_id = ? AND action_desc = ?');
                $stmt->execute([$slug, $session, self::CREATE_DESC]);
                $created = $stmt->fetchColumn();
                if ($created === null || $created === false) {
                    $out['kept'][$slug] = 'страницу по этому адресу создала не эта сессия';
                    continue;
                }
                // Anything after the creation from outside the session (an edit, a deletion and restore, a move here) keeps it.
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM revisions WHERE page_slug = ? AND id > ? AND (session_id IS NULL OR session_id != ?)');
                $stmt->execute([$slug, $created, $session]);
                if ((int)$stmt->fetchColumn() > 0) {
                    $out['kept'][$slug] = 'страницу меняли после создания';
                    continue;
                }
                $stmt = $pdo->prepare('SELECT slug FROM pages WHERE parent_slug = ? ORDER BY slug LIMIT 3');
                $stmt->execute([$slug]);
                $children = $stmt->fetchAll(PDO::FETCH_COLUMN);
                if ($children !== []) {
                    $out['kept'][$slug] = 'у страницы есть дочерние: ' . implode(', ', $children);
                    continue;
                }
                Revisions::record($pdo, $slug, $actor, self::DELETE_DESC, $before, []);
                Pages::delete($pdo, $slug);
                $out['deleted'][] = $slug;
                if (self::inSearch($before)) {
                    $out['ping'][] = $slug;
                }
                array_push($out['tags'], 'page:' . $slug, ...self::childrenTags($before));
            }
            return $out;
        });
        if ($result['deleted'] !== []) {
            Cache::invalidate(array_values(array_unique($result['tags'])));
            array_map(Seo::queuePing(...), $result['ping']);
            foreach ($result['deleted'] as $slug) {
                EventBus::trigger('content.changed', ['slug' => $slug, 'revision_id' => null, 'actor' => $actor->name]);
            }
        }
        Logger::log('info', 'circuit_breaker.session_rollback', ['actor' => $actor->name, 'session' => $session, 'deleted' => count($result['deleted']), 'kept' => count($result['kept'])]);
        unset($result['tags'], $result['ping']);
        return $result;
    }

    /**
     * Brings a deleted page back in the state it had before the deletion.
     *
     * @return array<string,mixed>
     */
    public static function restorePage(Actor $actor, string $slug): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug): array {
            if (Pages::row($slug) !== null) {
                throw new ValidationException(["Page '{$slug}' exists, nothing to restore"]);
            }
            $last = Database::value('SELECT MAX(id) FROM revisions WHERE page_slug = ?', [$slug]);
            if ($last === null || Database::value('SELECT action_desc FROM revisions WHERE id = ?', [$last]) !== self::DELETE_DESC) {
                throw new NotFoundException("Page '{$slug}' was not deleted");
            }
            $previous = Database::value('SELECT MAX(id) FROM revisions WHERE page_slug = ? AND id < ?', [$slug, $last]);
            $target = Revisions::stateAt($slug, (int)$previous);
            try {
                $target = SchemaValidator::document(self::withoutMissingParent($target));
            } catch (ValidationException $e) {
                throw new ValidationException(["The deleted page no longer fits the current theme schema: " . $e->getMessage()]);
            }
            return self::commit($pdo, $actor, $slug, 'Восстановление страницы', [], $target, true);
        });
    }

    /**
     * Removes a deleted page from the trash for good. The revisions stay: the ledger is append-only and
     * its hash chain must keep verifying, but the page can no longer be restored from the trash.
     *
     * @return array<string,mixed>
     */
    public static function purgePage(Actor $actor, string $slug): array
    {
        Security::requirePermission($actor, 'system.manage');
        return self::run($actor, static function (PDO $pdo) use ($actor, $slug): array {
            if (Pages::row($slug) !== null) {
                throw new ValidationException(["Page '{$slug}' is not in the trash"]);
            }
            $last = Database::value('SELECT MAX(id) FROM revisions WHERE page_slug = ?', [$slug]);
            if ($last === null || Database::value('SELECT action_desc FROM revisions WHERE id = ?', [$last]) !== self::DELETE_DESC) {
                throw new NotFoundException("Page '{$slug}' is not in the trash");
            }
            $revisionId = Revisions::mark($pdo, $slug, $actor, self::PURGE_DESC);
            // The files of a copied page go with it unless another page still uses them.
            try {
                CopyPage::collect();
            } catch (\Throwable $e) {
                Logger::log('warning', 'copy.collect_failed', ['error' => $e->getMessage()]);
            }
            return ['slug' => $slug, 'revision_id' => $revisionId, 'changed' => true, 'tags' => [], 'ping' => []];
        });
    }

    /**
     * A restored page must not point at a parent that has been deleted meanwhile.
     *
     * @param array<string,mixed> $doc
     * @return array<string,mixed>
     */
    private static function withoutMissingParent(array $doc): array
    {
        if (($doc['parent_slug'] ?? '') !== '' && Pages::row((string)$doc['parent_slug']) === null) {
            $doc['parent_slug'] = '';
        }
        return $doc;
    }

    /**
     * Permanent (301) redirects from addresses of the old site, for a move from another CMS: [['from' => '/old/path/?p=12',
     * 'to' => '/new-slug'], ...], up to Redirects::MAX_BATCH per call. from is a path with an optional query (a full address
     * of the old site is cut to its path); to is the path of an existing page or a full https address. A source may not be
     * the address of a page, of the system or of a module, and a target is always a page or another site, so neither chains
     * nor loops can appear. All or nothing: one bad item refuses the whole list. A source already stored is pointed at the
     * new target. Recorded in the history as "@redirects".
     *
     * @param list<array{from:string,to:string}> $items
     * @return array{slug:string,revision_id:?int,changed:bool,added:int,updated:int,unchanged:int}
     */
    public static function addRedirects(Actor $actor, array $items): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $items): array {
            if ($items === [] || !array_is_list($items) || count($items) > Redirects::MAX_BATCH) {
                throw new ValidationException(['items must be a list of 1-' . Redirects::MAX_BATCH . ' redirects']);
            }
            $errors = [];
            $clean = [];
            foreach ($items as $i => $item) {
                $checked = is_array($item) ? Redirects::check($item['from'] ?? null, $item['to'] ?? null) : 'must be an object {from, to}';
                if (is_string($checked)) {
                    $errors[] = "items[{$i}]: {$checked}";
                } elseif (isset($clean[$checked[0]])) {
                    $errors[] = "items[{$i}]: '{$checked[0]}' is listed twice";
                } else {
                    $clean[$checked[0]] = $checked[1];
                }
                if (count($errors) >= 50) {
                    $errors[] = 'and maybe more, fix these first';
                    break;
                }
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            $added = $updated = $unchanged = 0;
            $find = $pdo->prepare('SELECT to_slug FROM redirects WHERE from_slug = ?');
            $put = $pdo->prepare('INSERT OR REPLACE INTO redirects (from_slug, to_slug, created_at) VALUES (?, ?, ?)');
            $now = ag_now();
            foreach ($clean as $from => $to) {
                $find->execute([$from]);
                $old = $find->fetchColumn();
                if ($old === $to) {
                    $unchanged++;
                    continue;
                }
                $old === false ? $added++ : $updated++;
                $put->execute([$from, $to, $now]);
            }
            if ($added + $updated === 0) {
                return ['slug' => Audit::REDIRECTS, 'revision_id' => null, 'changed' => false, 'tags' => [], 'ping' => [], 'added' => 0, 'updated' => 0, 'unchanged' => $unchanged];
            }
            $sample = implode(', ', array_slice(array_map(static fn(string $f, string $t): string => $f . ' -> ' . $t, array_keys($clean), $clean), 0, 3));
            $revisionId = Revisions::mark($pdo, Audit::REDIRECTS, $actor, "Редиректы: добавлено {$added}, изменено {$updated}" . ($sample !== '' ? " ({$sample}" . (count($clean) > 3 ? ', ...' : '') . ')' : ''));
            return ['slug' => Audit::REDIRECTS, 'revision_id' => $revisionId, 'changed' => true, 'tags' => [], 'ping' => [], 'added' => $added, 'updated' => $updated, 'unchanged' => $unchanged];
        });
    }

    /**
     * Removes redirects by their source address, written as in addRedirects() (it is normalized the same way). Also removes
     * the redirect a moved page left at its old address ("/old-slug").
     *
     * @param list<string> $fromList
     * @return array{slug:string,revision_id:?int,changed:bool,removed:int,missing:list<string>}
     */
    public static function removeRedirects(Actor $actor, array $fromList): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $fromList): array {
            if ($fromList === [] || !array_is_list($fromList) || count($fromList) > Redirects::MAX_BATCH) {
                throw new ValidationException(['from must be a list of 1-' . Redirects::MAX_BATCH . ' addresses']);
            }
            $removed = [];
            $missing = [];
            $delete = $pdo->prepare('DELETE FROM redirects WHERE from_slug = ?');
            foreach ($fromList as $from) {
                $key = is_string($from) ? Redirects::normalizeFrom($from) : null;
                if ($key === null) {
                    $missing[] = is_string($from) ? $from : gettype($from);
                    continue;
                }
                $delete->execute([$key]);
                $count = $delete->rowCount();
                if (!str_contains($key, '?')) {
                    $delete->execute([ltrim($key, '/')]);
                    $count += $delete->rowCount();
                }
                if ($count > 0) {
                    $removed[] = $key;
                } else {
                    $missing[] = $from;
                }
            }
            if ($removed === []) {
                return ['slug' => Audit::REDIRECTS, 'revision_id' => null, 'changed' => false, 'tags' => [], 'ping' => [], 'removed' => 0, 'missing' => $missing];
            }
            $revisionId = Revisions::mark($pdo, Audit::REDIRECTS, $actor, 'Редиректы: удалено ' . count($removed) . ' (' . implode(', ', array_slice($removed, 0, 3)) . (count($removed) > 3 ? ', ...' : '') . ')');
            return ['slug' => Audit::REDIRECTS, 'revision_id' => $revisionId, 'changed' => true, 'tags' => [], 'ping' => [], 'removed' => count($removed), 'missing' => $missing];
        });
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    public static function setMenu(Actor $actor, string $name, array $items): array
    {
        return self::run($actor, static function (PDO $pdo) use ($actor, $name, $items): array {
            if (preg_match('/^[a-z0-9_]{1,30}$/', $name) !== 1) {
                throw new ValidationException(['Menu name must match [a-z0-9_]{1,30}']);
            }
            $errors = [];
            $clean = [];
            if (!array_is_list($items) || count($items) > 30) {
                $errors[] = 'items must be a list of at most 30 entries';
            } else {
                foreach ($items as $i => $item) {
                    $title = is_array($item) ? ($item['title'] ?? null) : null;
                    $url = is_array($item) ? ($item['url'] ?? null) : null;
                    if (!is_string($title) || $title === '' || mb_strlen($title) > 60) {
                        $errors[] = "items[{$i}].title must be 1-60 characters";
                    } elseif (!is_string($url) || preg_match('~^(https?://[^\s<>"\'\\\\]+|/(?![/\\\\])[^\s<>"\'\\\\]*|#[^\s<>"\'\\\\]*)$~u', $url) !== 1) {
                        $errors[] = "items[{$i}].url must be http(s), a relative path or #anchor";
                    } else {
                        $clean[] = ['title' => $title, 'url' => $url];
                    }
                }
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            $key = '@menu/' . $name;
            $stmt = $pdo->prepare('SELECT items_json FROM menus WHERE name = ?');
            $stmt->execute([$name]);
            $current = $stmt->fetchColumn();
            $before = $current === false ? [] : ['items' => json_decode((string)$current, true, 512, JSON_THROW_ON_ERROR)];
            $after = ['items' => $clean];

            $revisionId = Revisions::record($pdo, $key, $actor, "Меню {$name}", $before, $after);
            if ($revisionId !== null) {
                $pdo->prepare('INSERT OR REPLACE INTO menus (name, items_json) VALUES (?, ?)')
                    ->execute([$name, json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            return ['slug' => $key, 'revision_id' => $revisionId, 'changed' => $revisionId !== null, 'tags' => ['menu:' . $name], 'ping' => []];
        });
    }

    /**
     * Settings of the site (administrators only): the core's keys and the fields the active theme declared, see SiteSettings.
     * Versioned as the pseudo page "@settings".
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    public static function setSettings(Actor $actor, array $values): array
    {
        Security::requirePermission($actor, 'system.manage');
        return self::run($actor, static function (PDO $pdo) use ($actor, $values): array {
            [$clean, $errors] = SiteSettings::clean($values, Theme::active());
            if ($clean === [] && $errors === []) {
                $errors[] = 'No settings to update';
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            // A setting that was never saved is not part of the recorded state.
            $before = [];
            $known = array_keys(SiteSettings::LIMITS);
            foreach ($pdo->query("SELECT key, value FROM settings WHERE key LIKE 'theme.%' OR key IN ('" . implode("', '", $known) . "') ORDER BY key")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $before[(string)$row['key']] = (string)$row['value'];
            }
            $after = array_replace($before, $clean);
            $revisionId = Revisions::record($pdo, '@settings', $actor, 'Настройки сайта: ' . implode(', ', array_keys($clean)), $before, $after);
            if ($revisionId !== null) {
                $set = $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)');
                foreach ($clean as $key => $value) {
                    $set->execute([$key, $value]);
                }
            }
            return ['slug' => '@settings', 'revision_id' => $revisionId, 'changed' => $revisionId !== null, 'tags' => ['settings'], 'ping' => []];
        });
    }

    /**
     * Role check, freeze check, one IMMEDIATE transaction, then side effects after commit.
     *
     * @param callable(PDO):array<string,mixed> $operation
     * @return array<string,mixed>
     */
    private static function run(Actor $actor, callable $operation): array
    {
        Security::requirePermission($actor, 'content.write');
        if (CircuitBreaker::isFrozen()) {
            $info = CircuitBreaker::frozenInfo();
            throw new FrozenException('Writes are frozen since ' . ($info['since'] ?? '?') . ': ' . ($info['reason'] ?? 'circuit breaker') . '. An administrator must run bin/unfreeze.php.');
        }

        Backup::beforeAgentEdit($actor);
        try {
            $result = Database::write($operation);
        } catch (CircuitBreakerException $e) {
            CircuitBreaker::trip($actor, $e->getMessage());
            throw $e;
        }

        if ($result['changed']) {
            Cache::invalidate($result['tags']);
            EventBus::trigger('content.changed', ['slug' => $result['slug'], 'revision_id' => $result['revision_id'], 'actor' => $actor->name]);
            foreach ($result['ping'] as $address) {
                Seo::queuePing($address);
            }
        }
        unset($result['tags'], $result['ping']);
        return $result;
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return array<string,mixed>
     */
    private static function commit(PDO $pdo, Actor $actor, string $slug, string $description, array $before, array $after, bool $isNew): array
    {
        $session = CircuitBreaker::ensureSession($pdo, $actor);
        $isNew ? CircuitBreaker::guardCreate($pdo, $session) : CircuitBreaker::guardModify($pdo, $session, $slug);

        $revisionId = Revisions::record($pdo, $slug, $actor, $description, $before, $after);
        if ($revisionId === null) {
            return ['slug' => $slug, 'revision_id' => null, 'changed' => false, 'tags' => [], 'ping' => []];
        }
        Pages::save($pdo, $slug, $after, $isNew);

        $tags = array_merge(['page:' . $slug], self::childrenTags($before, $after));
        return [
            'slug' => $slug,
            'revision_id' => $revisionId,
            'changed' => true,
            'tags' => $tags,
            // A page that was in search and is hidden now is news too: without it the engines would keep showing it.
            'ping' => self::inSearch($after) || self::inSearch($before) ? [$slug] : [],
        ];
    }

    /** @param array<string,mixed> $doc */
    private static function inSearch(array $doc): bool
    {
        return (int)($doc['is_published'] ?? 0) === 1 && (int)($doc['is_noindex'] ?? 0) === 0;
    }

    /**
     * Lists of child pages (the child_pages block) show the title, description, picture and date of each child, so a change
     * of a page drops the cached pages that list the children of its parent, the old one and the new one.
     *
     * @param array<string,mixed> ...$docs
     * @return list<string>
     */
    private static function childrenTags(array ...$docs): array
    {
        $tags = [];
        foreach ($docs as $doc) {
            $parent = (string)($doc['parent_slug'] ?? '');
            if ($parent !== '') {
                $tags[] = 'children:' . $parent;
            }
        }
        return array_values(array_unique($tags));
    }

    /** @return array<string,mixed> */
    private static function requireDoc(string $slug): array
    {
        $doc = Pages::doc($slug);
        if ($doc === null) {
            throw new NotFoundException("Page '{$slug}' not found");
        }
        return $doc;
    }

    /** @param array<string,mixed> $doc */
    private static function blockIndex(array $doc, string $blockId): int
    {
        foreach ($doc['blocks'] as $i => $block) {
            if ($block['id'] === $blockId) {
                return $i;
            }
        }
        throw new NotFoundException("Block '{$blockId}' not found");
    }

    /**
     * Sets a value by a path of existing containers. Only the last key may be new (the schema decides
     * whether it is allowed), list indexes must already exist.
     *
     * @param array<string|int,mixed> $data
     * @param list<string> $tokens
     */
    private static function setPath(array &$data, array $tokens, mixed $value): void
    {
        $node = &$data;
        $last = array_pop($tokens);
        foreach ($tokens as $token) {
            $key = is_array($node) && array_is_list($node) && ctype_digit($token) ? (int)$token : $token;
            if (!is_array($node) || !array_key_exists($key, $node) || !is_array($node[$key])) {
                throw new InvalidArgumentException("Path segment '{$token}' does not exist");
            }
            $node = &$node[$key];
        }
        if (is_array($node) && array_is_list($node) && $node !== []) {
            if (!ctype_digit($last) || !array_key_exists((int)$last, $node)) {
                throw new InvalidArgumentException("List index '{$last}' does not exist");
            }
            $last = (int)$last;
        }
        $node[$last] = $value;
    }
}
