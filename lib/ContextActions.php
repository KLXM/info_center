<?php

namespace KLXM\InfoCenter;

use rex;
use rex_addon;
use rex_article;
use rex_be_controller;
use rex_extension;
use rex_extension_point;
use rex_i18n;
use rex_user;
use rex_yform_manager_table;
use rex_yform_manager_table_authorization;
use Throwable;

use function is_array;

/**
 * Aktionen für die aktuelle Seite, ganz vorn in der Symbolleiste des Info Centers:
 * Frontend – „Datensatz bearbeiten“ (Seiten des AddOns url) bzw. „Artikel bearbeiten“,
 * Backend – „Im Frontend ansehen“ für den Artikel oder Datensatz, der gerade bearbeitet wird.
 *
 * Erweiterbar über den Extension Point INFO_CENTER_CONTEXT_ACTIONS (Liste von Aktionen, Parameter user, article).
 *
 * @phpstan-type Action array{id: string, label: string, url: string, icon: string, primary: bool, newTab: bool, hint?: string}
 */
final class ContextActions
{
    /**
     * Was gerade angezeigt wird: Titel, Art und Status (für die Kopfzeile).
     *
     * @var array{type: string, title: string, meta: string, online: ?bool}
     */
    private array $subject = ['type' => '', 'title' => '', 'meta' => '', 'online' => null];

    /** @var list<Action> */
    private array $actions = [];

    public function __construct(private readonly rex_user $user)
    {
        try {
            if (InfoCenter::isFrontendContext()) {
                $this->frontend();
            } else {
                $this->backend();
            }
        } catch (Throwable $e) {
            // Kontext ist eine Zugabe – Fehler dürfen die Seite nicht stören
            $this->actions = [];
        }

        $actions = rex_extension::registerPoint(new rex_extension_point('INFO_CENTER_CONTEXT_ACTIONS', $this->actions, [
            'user' => $user,
            'article' => InfoCenter::contextArticle(),
            'frontend' => InfoCenter::isFrontendContext(),
        ]));
        $this->actions = array_values(array_filter($actions, self::isValid(...)));
    }

    /**
     * @return list<Action>
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    /**
     * @return array{type: string, title: string, meta: string, online: ?bool}
     */
    public function getSubject(): array
    {
        return $this->subject;
    }

    private function frontend(): void
    {
        $record = self::currentRecord();
        $article = InfoCenter::contextArticle();

        if (null !== $record) {
            $this->subject = ['type' => 'record', 'title' => $record['label'], 'meta' => trim($record['tableLabel']) . ' · ID ' . $record['id'], 'online' => null];
            if (null !== $record['editUrl'] && $this->canEditTable($record['table'])) {
                $this->add('record', rex_i18n::rawMsg('info_center_action_edit_record'), $record['editUrl'], 'record', true);
            }
        } elseif ($article) {
            $this->subject = [
                'type' => 'article',
                'title' => (string) $article->getName(),
                'meta' => 'ID ' . $article->getId() . ($article->getCategory() ? ' · ' . $article->getCategory()->getName() : ''),
                'online' => $article->isOnline(),
            ];
        }

        if ($article && $this->canEditArticle($article)) {
            $this->add(
                'article',
                rex_i18n::rawMsg('info_center_action_edit_article'),
                InfoCenter::backendUrl(['page' => 'content/edit', 'article_id' => $article->getId(), 'category_id' => $article->getCategoryId(), 'clang' => $article->getClangId(), 'mode' => 'edit']),
                'edit',
                null === $record,
            );
            if (rex_addon::get('metainfo')->isAvailable()) {
                $this->add('metainfo', rex_i18n::rawMsg('info_center_action_metainfo'), InfoCenter::backendUrl(['page' => 'content/edit', 'article_id' => $article->getId(), 'category_id' => $article->getCategoryId(), 'clang' => $article->getClangId(), 'mode' => 'edit', 'ic_focus' => 'metainfo']), 'info', false);
            }
            $this->add('structure', rex_i18n::rawMsg('info_center_action_structure'), InfoCenter::backendUrl(['page' => 'structure', 'category_id' => $article->getCategoryId(), 'clang' => $article->getClangId()]), 'tree', false);
        }

        if (null !== $record) {
            $this->add('table', rex_i18n::rawMsg('info_center_action_open_table'), $record['tableUrl'], 'table', false);
        }
    }

    private function backend(): void
    {
        $page = (string) rex_be_controller::getCurrentPage();
        $article = InfoCenter::contextArticle();

        if ($article && (str_starts_with($page, 'content/') || 'structure' === $page) && (int) rex_request('article_id', 'int', rex_request('category_id', 'int', 0)) > 0) {
            $this->subject = [
                'type' => 'article',
                'title' => (string) $article->getName(),
                'meta' => 'ID ' . $article->getId(),
                'online' => $article->isOnline(),
            ];
            // Auf der Strukturseite keine Aktionen: dort wird navigiert, der Baum bietet „Ansehen“ je Eintrag
            if (str_starts_with($page, 'content/')) {
                $this->add('view', rex_i18n::rawMsg('info_center_action_view'), $article->getUrl(), 'eye', true, true);
                $this->add('structure', rex_i18n::rawMsg('info_center_action_structure'), InfoCenter::backendUrl(['page' => 'structure', 'category_id' => $article->getCategoryId(), 'clang' => $article->getClangId()]), 'tree', false);
            }
            return;
        }

        // YForm-Datensatz mit Frontend-Adresse (AddOn url)
        if (str_starts_with($page, 'yform/manager/data_edit') && 'edit' === rex_request('func', 'string')) {
            $table = rex_request('table_name', 'string');
            $id = rex_request('data_id', 'int');
            $url = '' !== $table && $id > 0 ? self::recordFrontendUrl($table, $id) : null;
            if (null !== $url) {
                $this->subject = ['type' => 'record', 'title' => $table, 'meta' => 'ID ' . $id, 'online' => null];
                $this->add('view', rex_i18n::rawMsg('info_center_action_view'), $url, 'eye', true, true);
            }
        }
    }

