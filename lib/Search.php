<?php

namespace KLXM\InfoCenter;

use rex;
use rex_addon;
use rex_article;
use rex_be_controller;
use rex_be_page;
use rex_category;
use rex_clang;
use rex_csrf_token;
use rex_extension;
use rex_extension_point;
use rex_i18n;
use rex_media;
use rex_media_category;
use rex_media_manager;
use rex_sql;
use rex_url;
use rex_user;
use rex_yform_manager_table;
use Throwable;

use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Suche der Befehlspalette (nach dem Vorbild der Quickbar für REDAXO 6).
 *
 * Quellen mit Präfix: a: Struktur, m: Medien, p: Backend-Seiten, y: YForm-Datensätze, u: Benutzer, t: Module/Templates.
 * Ohne Präfix werden alle Quellen durchsucht. Eine Zahl findet die Artikel-ID.
 * Weitere Quellen über den Extension Point INFO_CENTER_SEARCH (Gruppen ergänzen).
 *
 * Alle Ergebnisse berücksichtigen die Rechte des Benutzers.
 *
 * @phpstan-type Item array{title: string, url: string, meta?: string, icon?: string, badge?: string, thumb?: string, newTab?: bool, actions?: list<array{label: string, url: string, icon: string, newTab?: bool}>, score?: int}
 * @phpstan-type Group array{key: string, label: string, items: list<Item>}
 */
final class Search
{
    public const SCOPES = ['a', 'm', 'p', 'y', 'u', 't'];
    private const LIMIT = 8;
    private const LIMIT_SCOPED = 40;

    /** @var list<string> Suchbegriffe, klein geschrieben */
    private array $words;

    /** @var array<string, string> CSRF-Tokens der YForm-Tabellen (vor dem Schließen der Session erzeugt) */
    private array $yformTokens = [];

