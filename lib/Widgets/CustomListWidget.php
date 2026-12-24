<?php

namespace KLXM\InfoCenter\Widgets;

use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Search;
use KLXM\InfoCenter\Ui;
use rex_addon;
use rex_i18n;
use rex_sql;
use rex_user;
use rex_yform_manager_table;
use rex_yrewrite;
use Throwable;

use function in_array;
use function is_array;
use function is_scalar;

/**
 * Eigene Liste aus dem Widget-Builder: Datensätze einer Tabelle.
 *
 * Sichtbar nur für Admins und – bei YForm-Tabellen – für Benutzer mit Leserecht auf die Tabelle.
 * Benutzer- und YCom-Tabellen sind ausgeschlossen. Filter und Sortierung legt ein Admin fest.
 */
class CustomListWidget extends AbstractWidget
{
    protected bool $isolated = true;
    protected bool $supportsLazyLoading = true;
    protected string $icon = 'list';

    /** @var array<string, mixed> */
    protected array $customConfig;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(string $customId, array $config)
    {
        $this->id = 'custom_' . $customId;
        parent::__construct();
        $this->customConfig = $config;
        $this->title = (string) ($config['name'] ?? 'Liste');
        $this->description = rex_i18n::rawMsg('info_center_custom_description', (string) ($config['table_name'] ?? ''));
    }

