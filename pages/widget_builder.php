<?php

namespace KLXM\InfoCenter;

use rex;
use rex_addon;
use rex_fragment;
use rex_url;
use rex_view;
use rex_yform_manager_table;
use rex_exception;
use rex_sql;
use Exception;

// Nur für Admins zugänglich
if (!rex::getUser()->isAdmin()) {
    throw new rex_exception('Keine Berechtigung für Widget Builder');
}

$package = rex_addon::get('info_center');
$content = '';
$buttons = '';
$formElements = [];
$n = [];

// Aktuelle Aktion ermitteln
$func = rex_request('func', 'string', '');
$widgetId = rex_request('widget_id', 'string', '');

// Widget-Konfigurationen laden
$customWidgets = $package->getConfig('custom_widgets', []);
$csrf = \rex_csrf_token::factory('info_center_widget_builder');

// Ändernde Aktionen nur per POST mit gültigem Token
if (in_array($func, ['clone', 'delete', 'save'], true) && ('post' !== rex_request_method() || !$csrf->isValid())) {
    echo rex_view::error(\rex_i18n::msg('csrf_token_invalid'));
    $func = '';
}
if ('' !== $widgetId && !isset($customWidgets[$widgetId])) {
    $widgetId = '';
}

switch ($func) {
    case 'add':
    case 'edit':
        echo renderWidgetForm($package, $func, $widgetId, $customWidgets);
        break;
    
    case 'clone':
        if ($widgetId && isset($customWidgets[$widgetId])) {
            $originalWidget = $customWidgets[$widgetId];
            $newWidgetId = 'custom_' . uniqid();
            $clonedWidget = $originalWidget;
            $clonedWidget['name'] = $originalWidget['name'] . ' (Kopie)';
            $clonedWidget['created'] = date('Y-m-d H:i:s');
            $clonedWidget['updated'] = date('Y-m-d H:i:s');
            
            $customWidgets[$newWidgetId] = $clonedWidget;
            $package->setConfig('custom_widgets', $customWidgets);
            echo rex_view::success($package->i18n('info_center_widget_cloned'));
        }
        echo renderWidgetList($package, $customWidgets);
        break;
    
    case 'delete':
        if ($widgetId && isset($customWidgets[$widgetId])) {
            unset($customWidgets[$widgetId]);
            $package->setConfig('custom_widgets', $customWidgets);
            echo rex_view::success($package->i18n('info_center_widget_deleted'));
        }
        echo renderWidgetList($package, $customWidgets);
        break;
    
    case 'save':
        $result = saveWidget($package, $customWidgets);
        echo $result['message'];
        if ($result['success']) {
            echo renderWidgetList($package, $result['widgets']);
        } else {
            echo renderWidgetForm($package, '' !== $widgetId ? 'edit' : 'add', $widgetId, $result['widgets'], array_merge(rex_post('widget_config', 'array', []), ['enabled' => isset(rex_post('widget_config', 'array', [])['enabled'])]));
        }
        break;
    
    default:
        echo renderWidgetList($package, $customWidgets);
        break;
}

