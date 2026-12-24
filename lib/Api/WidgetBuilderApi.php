<?php

use KLXM\InfoCenter\Search;

/**
 * Widget-Builder (nur Admins): Felder einer Tabelle für die Auswahl im Formular.
 * Der Tabellenname muss eine vorhandene Tabelle sein (keine Benutzer- oder YCom-Tabellen).
 */
class rex_api_info_center_widget_builder extends rex_api_function
{
    protected $published = false;

    public function execute(): never
    {
        rex_response::cleanOutputBuffers();

        $user = rex::getUser();
        if (!$user || !$user->isAdmin()) {
            $this->sendError('Not allowed', rex_response::HTTP_FORBIDDEN);
        }

        if ('get_table_fields' !== rex_request('action', 'string', '')) {
            $this->sendError('Unknown action');
        }

        $tableName = rex_request('table_name', 'string', '');
        if (!in_array($tableName, rex_sql::factory()->getTables(), true) || Search::isProtectedTable($tableName)) {
            $this->sendError('Unknown table');
        }

        $customWidgets = rex_addon::get('info_center')->getConfig('custom_widgets', []);
        $widgetId = rex_request('widget_id', 'string', '');
        $selectedFields = is_array($customWidgets) && isset($customWidgets[$widgetId]['fields']) && is_array($customWidgets[$widgetId]['fields'])
            ? $customWidgets[$widgetId]['fields']
            : [];

        $sql = rex_sql::factory();
        $fields = $sql->getArray('SHOW COLUMNS FROM ' . $sql->escapeIdentifier($tableName));

        $html = '<div class="widget-field-selection"><p class="help-block">' . rex_escape(rex_i18n::rawMsg('info_center_wb_fields_help')) . '</p>';
        foreach ($fields as $field) {
            $name = (string) $field['Field'];
            $isSystem = in_array($name, ['id', 'createdate', 'updatedate', 'createuser', 'updateuser', 'prio'], true);
            $html .= '<div class="checkbox"><label><input type="checkbox" name="fields[]" value="' . rex_escape($name) . '"'
                . (in_array($name, $selectedFields, true) ? ' checked' : '') . '> ' . rex_escape($name)
                . ($isSystem ? ' <small class="text-muted">(System)</small>' : '')
                . ' <small class="text-muted">(' . rex_escape((string) $field['Type']) . ')</small></label></div>';
        }
        $html .= '</div>';

        rex_response::setStatus(rex_response::HTTP_OK);
        rex_response::sendContent($html);
        exit;
    }

    private function sendError(string $message, string $status = rex_response::HTTP_BAD_REQUEST): never
    {
        rex_response::setStatus($status);
        rex_response::sendContent('<div class="alert alert-danger">' . rex_escape($message) . '</div>');
        exit;
    }
}
