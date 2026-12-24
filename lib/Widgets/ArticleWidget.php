<?php

namespace KLXM\InfoCenter\Widgets;

use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Search;
use KLXM\InfoCenter\Ui;
use rex;
use rex_article;
use rex_extension;
use rex_extension_point;
use rex_i18n;
use rex_sql;
use rex_user;

use function count;
use function is_array;
use function is_scalar;

/**
 * Artikel: im Frontend Angaben zur aktuellen Seite, in beiden Bereichen die zuletzt bearbeiteten Artikel.
 *
 * Zusätzliche Angaben zur Seite über den Extension Point INFO_CENTER_ARTICLE_METADATA (Bezeichnung => Text).
 */
class ArticleWidget extends AbstractWidget
{
    protected bool $isolated = true;
    protected string $icon = 'article';

    public function __construct()
    {
        parent::__construct();
        $this->title = rex_i18n::rawMsg('info_center_article_title');
        $this->description = rex_i18n::rawMsg('info_center_article_description');
    }

    public function render(): string
    {
        $user = InfoCenter::user();
        if (!$user) {
            return '';
        }

        $content = '';
        $article = InfoCenter::contextArticle();
        if ($this->isFrontendContext() && $article) {
            $content .= $this->renderCurrent($article, $user);
        }
        $content .= $this->renderRecent($user);

        return '' === $content ? '' : $this->wrapContent($content);
    }

    private function renderCurrent(rex_article $article, rex_user $user): string
    {
        $facts = [
            rex_i18n::rawMsg('info_center_article_name') => (string) $article->getName(),
            'ID' => (string) $article->getId(),
            rex_i18n::rawMsg('info_center_article_status') => rex_i18n::rawMsg($article->isOnline() ? 'info_center_status_online' : 'info_center_status_offline'),
        ];

        $trail = [];
        foreach ($article->getParentTree() as $parent) {
            if ($parent->getId() !== $article->getId()) {
                $trail[] = (string) $parent->getName();
            }
        }
        $facts[rex_i18n::rawMsg('info_center_article_path')] = [] !== $trail ? implode(' › ', $trail) : rex_i18n::rawMsg('info_center_js_root');

        if ($user->isAdmin()) {
            $template = rex_sql::factory()->getArray('SELECT name FROM ' . rex::getTable('template') . ' WHERE id = ?', [(int) $article->getTemplateId()]);
            if (isset($template[0]['name'])) {
                $facts[rex_i18n::rawMsg('info_center_article_template')] = (string) $template[0]['name'];
            }
        }
        $updated = (int) $article->getUpdateDate();
        if ($updated > 0) {
            $facts[rex_i18n::rawMsg('info_center_article_updated')] = date('d.m.Y H:i', $updated) . ' · ' . $article->getUpdateUser();
        }

        /** @var array<string, mixed> $metadata */
        $metadata = [];
        $metadata = rex_extension::registerPoint(new rex_extension_point('INFO_CENTER_ARTICLE_METADATA', $metadata, ['article' => $article]));
        foreach ((array) $metadata as $label => $value) {
            if (is_scalar($value)) {
                $facts[(string) $label] = strip_tags((string) $value);
            }
        }

        return Ui::heading(rex_i18n::rawMsg('info_center_article_current')) . Ui::facts($facts);
    }

    private function renderRecent(rex_user $user): string
    {
        $own = !$user->isAdmin() && !$user->hasPerm('info_center[recent_articles]');
        $articles = rex_sql::factory()->getArray(
            'SELECT id, clang_id, name, status, updateuser, UNIX_TIMESTAMP(updatedate) AS updated FROM ' . rex::getTable('article')
            . ($own ? ' WHERE updateuser = ?' : '') . ' ORDER BY updatedate DESC LIMIT 30',
            $own ? [$user->getLogin()] : [],
        );

        $perm = $user->getComplexPerm('structure');
        $rows = [];
        foreach ($articles as $row) {
            $article = rex_article::get((int) $row['id'], (int) $row['clang_id']);
            if (!$article) {
                continue;
            }
            if (!$user->isAdmin() && (!$perm->hasCategoryPerm($article->getCategoryId()))) {
                continue;
            }
            $online = 1 === (int) $row['status'];
            $meta = date('d.m. H:i', (int) $row['updated']) . ' · ' . $row['updateuser'];
            $rows[] = Ui::row(
                (string) $row['name'],
                InfoCenter::backendUrl(['page' => 'content/edit', 'article_id' => (int) $row['id'], 'category_id' => $article->getCategoryId(), 'clang' => (int) $row['clang_id'], 'mode' => 'edit']),
                $meta,
                $article->isStartArticle() ? 'folder' : 'article',
                $online ? '' : rex_i18n::rawMsg('info_center_status_offline'),
                $online ? 'online' : 'offline',
                Ui::iconLink('eye', rex_i18n::rawMsg('info_center_action_view'), Search::abs($article->getUrl()), true),
            );
            if (count($rows) >= 10) {
                break;
            }
        }

        if ([] === $rows) {
            return '';
        }

        // Die ersten fünf sichtbar, weitere über „Mehr anzeigen“
        $visible = array_slice($rows, 0, 5);
        $more = array_slice($rows, 5);
        $html = Ui::heading(rex_i18n::rawMsg('info_center_recent_articles')) . Ui::list($visible);
        if ([] !== $more) {
            $html .= '<div data-ic-more hidden>' . Ui::list($more) . '</div>'
                . '<button type="button" class="ic-link" data-ic-more-toggle data-less="' . rex_escape(rex_i18n::rawMsg('info_center_articles_show_less')) . '">'
                . rex_escape(rex_i18n::rawMsg('info_center_articles_show_more', '+' . count($more))) . '</button>';
        }

        return $html . Ui::actions([Ui::button(rex_i18n::rawMsg('info_center_structure_overview'), InfoCenter::backendUrl(['page' => 'structure']), 'tree', 'ghost')]);
    }
}