function renderWidgetList($package, $customWidgets)
{
    $content = '';
    
    // Beschreibung
    $content .= '<div class="alert alert-info">';
    $content .= '<h4>' . $package->i18n('info_center_widget_builder_title') . '</h4>';
    $content .= '<p>' . $package->i18n('info_center_widget_builder_description') . '</p>';
    $content .= '<ul style="margin-top: 10px; margin-bottom: 0;">';
    $content .= '<li><strong>Darstellung:</strong> Widgets werden wie das "Zuletzt bearbeitet" Widget angezeigt</li>';
    $content .= '<li><strong>Links:</strong> YForm-Links funktionieren im Backend und Frontend (automatische Session-Erstellung)</li>';
    $content .= '<li><strong>Sicherheit:</strong> CSRF-Token werden automatisch für YForm-Links hinzugefügt</li>';
    $content .= '<li><strong>Felder:</strong> Wählen Sie spezifische Felder oder lassen Sie das System die wichtigsten auswählen</li>';
    $content .= '</ul>';
    $content .= '</div>';
    
    // Neues Widget Button
    $content .= '<div class="btn-group" style="margin-bottom: 20px;">';
    $content .= '<a href="' . rex_url::currentBackendPage(['func' => 'add']) . '" class="btn btn-primary">';
    $content .= '<i class="rex-icon fa-plus"></i> ' . $package->i18n('info_center_widget_create_new');
    $content .= '</a>';
    $content .= '</div>';
    
    // Widget-Liste
    if (!empty($customWidgets)) {
        // Manuelle Tabellenerstellung für Custom Widgets
        $content .= '<table class="table table-striped table-hover">';
        $content .= '<thead><tr>';
        $content .= '<th>' . $package->i18n('info_center_widget_name') . '</th>';
        $content .= '<th>' . $package->i18n('info_center_widget_table') . '</th>';
        $content .= '<th>' . $package->i18n('info_center_widget_priority') . '</th>';
        $content .= '<th>' . $package->i18n('info_center_widget_link_type') . '</th>';
        $content .= '<th>' . $package->i18n('info_center_widget_visibility') . '</th>';
        $content .= '<th>Status</th>';
        $content .= '<th>Aktionen</th>';
        $content .= '</tr></thead><tbody>';
        
        // Widgets nach Priorität sortieren
        uasort($customWidgets, function($a, $b) {
            $prioA = (int)($a['priority'] ?? 50);
            $prioB = (int)($b['priority'] ?? 50);
            return $prioA <=> $prioB;
        });
        
        foreach ($customWidgets as $id => $widget) {
            $content .= '<tr>';
            $content .= '<td><strong>' . rex_escape($widget['name']) . '</strong></td>';
            $content .= '<td>' . rex_escape($widget['table_name']) . '</td>';
            
            // Priorität anzeigen
            $priority = (int)($widget['priority'] ?? 50);
            $content .= '<td><span class="label label-default">' . $priority . '</span></td>';
            
            // Link-Typ anzeigen
            $content .= '<td>';
            $linkType = $widget['link_type'] ?? 'yform';
            switch ($linkType) {
                case 'none':
                    $content .= '<span class="label label-default">' . $package->i18n('info_center_widget_link_none') . '</span>';
                    break;
                case 'yform':
                    $content .= '<span class="label label-info">YForm</span>';
                    break;
                case 'url_addon':
                    $content .= '<span class="label label-primary">URL Addon</span>';
                    break;
                case 'yrewrite':
                    $content .= '<span class="label label-primary">YRewrite</span>';
                    break;
                case 'custom':
                    $content .= '<span class="label label-warning">' . $package->i18n('info_center_widget_link_custom') . '</span>';
                    break;
                default:
                    $content .= '<span class="label label-default">-</span>';
            }
            $content .= '</td>';
            
            // Sichtbarkeit anzeigen
            $content .= '<td>';
            $visibility = $widget['visibility'] ?? 'both';
            switch ($visibility) {
                case 'both':
                    $content .= '<span class="label label-success">' . $package->i18n('info_center_widget_visibility_both') . '</span>';
                    break;
                case 'backend':
                    $content .= '<span class="label label-info">' . $package->i18n('info_center_widget_visibility_backend') . '</span>';
                    break;
                case 'frontend':
                    $content .= '<span class="label label-warning">' . $package->i18n('info_center_widget_visibility_frontend') . '</span>';
                    break;
                default:
                    $content .= '<span class="label label-default">-</span>';
            }
            $content .= '</td>';
            
            $content .= '<td>';
            if ($widget['enabled']) {
                $content .= '<span class="label label-success">Aktiv</span>';
            } else {
                $content .= '<span class="label label-default">Inaktiv</span>';
            }
            $content .= '</td>';
            $content .= '<td>';
            $content .= '<a href="' . rex_url::currentBackendPage(['func' => 'edit', 'widget_id' => $id]) . '" class="btn btn-xs btn-primary">';
            $content .= '<i class="rex-icon fa-edit"></i> ' . $package->i18n('info_center_widget_edit');
            $content .= '</a> ';
            foreach (['clone' => ['btn-success', 'fa-copy', 'info_center_widget_clone'], 'delete' => ['btn-danger', 'fa-trash', 'info_center_widget_delete']] as $action => [$class, $icon, $label]) {
                $content .= '<form action="' . rex_url::currentBackendPage() . '" method="post" style="display:inline"'
                    . ('delete' === $action ? ' onsubmit="return confirm(' . rex_escape(json_encode($package->i18n('info_center_widget_confirm_delete'))) . ')"' : '') . '>'
                    . \rex_csrf_token::factory('info_center_widget_builder')->getHiddenField()
                    . '<input type="hidden" name="func" value="' . $action . '"><input type="hidden" name="widget_id" value="' . rex_escape($id) . '">'
                    . '<button type="submit" class="btn btn-xs ' . $class . '"><i class="rex-icon ' . $icon . '"></i> ' . $package->i18n($label) . '</button></form> ';
            }
            $content .= '</td>';
            $content .= '</tr>';
        }
        
        $content .= '</tbody></table>';
    } else {
        $content .= '<div class="alert alert-info">' . $package->i18n('info_center_widget_no_widgets') . '</div>';
    }
    
    // Ausgabe
    $fragment = new rex_fragment();
    $fragment->setVar('class', 'edit');
    $fragment->setVar('title', $package->i18n('info_center_widget_builder'));
    $fragment->setVar('body', $content, false);
    
    return $fragment->parse('core/page/section.php');
}