    public function __construct(
        private readonly rex_user $user,
        private readonly string $term,
        private readonly string $scope = '',
        private readonly int $clang = 0,
    ) {
        $this->words = preg_split('/\s+/u', mb_strtolower(trim($term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Vorbereitungen, die in die Session schreiben (CSRF-Tokens). Danach kann die Session geschlossen werden.
     */
    public function prepare(): void
    {
        if (in_array($this->scope, ['', 'y'], true)) {
            foreach ($this->yformTables() as $table) {
                $this->yformTokens[$table->getTableName()] = rex_csrf_token::factory($table->getCSRFKey())->getValue();
            }
        }
    }

    /**
     * @return list<Group>
     */
    public function run(): array
    {
        $groups = [];
        $sources = [
            'a' => fn () => $this->structure(),
            'p' => fn () => $this->pages(),
            'm' => fn () => $this->media(),
            'y' => fn () => $this->records(),
            't' => fn () => $this->development(),
            'u' => fn () => $this->users(),
        ];
        foreach ($sources as $key => $source) {
            if ('' !== $this->scope && $key !== $this->scope) {
                continue;
            }
            try {
                foreach ($source() as $group) {
                    if ([] !== $group['items']) {
                        $groups[] = $group;
                    }
                }
            } catch (Throwable) {
                // eine fehlerhafte Quelle darf die Suche nicht abbrechen
            }
        }

        $groups = rex_extension::registerPoint(new rex_extension_point('INFO_CENTER_SEARCH', $groups, [
            'user' => $this->user,
            'term' => $this->term,
            'scope' => $this->scope,
        ]));

        return $groups;
    }

    private function isEmpty(): bool
    {
        return [] === $this->words;
    }

    private function isId(): bool
    {
        return 1 === count($this->words) && ctype_digit($this->words[0]);
    }

    private function scoped(): bool
    {
        return '' !== $this->scope;
    }

    private function limit(): int
    {
        return $this->scoped() ? self::LIMIT_SCOPED : self::LIMIT;
    }

    /** Muster für LIKE mit dem längsten Suchbegriff */
    private function like(): string
    {
        $longest = '';
        foreach ($this->words as $word) {
            if (mb_strlen($word) > mb_strlen($longest)) {
                $longest = $word;
            }
        }

        return '%' . addcslashes($longest, '%_\\') . '%';
    }

    /**
     * Relevanz: alle Begriffe müssen vorkommen; Titel zählt am meisten (gleich > beginnt mit > Wortanfang > enthält).
     */
    private function score(?string $title, ?string ...$more): int
    {
        if ($this->isEmpty()) {
            return 1;
        }
        $title = mb_strtolower((string) $title);
        $all = $title . ' ' . mb_strtolower(implode(' ', array_map('strval', $more)));
        $phrase = implode(' ', $this->words);
        $score = 0;
        foreach ($this->words as $word) {
            if (false === mb_strpos($all, $word)) {
                return 0;
            }
            if (str_starts_with($title, $word)) {
                $score += 30;
            } elseif (1 === preg_match('/(^|[\s\-_\/.›>|(])' . preg_quote($word, '/') . '/u', $title)) {
                $score += 20;
            } elseif (false !== mb_strpos($title, $word)) {
                $score += 10;
            } else {
                $score += 2;
            }
        }
        if ($title === $phrase) {
            $score += 100;
        } elseif (str_starts_with($title, $phrase)) {
            $score += 40;
        }

        return $score * 100 + max(0, 99 - mb_strlen($title));
    }

    /**
     * @param list<Item> $items
     * @return Group
     */
    private function group(string $key, string $label, array $items, ?int $limit = null): array
    {
        usort($items, static fn (array $a, array $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));
        $items = array_slice($items, 0, $limit ?? $this->limit());
        foreach ($items as &$item) {
            unset($item['score']);
        }

        return ['key' => $key, 'label' => $label, 'items' => $items];
    }

    /**
     * Relative Adressen des Backend-Controllers in absolute Pfade wandeln (das Script läuft auch im Frontend).
     */
    public static function abs(string $url): string
    {
        if ('' === $url || preg_match('#^(https?:)?//|^/|^[a-z]+:#i', $url)) {
            return $url;
        }
        $backendDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/redaxo/index.php'))), '/');
        $url = preg_replace('#^\./#', '', $url) ?? $url;
        $dir = $backendDir;
        while (str_starts_with($url, '../')) {
            $url = substr($url, 3);
            $dir = rtrim(str_replace('\\', '/', dirname($dir)), '/');
        }

        return $dir . '/' . $url;
    }

    private static function backendPage(string $page, array $params = []): string
    {
        return self::abs(rex_url::backendPage($page, $params, false));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Struktur
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return list<Group>
     */
    private function structure(): array
    {
        $perm = $this->user->getComplexPerm('structure');
        if (!$this->user->isAdmin() && (!$perm->hasStructurePerm())) {
            return [];
        }
        $clangPerm = $this->user->getComplexPerm('clang');
        $clangs = array_values(array_filter(
            rex_clang::getAllIds(),
            fn (int $id) => $this->user->isAdmin() || ($clangPerm->hasPerm($id)),
        ));
        if ([] === $clangs) {
            return [];
        }
        $preferred = in_array($this->clang, $clangs, true) ? $this->clang : $clangs[0];
        $in = implode(',', array_fill(0, count($clangs), '?'));
        $sql = rex_sql::factory();
        $table = rex::getTable('article');

        if ($this->isEmpty()) {
            if ($this->scoped()) {
                $rows = $sql->getArray('SELECT id, clang_id FROM ' . $table . ' WHERE clang_id = ? ORDER BY updatedate DESC LIMIT 40', [$preferred]);
            } else {
                // ohne Eingabe: zuletzt bearbeitet (eigene, mit Recht recent_articles alle)
                $own = !$this->user->isAdmin() && !$this->user->hasPerm('info_center[recent_articles]');
                $rows = $sql->getArray(
                    'SELECT id, clang_id FROM ' . $table . ' WHERE clang_id = ?' . ($own ? ' AND updateuser = ?' : '') . ' ORDER BY updatedate DESC LIMIT 12',
                    $own ? [$preferred, $this->user->getLogin()] : [$preferred],
                );
            }
        } elseif ($this->isId()) {
            $rows = $sql->getArray('SELECT id, clang_id FROM ' . $table . ' WHERE id = ? AND clang_id IN (' . $in . ')', [(int) $this->words[0], ...$clangs]);
        } else {
            $rows = $sql->getArray(
                'SELECT id, clang_id FROM ' . $table . ' WHERE (name LIKE ? OR catname LIKE ?) AND clang_id IN (' . $in . ') ORDER BY updatedate DESC LIMIT 200',
                [$this->like(), $this->like(), ...$clangs],
            );
        }

        $items = [];
        $multi = count($clangs) > 1;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $clangId = (int) $row['clang_id'];
            if (isset($items[$id]) && $clangId !== $preferred) {
                continue;
            }
            $item = $this->articleItem($id, $clangId, $perm, $multi && $clangId !== $preferred);
            if (null !== $item) {
                $items[$id] = $item;
            }
        }

        $label = $this->isEmpty() && !$this->scoped() ? rex_i18n::rawMsg('info_center_js_group_recent_edits') : rex_i18n::rawMsg('info_center_js_group_articles');

        return [$this->group('structure', $label, array_values($items), $this->isEmpty() && !$this->scoped() ? 6 : null)];
    }

    /**
     * @return Item|null
     */
    private function articleItem(int $id, int $clangId, mixed $perm, bool $showClang): ?array
    {
        $article = rex_article::get($id, $clangId);
        if (!$article) {
            return null;
        }
        $isCategory = $article->isStartArticle();
        $categoryId = $isCategory ? $article->getId() : $article->getCategoryId();
        if (!$this->user->isAdmin() && (!$perm->hasCategoryPerm($categoryId))) {
            return null;
        }
        $category = $isCategory ? rex_category::get($id, $clangId) : null;
        $title = $category ? (string) $category->getName() : (string) $article->getName();

        $trail = [];
        foreach ($article->getParentTree() as $parent) {
            if ($parent->getId() !== $article->getId()) {
                $trail[] = (string) $parent->getName();
            }
        }
        $score = $this->isId() ? 100000 : $this->score($title, (string) $article->getName(), implode(' ', $trail));
        if (0 === $score) {
            return null;
        }

        $badges = [];
        if ($showClang) {
            $badges[] = (string) rex_clang::get($clangId)?->getCode();
        }
        if (!$article->isOnline()) {
            $badges[] = rex_i18n::rawMsg('info_center_js_offline');
        }

        return [
            'title' => $title,
            'url' => self::backendPage('content/edit', ['article_id' => $id, 'category_id' => $article->getCategoryId(), 'clang' => $clangId, 'mode' => 'edit']),
            'meta' => ([] !== $trail ? implode(' › ', $trail) : rex_i18n::rawMsg('info_center_js_root')) . ' · ID ' . $id,
            'icon' => $article->isSiteStartArticle() ? 'home' : ($isCategory ? 'folder' : 'article'),
            'badge' => implode(' · ', array_filter($badges)),
            'actions' => [
                ['label' => rex_i18n::rawMsg('info_center_action_structure'), 'url' => self::backendPage('structure', ['category_id' => $categoryId, 'clang' => $clangId]), 'icon' => 'tree'],
                ['label' => rex_i18n::rawMsg('info_center_action_view'), 'url' => self::abs($article->getUrl()), 'icon' => 'eye', 'newTab' => true],
            ],
            'score' => $score,
        ];
    }

    // ---------------------------------------------------------------------------------------------------------
    // Backend-Seiten
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return list<Group>
     */
    private function pages(): array
    {
        if ($this->isEmpty() && !$this->scoped()) {
            return [];
        }
        $items = [];
        foreach (rex_be_controller::getPages() as $page) {
            foreach ($this->walkPage($page, []) as $item) {
                if (!isset($items[$item['url']]) || ($items[$item['url']]['score'] ?? 0) < ($item['score'] ?? 0)) {
                    $items[$item['url']] = $item;
                }
            }
        }

        return [$this->group('pages', rex_i18n::rawMsg('info_center_js_group_pages'), array_values($items))];
    }

    /**
     * @param list<string> $trail
     * @return iterable<Item>
     */
    private function walkPage(rex_be_page $page, array $trail): iterable
    {
        if ($page->isHidden() || $page->isPopup() || in_array($page->getFullKey(), ['login', 'credits', 'content', 'linkmap', 'mediapool/media_popup'], true)
            || !$page->checkPermission($this->user)) {
            return;
        }
        $title = trim(strip_tags((string) $page->getTitle()));
        if ('' === $title) {
            return;
        }
        $score = $this->score($title, implode(' ', $trail), $page->getFullKey());
        if ($score > 0) {
            yield [
                'title' => $title,
                'url' => self::abs((string) $page->getHref()),
                'meta' => [] !== $trail ? implode(' › ', $trail) : rex_i18n::rawMsg('info_center_js_backend'),
                'icon' => 'page',
                'score' => $score + ([] !== $trail ? 0 : 50),
            ];
        }
        foreach ($page->getSubpages() as $sub) {
            yield from $this->walkPage($sub, [...$trail, $title]);
        }
    }

    // ---------------------------------------------------------------------------------------------------------
    // Medien
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return list<Group>
     */
    private function media(): array
    {
        if (!rex_addon::get('mediapool')->isAvailable() || ($this->isEmpty() && !$this->scoped())) {
            return [];
        }
        $perm = $this->user->getComplexPerm('media');
        if (!$this->user->isAdmin() && (!$perm->hasMediaPerm())) {
            return [];
        }
        $canCategory = fn (int $categoryId): bool => $this->user->isAdmin() || ($perm->hasCategoryPerm($categoryId));

        $sql = rex_sql::factory();
        $rows = $this->isEmpty()
            ? $sql->getArray('SELECT filename FROM ' . rex::getTable('media') . ' ORDER BY updatedate DESC LIMIT 60')
            : $sql->getArray(
                'SELECT filename FROM ' . rex::getTable('media') . ' WHERE filename LIKE ? OR title LIKE ? OR originalname LIKE ? ORDER BY updatedate DESC LIMIT 120',
                [$this->like(), $this->like(), $this->like()],
            );

        $items = [];
        foreach ($rows as $row) {
            $media = rex_media::get((string) $row['filename']);
            if (!$media || !$canCategory((int) $media->getCategoryId())) {
                continue;
            }
            $title = '' !== (string) $media->getTitle() ? (string) $media->getTitle() : (string) $media->getFileName();
            $score = $this->score($title, (string) $media->getFileName(), (string) $media->getOriginalFileName());
            if (0 === $score) {
                continue;
            }
            $category = $media->getCategory();
            $item = [
                'title' => $title,
                'url' => self::backendPage('mediapool/media', ['file_id' => $media->getId(), 'rex_file_category' => (int) $media->getCategoryId()]),
                'meta' => ('' !== (string) $media->getTitle() ? $media->getFileName() . ' · ' : '') . ($category ? $category->getName() : rex_i18n::rawMsg('info_center_js_media_root')),
                'icon' => 'image',
                'badge' => (string) $media->getFormattedSize(),
                'actions' => [['label' => rex_i18n::rawMsg('info_center_action_view'), 'url' => self::abs($media->getUrl()), 'icon' => 'eye', 'newTab' => true]],
                'score' => $score,
            ];
            if ($media->isImage() && rex_addon::get('media_manager')->isAvailable()) {
                $item['thumb'] = self::abs(rex_media_manager::getUrl('rex_media_small', $media->getFileName()));
            }
            $items[] = $item;
        }

        // Medienkategorien
        if (!$this->isEmpty()) {
            $rows = $sql->getArray('SELECT id FROM ' . rex::getTable('media_category') . ' WHERE name LIKE ? ORDER BY name LIMIT 30', [$this->like()]);
            foreach ($rows as $row) {
                $category = rex_media_category::get((int) $row['id']);
                if (!$category || !$canCategory($category->getId())) {
                    continue;
                }
                $score = $this->score((string) $category->getName());
                if ($score > 0) {
                    $items[] = [
                        'title' => (string) $category->getName(),
                        'url' => self::backendPage('mediapool/media', ['rex_file_category' => $category->getId()]),
                        'meta' => rex_i18n::rawMsg('info_center_js_media_category'),
                        'icon' => 'folder',
                        'score' => $score + 50,
                    ];
                }
            }
        }

        return [$this->group('media', rex_i18n::rawMsg('info_center_js_group_media'), $items)];
    }

    // ---------------------------------------------------------------------------------------------------------
    // YForm
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Tabellen, die der Benutzer sehen darf (ohne Benutzer- und YCom-Tabellen).
     *
     * @return list<rex_yform_manager_table>
     */
    private function yformTables(): array
    {
        if (!rex_addon::get('yform')->isAvailable() || !class_exists(rex_yform_manager_table::class)) {
            return [];
        }
        $tables = [];
        foreach (rex_yform_manager_table::getAll() as $table) {
            if (!$table->isActive() || self::isProtectedTable($table->getTableName())) {
                continue;
            }
            if ($this->user->isAdmin() || self::yformAccess($table, $this->user, 'VIEW')) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    public static function yformAccess(rex_yform_manager_table $table, rex_user $user, string $attribute): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if (class_exists(\rex_yform_manager_table_authorization::class)) {
            return \rex_yform_manager_table_authorization::onAttribute($attribute, $table, $user);
        }
        $perm = $user->getComplexPerm('yform_manager_table');

        return null !== $perm && method_exists($perm, 'hasPerm') && $perm->hasPerm($table->getTableName());
    }

    /**
     * Tabellen mit Zugangsdaten werden nie durchsucht oder angezeigt.
     */
    public static function isProtectedTable(string $table): bool
    {
        foreach ([rex::getTable('user'), rex::getTable('ycom_'), rex::getTablePrefix() . 'ycom_'] as $prefix) {
            if (str_starts_with($table, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Group>
     */
    private function records(): array
    {
        if ($this->isEmpty() && !$this->scoped()) {
            return [];
        }
        $items = [];
        foreach ($this->yformTables() as $table) {
            $columns = [];
            foreach ($table->getValueFields() as $field) {
                if (in_array($field->getTypeName(), ['text', 'textarea', 'email', 'choice_text'], true)) {
                    $columns[] = $field->getName();
                }
            }
            if ([] === $columns && !$this->isId()) {
                continue;
            }
            $where = [];
            $params = [];
            foreach ($this->words as $word) {
                $any = [];
                foreach ($columns as $column) {
                    $any[] = rex_sql::factory()->escapeIdentifier($column) . ' LIKE ?';
                    $params[] = '%' . addcslashes($word, '%_\\') . '%';
                }
                if ($this->isId()) {
                    $any[] = '`id` = ?';
                    $params[] = (int) $word;
                }
                $where[] = '(' . implode(' OR ', $any) . ')';
            }
            $select = array_map(static fn (string $c) => rex_sql::factory()->escapeIdentifier($c), $columns);
            $rows = rex_sql::factory()->getArray(
                'SELECT `id`' . ([] !== $select ? ', ' . implode(', ', $select) : '') . ' FROM ' . rex_sql::factory()->escapeIdentifier($table->getTableName())
                . ([] !== $where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY `id` DESC LIMIT ' . ($this->isEmpty() ? 3 : 8),
                $params,
            );
            $canEdit = self::yformAccess($table, $this->user, 'EDIT');
            $tableLabel = rex_i18n::translate((string) $table->getName());
            $token = $this->yformTokens[$table->getTableName()] ?? '';
            foreach ($rows as $row) {
                $texts = [];
                foreach ($columns as $column) {
                    if (isset($row[$column]) && is_string($row[$column]) && '' !== trim($row[$column])) {
                        $texts[] = trim(strip_tags($row[$column]));
                    }
                }
                $title = $texts[0] ?? $tableLabel . ' #' . $row['id'];
                $score = $this->isId() ? 100000 : $this->score(mb_strimwidth($title, 0, 120, '…'), implode(' ', $texts));
                if (0 === $score) {
                    continue;
                }
                $items[] = [
                    'title' => mb_strimwidth($title, 0, 90, '…'),
                    'url' => self::backendPage('yform/manager/data_edit', ['table_name' => $table->getTableName(), 'data_id' => (int) $row['id'], 'func' => 'edit', '_csrf_token' => $token]),
                    'meta' => $tableLabel . ' · ID ' . $row['id'],
                    'icon' => 'record',
                    'badge' => $canEdit ? '' : rex_i18n::rawMsg('info_center_js_readonly'),
                    'actions' => [['label' => rex_i18n::rawMsg('info_center_action_open_table'), 'url' => self::backendPage('yform/manager/data_edit', ['table_name' => $table->getTableName(), '_csrf_token' => $token]), 'icon' => 'table']],
                    'score' => $score,
                ];
            }
        }

        return [$this->group('records', rex_i18n::rawMsg('info_center_js_group_records'), $items)];
    }

    // ---------------------------------------------------------------------------------------------------------
    // Module und Templates
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return list<Group>
     */
    private function development(): array
    {
        if ($this->isEmpty() && !$this->scoped()) {
            return [];
        }
        $groups = [];
        $sql = rex_sql::factory();
        if ($this->user->isAdmin() || $this->user->hasPerm('modules[]')) {
            $rows = $this->isEmpty()
                ? $sql->getArray('SELECT id, name, `key` FROM ' . rex::getTable('module') . ' ORDER BY name LIMIT 60')
                : $sql->getArray('SELECT id, name, `key` FROM ' . rex::getTable('module') . ' WHERE name LIKE ? OR `key` LIKE ? OR id = ? LIMIT 60', [$this->like(), $this->like(), $this->isId() ? (int) $this->words[0] : -1]);
            $items = [];
            foreach ($rows as $row) {
                $score = $this->isId() && (int) $row['id'] === (int) $this->words[0] ? 100000 : $this->score((string) $row['name'], (string) $row['key']);
                if ($score > 0) {
                    $items[] = ['title' => (string) $row['name'], 'url' => self::backendPage('modules/modules', ['function' => 'edit', 'module_id' => (int) $row['id']]), 'meta' => 'ID ' . $row['id'] . ($row['key'] ? ' · ' . $row['key'] : ''), 'icon' => 'module', 'score' => $score];
                }
            }
            $groups[] = $this->group('modules', rex_i18n::rawMsg('info_center_js_group_modules'), $items);
        }
        if ($this->user->isAdmin() || $this->user->hasPerm('templates[]')) {
            $rows = $this->isEmpty()
                ? $sql->getArray('SELECT id, name, `key`, active FROM ' . rex::getTable('template') . ' ORDER BY name LIMIT 60')
                : $sql->getArray('SELECT id, name, `key`, active FROM ' . rex::getTable('template') . ' WHERE name LIKE ? OR `key` LIKE ? OR id = ? LIMIT 60', [$this->like(), $this->like(), $this->isId() ? (int) $this->words[0] : -1]);
            $items = [];
            foreach ($rows as $row) {
                $score = $this->isId() && (int) $row['id'] === (int) $this->words[0] ? 100000 : $this->score((string) $row['name'], (string) $row['key']);
                if ($score > 0) {
                    $items[] = ['title' => (string) $row['name'], 'url' => self::backendPage('templates', ['function' => 'edit', 'template_id' => (int) $row['id']]), 'meta' => 'ID ' . $row['id'] . ($row['key'] ? ' · ' . $row['key'] : ''), 'icon' => 'template', 'badge' => $row['active'] ? '' : rex_i18n::rawMsg('info_center_js_inactive'), 'score' => $score];
                }
            }
            $groups[] = $this->group('templates', rex_i18n::rawMsg('info_center_js_group_templates'), $items);
        }

        return $groups;
    }

    // ---------------------------------------------------------------------------------------------------------
    // Benutzer
    // ---------------------------------------------------------------------------------------------------------

    /**
     * @return list<Group>
     */
    private function users(): array
    {
        if (!$this->user->isAdmin() && !$this->user->hasPerm('users[]')) {
            return [];
        }
        if ($this->isEmpty() && !$this->scoped()) {
            return [];
        }
        $where = $this->user->isAdmin() ? '' : ' AND admin = 0';
        $sql = rex_sql::factory();
        $rows = $this->isEmpty()
            ? $sql->getArray('SELECT id, name, login, email, status, admin FROM ' . rex::getTable('user') . ' WHERE 1' . $where . ' ORDER BY lastlogin DESC LIMIT 30')
            : $sql->getArray('SELECT id, name, login, email, status, admin FROM ' . rex::getTable('user') . ' WHERE (name LIKE ? OR login LIKE ? OR email LIKE ?)' . $where . ' LIMIT 60', [$this->like(), $this->like(), $this->like()]);
        $items = [];
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?: $row['login']);
            $score = $this->score($name, (string) $row['login'], (string) $row['email']);
            if (0 === $score) {
                continue;
            }
            $items[] = [
                'title' => $name,
                'url' => self::backendPage('users/users', ['user_id' => (int) $row['id']]),
                'meta' => $row['login'] . ($row['email'] ? ' · ' . $row['email'] : ''),
                'icon' => 'user',
                'badge' => trim(($row['admin'] ? 'Admin ' : '') . ($row['status'] ? '' : rex_i18n::rawMsg('info_center_js_inactive'))),
                'score' => $score,
            ];
        }

        return [$this->group('users', rex_i18n::rawMsg('info_center_js_group_users'), $items)];
    }
}