    private function add(string $id, string $label, string $url, string $icon, bool $primary, bool $newTab = false): void
    {
        $this->actions[] = ['id' => $id, 'label' => $label, 'url' => $url, 'icon' => $icon, 'primary' => $primary, 'newTab' => $newTab];
    }

    private function canEditArticle(rex_article $article): bool
    {
        if ($this->user->isAdmin()) {
            return true;
        }
        $perm = $this->user->getComplexPerm('structure');

        return $perm->hasCategoryPerm($article->getCategoryId());
    }

    private function canEditTable(string $tableName): bool
    {
        if ($this->user->isAdmin()) {
            return true;
        }
        if (!class_exists(rex_yform_manager_table::class)) {
            return false;
        }
        $table = rex_yform_manager_table::get($tableName);
        if (!$table) {
            return false;
        }
        if (class_exists(rex_yform_manager_table_authorization::class)) {
            return rex_yform_manager_table_authorization::onAttribute('EDIT', $table, $this->user);
        }
        $perm = $this->user->getComplexPerm('yform_manager_table_edit') ?? $this->user->getComplexPerm('yform_manager_table');

        return null !== $perm && method_exists($perm, 'hasPerm') && $perm->hasPerm($tableName);
    }

    /**
     * Datensatz der aktuellen Frontend-Adresse (AddOn url).
     *
     * @return array{table: string, tableLabel: string, id: int, label: string, editUrl: ?string, tableUrl: string}|null
     */
    public static function currentRecord(): ?array
    {
        static $record = false;
        if (false !== $record) {
            return $record;
        }
        $record = null;

        if (!rex::isFrontend() || !rex_addon::get('url')->isAvailable() || !class_exists(\Url\Url::class)) {
            return null;
        }

        try {
            $manager = \Url\Url::resolveCurrent();
            $profile = $manager?->getProfile();
            if (!$manager || !$profile) {
                return null;
            }
            $tableName = (string) $profile->getTableName();
            if ('' === $tableName || rex::getTable('article') === $tableName) {
                return null;
            }
            $id = (int) $manager->getDatasetId();

            $yformTable = class_exists(rex_yform_manager_table::class) ? rex_yform_manager_table::get($tableName) : null;
            $tableLabel = trim($yformTable ? rex_i18n::translate((string) $yformTable->getName()) : $tableName);

            $label = '';
            $dataset = $manager->getDataset();
            if (is_object($dataset) && method_exists($dataset, 'getData')) {
                foreach ((array) $dataset->getData() as $key => $value) {
                    if ('id' !== $key && is_string($value) && '' !== trim(strip_tags($value)) && mb_strlen($value) < 200) {
                        $label = trim(strip_tags($value));
                        break;
                    }
                }
            }

            $editUrl = null;
            $tableUrl = InfoCenter::backendUrl(['page' => 'yform/manager/data_edit', 'table_name' => $tableName]);
            if ($yformTable) {
                $token = InfoCenter::backendToken($yformTable->getCSRFKey());
                $editUrl = InfoCenter::backendUrl(['page' => 'yform/manager/data_edit', 'table_name' => $tableName, 'data_id' => $id, 'func' => 'edit', '_csrf_token' => $token]);
                $tableUrl = InfoCenter::backendUrl(['page' => 'yform/manager/data_edit', 'table_name' => $tableName, '_csrf_token' => $token]);
            }

            return $record = [
                'table' => $tableName,
                'tableLabel' => $tableLabel,
                'id' => $id,
                'label' => '' !== $label ? mb_strimwidth($label, 0, 80, '…') : $tableLabel . ' #' . $id,
                'editUrl' => $id > 0 ? $editUrl : null,
                'tableUrl' => $tableUrl,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Frontend-Adresse eines Datensatzes über ein Profil des AddOns url.
     */
    private static function recordFrontendUrl(string $table, int $id): ?string
    {
        if (!rex_addon::get('url')->isAvailable() || !class_exists(\Url\Profile::class)) {
            return null;
        }
        try {
            $profiles = \Url\Profile::getByTableName($table);
            $profile = reset($profiles);
            if (!$profile) {
                return null;
            }
            $url = rex_getUrl('', '', [$profile->getNamespace() => $id]);

            return '' !== $url ? $url : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param mixed $action
     */
    private static function isValid($action): bool
    {
        return is_array($action) && isset($action['label'], $action['url']) && is_string($action['label']) && is_string($action['url'])
            && !preg_match('/^\s*javascript:/i', $action['url']);
    }

    /**
     * Aktion für das JSON des Scripts (fehlende Schlüssel ergänzen).
     *
     * @param array<string, mixed> $action
     * @return Action
     */
    public static function normalize(array $action): array
    {
        return [
            'id' => (string) ($action['id'] ?? md5((string) $action['url'])),
            'label' => (string) $action['label'],
            'url' => (string) $action['url'],
            'icon' => Icon::has((string) ($action['icon'] ?? '')) ? (string) $action['icon'] : 'chevron-right',
            'primary' => (bool) ($action['primary'] ?? false),
            'newTab' => (bool) ($action['newTab'] ?? false),
        ];
    }
}