function renderWidgetForm($package, $func, $widgetId, $customWidgets, array $draft = [])
{
    $content = '';
    $isEdit = ($func === 'edit' && $widgetId && isset($customWidgets[$widgetId]));
    $widget = $isEdit ? $customWidgets[$widgetId] : [];
    // Nach einem Fehler die Eingaben behalten
    if ([] !== $draft) {
        $widget = array_merge($widget, array_map(static fn ($v) => is_bool($v) || !is_scalar($v) ? $v : (string) $v, $draft));
    }
    
    // YForm-Tabellen laden
    $yformTables = [];
    if (rex_addon::get('yform')->isAvailable()) {
        $tables = rex_yform_manager_table::getAll();
        foreach ($tables as $table) {
            $yformTables[$table->getTableName()] = $table->getName() . ' (' . $table->getTableName() . ')';
        }
    }
    
    if (empty($yformTables)) {
        return '<div class="alert alert-warning">' . $package->i18n('info_center_widget_yform_not_available') . '</div>';
    }
    
    $content .= '<fieldset>';
    $content .= '<legend>' . ($isEdit ? $package->i18n('info_center_widget_edit') . ': ' . rex_escape($widget['name']) : $package->i18n('info_center_widget_create_new')) . '</legend>';
    
    // Widget-Name
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-name">' . $package->i18n('info_center_widget_name') . '</label>';
    $n['field'] = '<input type="text" id="widget-name" name="widget_config[name]" class="form-control" value="' . rex_escape($widget['name'] ?? '') . '" required />';
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // YForm-Tabelle
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-table">' . $package->i18n('info_center_widget_table') . '</label>';
    $tableSelect = '<select id="widget-table" name="widget_config[table_name]" class="form-control selectpicker" required>';
    $tableSelect .= '<option value="">-- ' . $package->i18n('info_center_widget_table') . ' wählen --</option>';
    foreach ($yformTables as $tableName => $tableLabel) {
        $selected = ($widget['table_name'] ?? '') === $tableName ? ' selected' : '';
        $tableSelect .= '<option value="' . rex_escape($tableName) . '"' . $selected . '>' . rex_escape($tableLabel) . '</option>';
    }
    $tableSelect .= '</select>';
    $n['field'] = $tableSelect;
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Feldauswahl Container (dynamisch geladen via API)
    $formElements = [];
    $n = [];
    $n['label'] = '<label>' . $package->i18n('info_center_widget_fields') . '</label>';
    $fieldsHtml = '<div id="table-fields-container">';
    if (!empty($widget['table_name'])) {
        $fieldsHtml .= '<p class="help-block text-muted">' . $package->i18n('info_center_widget_loading_fields') . '</p>';
    } else {
        // Hinweis für neue Widgets
        $fieldsHtml .= '<p class="help-block text-muted">' . $package->i18n('info_center_widget_select_table_first') . '</p>';
    }
    $fieldsHtml .= '</div>';
    $n['field'] = $fieldsHtml;
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Anzahl Datensätze
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-limit">' . $package->i18n('info_center_widget_limit') . '</label>';
    $n['field'] = '<input type="number" id="widget-limit" name="widget_config[limit]" class="form-control" value="' . (int)($widget['limit'] ?? 5) . '" min="1" max="50" />';
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Priorität/Reihenfolge
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-position">' . $package->i18n('info_center_widget_position') . '</label>';
    
    // Aktuelle Priorität ermitteln für Auswahl
    $currentPosition = $widget['position'] ?? 'end';
    $currentAfterWidget = $widget['after_widget'] ?? '';
    
    $positionOptions = '
    <div class="radio">
        <label><input type="radio" name="widget_config[position]" value="start"' . ($currentPosition === 'start' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_position_start') . '</label>
        <small class="text-muted" style="margin-left: 20px; display: block;">' . $package->i18n('info_center_widget_position_start_help') . '</small>
    </div>
    <div class="radio">
        <label><input type="radio" name="widget_config[position]" value="after"' . ($currentPosition === 'after' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_position_after') . '</label>
        <div class="form-group" id="after-widget-container" style="margin-top: 10px; margin-left: 20px; ' . ($currentPosition !== 'after' ? 'display: none;' : '') . '">
            <select name="widget_config[after_widget]" class="form-control">
                <option value="">-- ' . $package->i18n('info_center_widget_select_widget') . ' --</option>
                <optgroup label="Standard Widgets">
                    <option value="timetracker"' . ($currentAfterWidget === 'timetracker' ? ' selected' : '') . '>⏱️ Time Tracker</option>
                    <option value="article"' . ($currentAfterWidget === 'article' ? ' selected' : '') . '>📄 Article Widget</option>
                    <option value="upkeep"' . ($currentAfterWidget === 'upkeep' ? ' selected' : '') . '>🛡️ Upkeep Widget</option>
                    <option value="stats"' . ($currentAfterWidget === 'stats' ? ' selected' : '') . '>📊 Stats Widget</option>
                    <option value="system"' . ($currentAfterWidget === 'system' ? ' selected' : '') . '>⚙️ System Widget</option>
                </optgroup>';
    
    // Custom Widgets hinzufügen (außer dem aktuell bearbeiteten Widget)
    if (!empty($customWidgets)) {
        $positionOptions .= '<optgroup label="Custom Widgets">';
        foreach ($customWidgets as $customId => $customWidget) {
            // Das aktuell bearbeitete Widget nicht in der Liste anzeigen
            if ($customId === $widgetId) {
                continue;
            }
            $selected = ($currentAfterWidget === $customId) ? ' selected' : '';
            $positionOptions .= '<option value="' . rex_escape($customId) . '"' . $selected . '>📋 ' . rex_escape($customWidget['name']) . '</option>';
        }
        $positionOptions .= '</optgroup>';
    }
    
    $positionOptions .= '</select>
            <small class="text-muted">' . $package->i18n('info_center_widget_position_after_help') . '</small>
        </div>
    </div>
    <div class="radio">
        <label><input type="radio" name="widget_config[position]" value="end"' . ($currentPosition === 'end' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_position_end') . '</label>
        <small class="text-muted" style="margin-left: 20px; display: block;">' . $package->i18n('info_center_widget_position_end_help') . '</small>
    </div>';
    
    $n['field'] = $positionOptions;
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Filter-Bedingungen
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-filter">' . $package->i18n('info_center_widget_filter_conditions') . ' <small class="text-muted">' . $package->i18n('info_center_widget_filter_optional') . '</small> <a href="#" id="filter-help-btn" class="btn btn-xs btn-info" style="margin-left: 10px;">?</a></label>';
    $filterValue = $widget['filter'] ?? '';
    $n['field'] = '<textarea id="widget-filter" name="widget_config[filter]" class="form-control" rows="3" placeholder="z.B. status = 1 AND created > \'{30_DAYS_AGO}\'">' . rex_escape($filterValue) . '</textarea>';
    $n['note'] = '<small class="text-muted">' . $package->i18n('info_center_widget_filter_help') . '. Grundlegende Beispiele:<br>• <code>status = 1</code><br>• <code>createdate >= \'{30_DAYS_AGO}\'</code><br>• <code>status = 1 AND email LIKE \'%@example.com\'</code></small>';
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Sortierung (ORDER BY)
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-orderby">' . $package->i18n('info_center_widget_orderby') . ' <small class="text-muted">' . $package->i18n('info_center_widget_orderby_optional') . '</small></label>';
    $orderbyValue = $widget['orderby'] ?? 'id DESC';
    $n['field'] = '<input type="text" id="widget-orderby" name="widget_config[orderby]" class="form-control" placeholder="z.B. id DESC, name ASC" value="' . rex_escape($orderbyValue) . '" />';
    $n['note'] = '<small class="text-muted">' . $package->i18n('info_center_widget_orderby_help') . '. Beispiele:<br>• <code>id DESC</code> (neueste zuerst)<br>• <code>name ASC</code> (alphabetisch A-Z)<br>• <code>createdate DESC, name ASC</code> (mehrere Kriterien)</small>';
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Verlinkung/Action
    $formElements = [];
    $n = [];
    $n['label'] = '<label>' . $package->i18n('info_center_widget_link_type') . '</label>';
    $linkType = $widget['link_type'] ?? 'yform';
    $linkTarget = $widget['link_target'] ?? '';
    
    // Prüfe verfügbare URL-Addons
    $urlAddonAvailable = rex_addon::get('url')->isAvailable();
    $yrewriteAvailable = rex_addon::get('yrewrite')->isAvailable();
    
    $linkOptions = '
    <div class="radio">
        <label><input type="radio" name="widget_config[link_type]" value="none"' . ($linkType === 'none' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_link_none') . '</label>
    </div>
    <div class="radio">
        <label><input type="radio" name="widget_config[link_type]" value="yform"' . ($linkType === 'yform' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_link_yform') . ' (empfohlen)</label>
        <small class="text-muted" style="margin-left: 20px; display: block;">
            ' . $package->i18n('info_center_widget_yform_help') . '
        </small>
    </div>';
    
    // URL Addon Schema Option
    if ($urlAddonAvailable) {
        $linkOptions .= '
        <div class="radio">
            <label><input type="radio" name="widget_config[link_type]" value="url_addon"' . ($linkType === 'url_addon' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_link_url_addon') . '</label>
            <small class="text-muted" style="margin-left: 20px; display: block;">
                ' . $package->i18n('info_center_widget_url_addon_help') . '
            </small>
        </div>';
    }
    
    // YRewrite Schema Option
    if ($yrewriteAvailable) {
        $linkOptions .= '
        <div class="radio">
            <label><input type="radio" name="widget_config[link_type]" value="yrewrite"' . ($linkType === 'yrewrite' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_link_yrewrite') . '</label>
            <small class="text-muted" style="margin-left: 20px; display: block;">
                ' . $package->i18n('info_center_widget_yrewrite_help') . '
            </small>
        </div>';
    }
    
    $linkOptions .= '
    <div class="radio">
        <label><input type="radio" name="widget_config[link_type]" value="custom"' . ($linkType === 'custom' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_link_custom') . '</label>
        <div class="form-group" id="custom-link-container" style="margin-top: 10px; margin-left: 20px; ' . ($linkType !== 'custom' ? 'display: none;' : '') . '">
            <input type="text" name="widget_config[link_target]" class="form-control" placeholder="z.B. index.php?page=mypage&id={id}" value="' . rex_escape($linkTarget) . '">
            <small class="text-muted">' . $package->i18n('info_center_widget_custom_url_placeholder') . '</small>
        </div>
    </div>';
    
    $n['field'] = $linkOptions;
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Sichtbarkeit
    $formElements = [];
    $n = [];
    $n['label'] = '<label>' . $package->i18n('info_center_widget_visibility') . '</label>';
    $visibility = $widget['visibility'] ?? 'both';
    
    $visibilityOptions = '
    <div class="checkbox-group">
        <div class="radio">
            <label><input type="radio" name="widget_config[visibility]" value="both"' . ($visibility === 'both' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_visibility_both') . '</label>
            <small class="text-muted" style="margin-left: 20px; display: block;">' . $package->i18n('info_center_widget_visibility_both_help') . '</small>
        </div>
        <div class="radio">
            <label><input type="radio" name="widget_config[visibility]" value="backend"' . ($visibility === 'backend' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_visibility_backend') . '</label>
            <small class="text-muted" style="margin-left: 20px; display: block;">' . $package->i18n('info_center_widget_visibility_backend_help') . '</small>
        </div>
        <div class="radio">
            <label><input type="radio" name="widget_config[visibility]" value="frontend"' . ($visibility === 'frontend' ? ' checked' : '') . '> ' . $package->i18n('info_center_widget_visibility_frontend') . '</label>
            <small class="text-muted" style="margin-left: 20px; display: block;">' . $package->i18n('info_center_widget_visibility_frontend_help') . '</small>
        </div>
    </div>';
    
    $n['field'] = $visibilityOptions;
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/form.php');
    
    // Status
    $formElements = [];
    $n = [];
    $n['label'] = '<label for="widget-enabled">' . $package->i18n('info_center_widget_enabled') . '</label>';
    $n['field'] = '<input type="checkbox" id="widget-enabled" name="widget_config[enabled]" value="1"' . (($widget['enabled'] ?? true) ? ' checked' : '') . ' /> ' . $package->i18n('info_center_widget_enabled');
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $content .= $fragment->parse('core/form/checkbox.php');
    
    $content .= '</fieldset>';
    
    // Buttons
    $formElements = [];
    $n = [];
    $n['field'] = '<button class="btn btn-save" type="submit" name="save" value="1">' . $package->i18n('info_center_widget_save') . '</button>';
    $n['field'] .= ' <a href="' . rex_url::currentBackendPage() . '" class="btn btn-default">' . $package->i18n('info_center_widget_cancel') . '</a>';
    $formElements[] = $n;
    $fragment = new rex_fragment();
    $fragment->setVar('elements', $formElements, false);
    $buttons = $fragment->parse('core/form/submit.php');
    
    $buttons = '<fieldset class="rex-form-action">' . $buttons . '</fieldset>';
    
    // Ausgabe
    $fragment = new rex_fragment();
    $fragment->setVar('class', 'edit');
    $fragment->setVar('title', $isEdit ? $package->i18n('info_center_widget_edit') . ': ' . rex_escape($widget['name']) : $package->i18n('info_center_widget_create_new'));
    $fragment->setVar('body', $content, false);
    $fragment->setVar('buttons', $buttons, false);
    $output = $fragment->parse('core/page/section.php');
    
    $output = '
    <form action="' . rex_url::currentBackendPage(['func' => 'save']) . '" method="post">
    ' . \rex_csrf_token::factory('info_center_widget_builder')->getHiddenField() . '
    <input type="hidden" name="widget_id" value="' . rex_escape($widgetId) . '" />
    ' . $output . '
    </form>
    
    <!-- Filter Help Modal -->
    <div class="modal fade" id="filter-help-modal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                    <h4 class="modal-title">PHP Time Placeholders for Filter Conditions</h4>
                </div>
                <div class="modal-body">
                    <h5>Current Date/Time:</h5>
                    <ul>
                        <li><code>{NOW}</code> - Current date and time (' . date('Y-m-d H:i:s') . ')</li>
                        <li><code>{TODAY}</code> - Today\'s date (' . date('Y-m-d') . ')</li>
                        <li><code>{YESTERDAY}</code> - Yesterday (' . date('Y-m-d', strtotime('-1 day')) . ')</li>
                        <li><code>{TOMORROW}</code> - Tomorrow (' . date('Y-m-d', strtotime('+1 day')) . ')</li>
                        <li><code>{CURRENT_TIME}</code> - Current time (' . date('H:i:s') . ')</li>
                    </ul>
                    
                    <h5>Time Periods:</h5>
                    <ul>
                        <li><code>{WEEK_START}</code> - Start of week (Monday) (' . date('Y-m-d', strtotime('monday this week')) . ')</li>
                        <li><code>{WEEK_END}</code> - End of week (Sunday) (' . date('Y-m-d', strtotime('sunday this week')) . ')</li>
                        <li><code>{MONTH_START}</code> - Start of month (' . date('Y-m-01') . ')</li>
                        <li><code>{MONTH_END}</code> - End of month (' . date('Y-m-t') . ')</li>
                        <li><code>{YEAR_START}</code> - Start of year (' . date('Y-01-01') . ')</li>
                        <li><code>{YEAR_END}</code> - End of year (' . date('Y-12-31') . ')</li>
                    </ul>
                    
                    <h5>Relative Time Periods:</h5>
                    <ul>
                        <li><code>{7_DAYS_AGO}</code> - 7 days ago (' . date('Y-m-d', strtotime('-7 days')) . ')</li>
                        <li><code>{30_DAYS_AGO}</code> - 30 days ago (' . date('Y-m-d', strtotime('-30 days')) . ')</li>
                        <li><code>{90_DAYS_AGO}</code> - 90 days ago (' . date('Y-m-d', strtotime('-90 days')) . ')</li>
                        <li><code>{1_YEAR_AGO}</code> - 1 year ago (' . date('Y-m-d', strtotime('-1 year')) . ')</li>
                        <li><code>{1_WEEK_FROM_NOW}</code> - 1 week from now (' . date('Y-m-d', strtotime('+1 week')) . ')</li>
                        <li><code>{1_MONTH_FROM_NOW}</code> - 1 month from now (' . date('Y-m-d', strtotime('+1 month')) . ')</li>
                    </ul>
                    
                    <h5>Unix Timestamps:</h5>
                    <ul>
                        <li><code>{NOW_TIMESTAMP}</code> - Current timestamp (' . time() . ')</li>
                        <li><code>{TODAY_TIMESTAMP}</code> - Today 00:00 timestamp (' . strtotime('today') . ')</li>
                        <li><code>{YESTERDAY_TIMESTAMP}</code> - Yesterday 00:00 timestamp (' . strtotime('yesterday') . ')</li>
                        <li><code>{WEEK_START_TIMESTAMP}</code> - Start of week timestamp (' . strtotime('monday this week') . ')</li>
                    </ul>
                    
                    <h5>Advanced Time Calculations:</h5>
                    <ul>
                        <li><code>{LAST_MONDAY}</code> - Last Monday (' . date('Y-m-d', strtotime('last monday')) . ')</li>
                        <li><code>{NEXT_FRIDAY}</code> - Next Friday (' . date('Y-m-d', strtotime('next friday')) . ')</li>
                        <li><code>{FIRST_DAY_OF_MONTH}</code> - First day of current month (' . date('Y-m-01') . ')</li>
                        <li><code>{LAST_DAY_OF_MONTH}</code> - Last day of current month (' . date('Y-m-t') . ')</li>
                    </ul>
                    
                    <h5>Filter Examples:</h5>
                    <pre><code>-- Records from last 30 days