    public function getPriority(): float
    {
        return (float) ($this->customConfig['priority'] ?? 50);
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->customConfig['enabled'] ?? false) && $this->canView(InfoCenter::user());
    }

    private function table(): string
    {
        return (string) ($this->customConfig['table_name'] ?? '');
    }

    private function yformTable(): ?rex_yform_manager_table
    {
        if (!rex_addon::get('yform')->isAvailable() || !class_exists(rex_yform_manager_table::class)) {
            return null;
        }

        return rex_yform_manager_table::get($this->table());
    }

    private function canView(?rex_user $user): bool
    {
        if (!$user || '' === $this->table() || Search::isProtectedTable($this->table())) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        $table = $this->yformTable();

        return null !== $table && Search::yformAccess($table, $user, 'VIEW');
    }

    public function render(): string
    {
        $user = InfoCenter::user();
        if (!$this->canView($user)) {
            return '';
        }

        try {
            $rows = $this->fetch();
        } catch (Throwable $e) {
            return $this->wrapContent(Ui::notice(rex_i18n::rawMsg('info_center_custom_error') . ($user?->isAdmin() ? ' ' . $e->getMessage() : ''), 'danger'));
        }

        if ([] === $rows) {
            return $this->wrapContent(Ui::empty(rex_i18n::rawMsg('info_center_custom_empty')));
        }

        $items = [];
        foreach ($rows as $row) {
            [$title, $meta] = $this->texts($row);
            $date = $row['updatedate'] ?? $row['createdate'] ?? $row['date'] ?? null;
            $time = is_numeric($date) ? (int) $date : (is_string($date) ? strtotime($date) : false);
            $items[] = Ui::row(
                $title,
                $this->link($row, $user),
                trim($meta . ($time ? ' · ' . date('d.m. H:i', $time) : ''), ' ·'),
                'record',
            );
        }

        $content = Ui::list($items);
        $table = $this->yformTable();
        if ($table && $user && Search::yformAccess($table, $user, 'VIEW')) {
            $content .= Ui::actions([Ui::button(
                rex_i18n::rawMsg('info_center_action_open_table'),
                InfoCenter::backendUrl(['page' => 'yform/manager/data_edit', 'table_name' => $this->table(), '_csrf_token' => InfoCenter::backendToken($table->getCSRFKey())]),
                'table',
                'ghost',
            )]);
        }

        return $this->wrapContent($content);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetch(): array
    {
        $sql = rex_sql::factory();
        $table = $this->table();
        if (!in_array($table, $sql->getTables(), true)) {
            throw new \RuntimeException(rex_i18n::rawMsg('info_center_custom_table_missing', $table));
        }
        $columns = array_column($sql->getArray('SHOW COLUMNS FROM ' . $sql->escapeIdentifier($table)), 'Field');

        $fields = array_values(array_intersect(array_map('strval', (array) ($this->customConfig['fields'] ?? [])), $columns));
        if (in_array('id', $columns, true) && !in_array('id', $fields, true)) {
            array_unshift($fields, 'id');
        }
        foreach (['updatedate', 'createdate'] as $dateColumn) {
            if (in_array($dateColumn, $columns, true) && !in_array($dateColumn, $fields, true)) {
                $fields[] = $dateColumn;
            }
        }
        $select = [] === $fields || 1 === count($fields) ? '*' : implode(', ', array_map($sql->escapeIdentifier(...), $fields));

        $where = '';
        $filter = trim((string) ($this->customConfig['filter'] ?? ''));
        if ('' !== $filter) {
            $filter = self::placeholders($filter);
            if (!self::isSafeExpression($filter)) {
                throw new \RuntimeException(rex_i18n::rawMsg('info_center_custom_invalid_filter'));
            }
            $where = ' WHERE ' . $filter;
        }

        $order = trim((string) ($this->customConfig['orderby'] ?? ''));
        if ('' === $order || !preg_match('/^`?[A-Za-z0-9_]+`?(\s+(ASC|DESC))?(\s*,\s*`?[A-Za-z0-9_]+`?(\s+(ASC|DESC))?)*$/i', $order)) {
            $order = in_array('id', $columns, true) ? '`id` DESC' : '';
        }

        $limit = min(50, max(1, (int) ($this->customConfig['limit'] ?? 5)));

        /** @var list<array<string, mixed>> */
        return $sql->getArray('SELECT ' . $select . ' FROM ' . $sql->escapeIdentifier($table) . $where . ('' !== $order ? ' ORDER BY ' . $order : '') . ' LIMIT ' . $limit);
    }

    /**
     * Filter des Admins: keine Unterabfragen, Kommentare, mehrere Anweisungen oder Datei-/Zeitfunktionen.
     */
    public static function isSafeExpression(string $sql): bool
    {
        if (preg_match('/;|--|#|\/\*/', $sql)) {
            return false;
        }

        return !preg_match('/\b(SELECT|UNION|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|REPLACE|GRANT|INTO|OUTFILE|DUMPFILE|LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|INFORMATION_SCHEMA|EXECUTE|HANDLER|CALL)\b/i', $sql);
    }

    private static function placeholders(string $filter): string
    {
        $date = static fn (string $modify): string => "'" . date('Y-m-d', (int) strtotime($modify)) . "'";

        return strtr($filter, [
            '{NOW}' => "'" . date('Y-m-d H:i:s') . "'",
            '{CURRENT_DATE}' => "'" . date('Y-m-d') . "'",
            '{CURRENT_TIME}' => "'" . date('H:i:s') . "'",
            '{TODAY}' => "'" . date('Y-m-d') . "'",
            '{YESTERDAY}' => $date('-1 day'),
            '{TOMORROW}' => $date('+1 day'),
            '{WEEK_START}' => $date('monday this week'),
            '{WEEK_END}' => $date('sunday this week'),
            '{MONTH_START}' => "'" . date('Y-m-01') . "'",
            '{MONTH_END}' => "'" . date('Y-m-t') . "'",
            '{YEAR_START}' => "'" . date('Y-01-01') . "'",
            '{YEAR_END}' => "'" . date('Y-12-31') . "'",
            '{7_DAYS_AGO}' => $date('-7 days'),
            '{30_DAYS_AGO}' => $date('-30 days'),
            '{1_YEAR_AGO}' => $date('-1 year'),
            '{NOW_TIMESTAMP}' => (string) time(),
            '{TODAY_TIMESTAMP}' => (string) strtotime('today'),
            '{YESTERDAY_TIMESTAMP}' => (string) strtotime('yesterday'),
            '{TOMORROW_TIMESTAMP}' => (string) strtotime('tomorrow'),
        ]);
    }

    /**
     * Titel und Zusatzzeile aus den gewählten Feldern.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string}
     */
    private function texts(array $row): array
    {
        $selected = array_map('strval', (array) ($this->customConfig['fields'] ?? []));
        $candidates = [] !== $selected ? $selected : ['name', 'title', 'subject', 'email'];
        $values = [];
        foreach ($candidates as $field) {
            if (isset($row[$field]) && is_scalar($row[$field]) && '' !== trim(strip_tags((string) $row[$field])) && !in_array($field, ['createdate', 'updatedate'], true)) {
                $values[] = mb_strimwidth(trim(strip_tags((string) $row[$field])), 0, 80, '…');
            }
        }
        if ([] === $values) {
            $values[] = '#' . ($row['id'] ?? '?');
        }

        $title = (string) array_shift($values);
        $meta = [] !== $values ? implode(' · ', $values) : (isset($row['id']) ? 'ID ' . (int) $row['id'] : '');

        return [$title, mb_strimwidth($meta, 0, 90, '…')];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function link(array $row, ?rex_user $user): ?string
    {
        $id = (int) ($row['id'] ?? 0);
        $type = (string) ($this->customConfig['link_type'] ?? 'yform');

        try {
            switch ($type) {
                case 'yform':
                    $table = $this->yformTable();
                    if (!$table || !$user || $id <= 0 || !Search::yformAccess($table, $user, 'EDIT')) {
                        return null;
                    }
                    return InfoCenter::backendUrl(['page' => 'yform/manager/data_edit', 'table_name' => $this->table(), 'data_id' => $id, 'func' => 'edit', '_csrf_token' => InfoCenter::backendToken($table->getCSRFKey())]);

                case 'custom':
                    $url = (string) ($this->customConfig['link_target'] ?? '');
                    foreach ($row as $field => $value) {
                        $url = str_replace('{' . $field . '}', rawurlencode(is_scalar($value) ? (string) $value : ''), $url);
                    }
                    return '' === $url || preg_match('/^\s*(javascript|data|vbscript):/i', $url) ? null : $url;

                case 'url_addon':
                    if ($id <= 0 || !rex_addon::get('url')->isAvailable() || !class_exists(\Url\Profile::class)) {
                        return null;
                    }
                    $profiles = \Url\Profile::getByTableName($this->table());
                    $profile = reset($profiles);
                    return $profile ? Search::abs(rex_getUrl('', '', [$profile->getNamespace() => $id])) : null;

                case 'yrewrite':
                    if ($id <= 0 || !rex_addon::get('yrewrite')->isAvailable()) {
                        return null;
                    }
                    return rex_yrewrite::getFullUrlByArticleId((int) rex_addon::get('info_center')->getConfig('yrewrite_article_id', 1), '', ['id' => $id]);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
