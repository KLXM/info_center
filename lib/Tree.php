<?php

namespace KLXM\InfoCenter;

use rex_addon;
use rex_article;
use rex_category;
use rex_clang;
use rex_i18n;
use rex_user;
use rex_yrewrite;

use function count;
use function in_array;

/**
 * Strukturbaum des Info Centers: Kategorien und Artikel einer Ebene, nur mit Struktur-Rechten.
 *
 * @phpstan-type Node array{type: string, id: int, name: string, online: bool, children: bool, edit: string, view: string, structure: string, domain?: string, home?: bool}
 */
final class Tree
{
    private int $clang;

    /** Mountpoint der gewählten YRewrite-Domain (0 = alle Domains). */
    private int $mount = 0;

    public function __construct(private readonly rex_user $user, int $clang, int $domain = 0)
    {
        $this->clang = rex_clang::exists($clang) ? $clang : rex_clang::getStartId();
        if ($domain > 0) {
            foreach (self::domainList() as $item) {
                if ($item['id'] === $domain && $this->canSee($item['mount'])) {
                    $this->mount = $item['mount'];
                }
            }
        }
    }

    /**
     * YRewrite-Domains mit eigenem Mountpoint, die der Benutzer sehen darf (für den Domain-Filter).
     *
     * @return list<array{id: int, name: string, mount: int}>
     */
    public function domains(): array
    {
        return array_values(array_filter(self::domainList(), fn (array $item): bool => $this->canSee($item['mount'])));
    }

    /**
     * Domain eines Artikels: die Domain mit dem tiefsten Mountpoint auf seinem Pfad (0 = keine).
     */
    public static function domainOf(rex_article $article): int
    {
        $domains = self::domainList();
        if ([] === $domains) {
            return 0;
        }
        $ids = array_map('intval', array_filter(explode('|', (string) $article->getPath())));
        $ids[] = $article->getId();
        foreach (array_reverse($ids) as $id) {
            foreach ($domains as $item) {
                if ($item['mount'] === $id) {
                    return $item['id'];
                }
            }
        }

        return 0;
    }

    /**
     * @return list<array{id: int, name: string, mount: int}>
     */
    private static function domainList(): array
    {
        if (!rex_addon::get('yrewrite')->isAvailable()) {
            return [];
        }
        $list = [];
        foreach (rex_yrewrite::getDomains() as $domain) {
            $mount = (int) $domain->getMountId();
            if ($mount > 0 && rex_category::get($mount)) {
                $list[] = ['id' => (int) $domain->getId(), 'name' => (string) $domain->getName(), 'mount' => $mount];
            }
        }

        return $list;
    }

    /**
     * @return list<Node>
     */
    public function children(int $categoryId): array
    {
        $perm = $this->user->getComplexPerm('structure');
        $items = [];

        if (0 === $categoryId && $this->mount > 0) {
            // Domain gewählt: nur ihr Mountpoint als oberste Ebene
            $category = rex_category::get($this->mount, $this->clang);

            return $category ? [$this->categoryNode($category)] : [];
        }
        if (0 === $categoryId) {
            $categories = $this->rootCategories();
            $articles = $this->user->isAdmin() || ($perm->hasCategoryPerm(0)) ? rex_article::getRootArticles(false, $this->clang) : [];
        } else {
            if (!$this->canSee($categoryId)) {
                return [];
            }
            $category = rex_category::get($categoryId, $this->clang);
            if (!$category) {
                return [];
            }
            $categories = $category->getChildren(false);
            $articles = $category->getArticles(false);
        }

        foreach ($categories as $category) {
            if ($this->canSee($category->getId())) {
                $items[] = $this->categoryNode($category);
            }
        }
        foreach ($articles as $article) {
            if (!$article->isStartArticle()) {
                $items[] = $this->articleNode($article);
            }
        }

        return $items;
    }

    /**
     * Kategorie-IDs von der obersten Ebene bis zur Kategorie eines Artikels (zum Aufklappen).
     *
     * @return list<int>
     */
    public function path(int $articleId): array
    {
        $article = rex_article::get($articleId, $this->clang);
        if (!$article) {
            return [];
        }
        $ids = array_map('intval', array_values(array_filter(explode('|', (string) $article->getPath()))));
        if ($article->isStartArticle()) {
            $ids[] = $article->getId();
        }

        return array_values(array_filter($ids, $this->canSee(...)));
    }