createdate >= \'{30_DAYS_AGO}\'

-- Records from today
DATE(createdate) = \'{TODAY}\'

-- Records from this week
createdate >= \'{WEEK_START}\' AND createdate <= \'{WEEK_END}\'

-- Active records created today
status = 1 AND DATE(createdate) = \'{TODAY}\'

-- Timestamp-based query
timestamp_field >= {TODAY_TIMESTAMP}

-- Records modified this month
updatedate >= \'{MONTH_START}\'

-- Complex condition with multiple placeholders
status = 1 AND createdate >= \'{30_DAYS_AGO}\' AND updatedate <= \'{NOW}\'

-- Business hours filter (9 AM to 5 PM today)
createdate >= \'{TODAY} 09:00:00\' AND createdate <= \'{TODAY} 17:00:00\'</code></pre>
                    
                    <div class="alert alert-info">
                        <strong>Pro Tip:</strong> These placeholders are processed server-side using PHP\'s date functions, 
                        ensuring consistent timezone handling and performance optimization.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    
    <script>
    // JavaScript für dynamische Feldauswahl und Link-Optionen
    jQuery(document).on("rex:ready", function() {
        // Tabellen-Auswahl Handler
        const tableSelect = document.getElementById("widget-table");
        if (tableSelect) {
            tableSelect.addEventListener("change", function() {
                loadTableFields(this.value);
            });
            
            // Beim Page-Load: Falls bereits eine Tabelle ausgewählt ist, Felder laden
            if (tableSelect.value) {
                loadTableFields(tableSelect.value);
            }
        }
        
        // Link-Type Radio Handler  
        const linkRadios = document.querySelectorAll("input[name=\'widget_config[link_type]\']");
        linkRadios.forEach(function(radio) {
            radio.addEventListener("change", function() {
                toggleCustomUrlContainer(this.value === "custom");
            });
        });
        
        // Position Radio Handler
        const positionRadios = document.querySelectorAll("input[name=\'widget_config[position]\']");
        positionRadios.forEach(function(radio) {
            radio.addEventListener("change", function() {
                toggleAfterWidgetContainer(this.value === "after");
            });
        });
        
        // Initial state für Custom URL Container
        const checkedRadio = document.querySelector("input[name=\'widget_config[link_type]\']:checked");
        if (checkedRadio) {
            toggleCustomUrlContainer(checkedRadio.value === "custom");
        }
        
        // Initial state für After Widget Container
        const checkedPositionRadio = document.querySelector("input[name=\'widget_config[position]\']:checked");
        if (checkedPositionRadio) {
            toggleAfterWidgetContainer(checkedPositionRadio.value === "after");
        }
        
        // Filter Hilfe Modal
        const filterHelpBtn = document.getElementById("filter-help-btn");
        if (filterHelpBtn) {
            filterHelpBtn.addEventListener("click", function(e) {
                e.preventDefault();
                jQuery("#filter-help-modal").modal("show");
            });
        }
    });
    
    function toggleCustomUrlContainer(show) {
        const customContainer = document.getElementById("custom-link-container");
        if (customContainer) {
            customContainer.style.display = show ? "block" : "none";
        }
    }
    
    function toggleAfterWidgetContainer(isAfter) {
        let container = document.getElementById("after-widget-container");
        if (container) {
            container.style.display = isAfter ? "block" : "none";
            let select = container.querySelector("select[name=\"widget_config[after_widget]\"]");
            if (select) {
                select.required = isAfter;
            }
        }
    }
    
    function loadTableFields(tableName) {
        const container = document.getElementById("table-fields-container");
        if (!container) return;
        
        if (!tableName) {
            container.innerHTML = "<p class=\"help-block text-muted\">' . $package->i18n('info_center_widget_select_table_first') . '</p>";
            return;
        }
        
        container.innerHTML = "<p><i class=\"rex-icon fa-spinner fa-spin\"></i> ' . $package->i18n('info_center_widget_loading_fields') . '</p>";
        
        // Widget-ID für AJAX-Request ermitteln
        const widgetIdInput = document.querySelector("input[name=\'widget_id\']");
        const widgetId = widgetIdInput ? widgetIdInput.value : "";
        
        // Verwende REDAXO API statt direktem AJAX
        let apiUrl = "' . rex_url::backendController() . '?rex-api-call=info_center_widget_builder&action=get_table_fields&table_name=" + encodeURIComponent(tableName);
        
        if (widgetId) {
            apiUrl += "&widget_id=" + encodeURIComponent(widgetId);
        }
        
        fetch(apiUrl, {
            method: "GET",
            headers: {
                "X-Requested-With": "XMLHttpRequest"
            }
        })
        .then(response => {
            if (!response.ok) {
                throw new Error(`HTTP error! status: ${response.status}`);
            }
            return response.text();
        })
        .then(html => {
            container.innerHTML = html;
        })
        .catch(error => {
            console.error("Error loading fields:", error);
            container.innerHTML = "<div class=\"alert alert-danger\">' . $package->i18n('info_center_widget_fields_loading_error') . ': " + error.message + "</div>";
        });
    }
    </script>';
    
    return $output;
}

function saveWidget($package, $customWidgets)
{
    $widgetId = rex_post('widget_id', 'string', '');
    $config = rex_post('widget_config', 'array', []);
    
    // Felder-Array separat abrufen, da es außerhalb von widget_config ist
    $fieldsArray = rex_post('fields', 'array', []);
    
    // Validierung
    if (empty($config['name'])) {
        return [
            'success' => false,
            'message' => rex_view::error($package->i18n('info_center_widget_name') . ' ist erforderlich'),
            'widgets' => $customWidgets
        ];
    }
    
    if (empty($config['table_name'])) {
        return [
            'success' => false,
            'message' => rex_view::error($package->i18n('info_center_widget_table') . ' ist erforderlich'),
            'widgets' => $customWidgets
        ];
    }
    
    $tableName = (string) $config['table_name'];
    $filter = trim((string) ($config['filter'] ?? ''));
    $orderby = trim((string) ($config['orderby'] ?? 'id DESC'));
    $linkType = (string) ($config['link_type'] ?? 'yform');
    $linkTarget = trim((string) ($config['link_target'] ?? ''));
    $visibility = (string) ($config['visibility'] ?? 'both');
    $error = null;
    if (!in_array($tableName, \rex_sql::factory()->getTables(), true) || Search::isProtectedTable($tableName)) {
        $error = $package->i18n('info_center_widget_table');
    } elseif ('' !== $filter && !Widgets\CustomListWidget::isSafeExpression($filter)) {
        $error = $package->i18n('info_center_widget_filter_conditions');
    } elseif ('' !== $orderby && !preg_match('/^[A-Za-z0-9_]+(\s+(ASC|DESC))?(\s*,\s*[A-Za-z0-9_]+(\s+(ASC|DESC))?)*$/i', $orderby)) {
        $error = 'ORDER BY';
    } elseif (!in_array($linkType, ['none', 'yform', 'url_addon', 'yrewrite', 'custom'], true)) {
        $error = $package->i18n('info_center_widget_link_type');
    } elseif ('custom' === $linkType && preg_match('/^\s*(javascript|data|vbscript):/i', $linkTarget)) {
        $error = $package->i18n('info_center_widget_link_custom');
    }
    if (!in_array($visibility, ['both', 'backend', 'frontend'], true)) {
        $visibility = 'both';
    }
    if (null !== $error) {
        return [
            'success' => false,
            'message' => rex_view::error(rex_escape($error) . ': ' . $package->i18n('info_center_widget_invalid')),
            'widgets' => $customWidgets,
        ];
    }

    // Widget-ID generieren falls neu
    if (!$widgetId) {
        $widgetId = 'custom_' . uniqid();
    }
    
    // Priorität basierend auf Position berechnen
    $priority = 50; // Default-Wert
    $position = $config['position'] ?? 'end';
    
    switch ($position) {
        case 'start':
            $priority = -2;
            break;
        case 'after':
            $afterWidget = $config['after_widget'] ?? '';
            if (!empty($afterWidget)) {
                // Standard Widget-Prioritäten
                $standardPriorities = [
                    'url' => -1,
                    'timetracker' => 0,
                    'article' => 1,
                    'upkeep' => 2,
                    'stats' => 5,
                    'system' => 10
                ];
                
                if (isset($standardPriorities[$afterWidget])) {
                    // Nach Standard-Widget positionieren
                    $priority = $standardPriorities[$afterWidget] + 0.5;
                } else {
                    // Nach Custom-Widget positionieren
                    if (isset($customWidgets[$afterWidget])) {
                        $priority = (float)($customWidgets[$afterWidget]['priority'] ?? 50) + 0.5;
                    }
                }
            }
            break;
        case 'end':
        default:
            $priority = 999;
            break;
    }
    
    // Widget-Konfiguration speichern
    $customWidgets[$widgetId] = [
        'name' => mb_substr(trim((string) $config['name']), 0, 100),
        'table_name' => $tableName,
        'limit' => max(1, min(50, (int)($config['limit'] ?? 5))),
        'priority' => $priority,
        'position' => $position,
        'after_widget' => $config['after_widget'] ?? '',
        'enabled' => isset($config['enabled']),
        'fields' => array_values(array_filter(array_map('strval', $fieldsArray), static fn (string $f): bool => 1 === preg_match('/^[A-Za-z0-9_]{1,64}$/', $f))),
        'filter' => $filter,
        'orderby' => $orderby,
        'link_type' => $linkType,
        'link_target' => $linkTarget,
        'visibility' => $visibility,
        'created' => $customWidgets[$widgetId]['created'] ?? date('Y-m-d H:i:s'),
        'updated' => date('Y-m-d H:i:s')
    ];
    
    $package->setConfig('custom_widgets', $customWidgets);
    
    return [
        'success' => true,
        'message' => rex_view::success($package->i18n('info_center_widget_created')),
        'widgets' => $customWidgets
    ];
}