    /**
     * Suche im Baum (Name enthält Begriff), höchstens 50 Treffer.
     *
     * @return list<Node>
     */
    public function filter(string $term): array
    {
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $where = 'clang_id = ? AND (name LIKE ? OR catname LIKE ?)';
        $params = [$this->clang, $like, $like];
        if ($this->mount > 0) {
            // nur innerhalb der gewählten Domain suchen
            $where .= ' AND (id = ? OR path LIKE ?)';
            $params[] = $this->mount;
            $params[] = '%|' . $this->mount . '|%';
        }
        $sql = \rex_sql::factory();
        $rows = $sql->getArray('SELECT id FROM ' . \rex::getTable('article') . ' WHERE ' . $where . ' ORDER BY priority LIMIT 100', $params);
        $items = [];
        foreach ($rows as $row) {
            $article = rex_article::get((int) $row['id'], $this->clang);
            if (!$article) {
                continue;
            }
            if ($article->isStartArticle()) {
                $category = rex_category::get($article->getId(), $this->clang);
                if ($category && $this->canSee($category->getId())) {
                    $node = $this->categoryNode($category);
                    $node['path'] = $this->trail($article);
                    $items[] = $node;
                }
            } elseif ($this->canSee($article->getCategoryId())) {
                $node = $this->articleNode($article);
                $node['path'] = $this->trail($article);
                $items[] = $node;
            }
            if (count($items) >= 50) {
                break;
            }
        }

        return $items;
    }

    /**
     * @return list<rex_category>
     */
    private function rootCategories(): array
    {
        if ($this->user->isAdmin()) {
            return rex_category::getRootCategories(false, $this->clang);
        }
        $perm = $this->user->getComplexPerm('structure');
        if ($perm->hasMountPoints()) {
            $categories = [];
            foreach ($perm->getMountpoints() as $id) {
                $category = rex_category::get((int) $id, $this->clang);
                if ($category) {
                    $categories[] = $category;
                }
            }
            return $categories;
        }

        return $perm->hasCategoryPerm(0) ? rex_category::getRootCategories(false, $this->clang) : [];
    }

    private function canSee(int $categoryId): bool
    {
        if ($this->user->isAdmin()) {
            return true;
        }
        $perm = $this->user->getComplexPerm('structure');
        if ($perm->hasCategoryPerm($categoryId)) {
            return true;
        }
        // Elternkategorien eines Mountpoints anzeigen, damit der Weg dorthin sichtbar bleibt
        foreach ($perm->getMountpoints() as $mount) {
            $mountCategory = rex_category::get((int) $mount, $this->clang);
            if ($mountCategory && in_array($categoryId, array_map('intval', explode('|', trim((string) $mountCategory->getPath(), '|'))), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Node
     */
    private function categoryNode(rex_category $category): array
    {
        $id = $category->getId();
        $node = [
            'type' => 'category',
            'id' => $id,
            'name' => (string) $category->getName(),
            'online' => $category->isOnline(),
            'children' => [] !== $category->getChildren(false) || [] !== $category->getArticles(false),
            'edit' => Search::abs(\rex_url::backendPage('content/edit', ['article_id' => $id, 'category_id' => $id, 'clang' => $this->clang, 'mode' => 'edit'], false)),
            'view' => Search::abs((string) $category->getUrl()),
            'structure' => Search::abs(\rex_url::backendPage('structure', ['category_id' => $id, 'clang' => $this->clang], false)),
        ];
        if (0 === (int) $category->getParentId() && rex_addon::get('yrewrite')->isAvailable()) {
            $domain = rex_yrewrite::getDomainByArticleId($id, $this->clang);
            if ($domain && $domain->getMountId() === $id) {
                $node['domain'] = (string) $domain->getName();
            }
        }

        return $node;
    }

    /**
     * @return Node
     */
    private function articleNode(rex_article $article): array
    {
        $id = $article->getId();

        return [
            'type' => 'article',
            'id' => $id,
            'name' => (string) $article->getName(),
            'online' => $article->isOnline(),
            'children' => false,
            'home' => $article->isSiteStartArticle(),
            'edit' => Search::abs(\rex_url::backendPage('content/edit', ['article_id' => $id, 'category_id' => $article->getCategoryId(), 'clang' => $this->clang, 'mode' => 'edit'], false)),
            'view' => Search::abs((string) $article->getUrl()),
            'structure' => Search::abs(\rex_url::backendPage('structure', ['category_id' => $article->getCategoryId(), 'clang' => $this->clang], false)),
        ];
    }

    private function trail(rex_article $article): string
    {
        $names = [];
        foreach ($article->getParentTree() as $parent) {
            if ($parent->getId() !== $article->getId()) {
                $names[] = (string) $parent->getName();
            }
        }

        return [] !== $names ? implode(' › ', $names) : rex_i18n::rawMsg('info_center_js_root');
    }
}
