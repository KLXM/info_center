<?php

namespace KLXM\InfoCenter;

use rex_addon;
use rex_csrf_token;
use rex_fragment;
use rex_i18n;
use rex_url;
use rex_view;

/**
 * Globale Einstellungen. Persönliche Einstellungen (Reihenfolge, ausgeblendete Widgets, Breite, Seite,
 * Darstellung, Zeiterfassung) legt jeder Benutzer direkt im Info Center über „Anpassen“ fest.
 */

$addon = rex_addon::get('info_center');
$csrf = rex_csrf_token::factory('info_center_config');

$widgets = [];
foreach (InfoCenter::getInstance()->getWidgets() as $widget) {
    if (str_starts_with($widget->getId(), 'custom_')) {
        continue;
    }
    $widgets[$widget->getId()] = $widget->getTitle();
}
// Auch global abgeschaltete Widgets anzeigen (sie sind dann nicht registriert)
foreach ((array) $addon->getConfig('widgets', []) as $id => $config) {
    if (is_string($id) && !isset($widgets[$id]) && !in_array($id, ['url', 'messaging', 'search', 'structure'], true)) {
        $widgets[$id] = ucfirst($id);
    }
}

if ('post' === rex_request_method() && rex_post('save', 'bool')) {
    if (!$csrf->isValid()) {
        echo rex_view::error(rex_i18n::msg('csrf_token_invalid'));
    } else {
        $enabled = rex_post('widgets', 'array', []);
        $config = (array) $addon->getConfig('widgets', []);
        foreach (array_keys($widgets) as $id) {
            $config[$id] = array_merge((array) ($config[$id] ?? []), ['enabled' => isset($enabled[$id])]);
        }
        $addon->setConfig([
            'widgets' => $config,
            'frontend' => rex_post('frontend', 'bool'),
            'darkmode' => in_array(rex_post('darkmode', 'string'), Preferences::THEMES, true) ? rex_post('darkmode', 'string') : 'auto',
            'position' => in_array(rex_post('position', 'string'), Preferences::SIDES, true) ? rex_post('position', 'string') : 'right',
        ]);
        echo rex_view::success($addon->i18n('info_center_config_saved'));
    }
}

$widgetConfig = (array) $addon->getConfig('widgets', []);
$select = static function (string $name, array $options, string $current): string {
    $html = '<select class="form-control" id="ic-' . $name . '" name="' . $name . '">';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . rex_escape($value) . '"' . ($value === $current ? ' selected' : '') . '>' . rex_escape($label) . '</option>';
    }

    return $html . '</select>';
};
$checkbox = static function (string $name, string $label, bool $checked, string $note = ''): string {
    $fragment = new rex_fragment();
    $fragment->setVar('elements', [[
        'label' => '<label for="ic-' . rex_escape($name) . '">' . rex_escape($label) . '</label>',
        'field' => '<input type="checkbox" id="ic-' . rex_escape($name) . '" name="' . rex_escape($name) . '" value="1"' . ($checked ? ' checked' : '') . '>',
        'note' => $note,
    ]], false);

    return $fragment->parse('core/form/checkbox.php');
};

$content = '<fieldset><legend>' . $addon->i18n('info_center_cfg_display') . '</legend>';
$content .= $checkbox('frontend', $addon->i18n('info_center_cfg_frontend'), (bool) $addon->getConfig('frontend', true), rex_escape($addon->i18n('info_center_cfg_frontend_note')));

$fragment = new rex_fragment();
$fragment->setVar('elements', [
    ['label' => '<label for="ic-darkmode">' . $addon->i18n('info_center_cfg_theme') . '</label>', 'field' => $select('darkmode', [
        'auto' => $addon->i18n('info_center_js_theme_auto'),
        'light' => $addon->i18n('info_center_js_theme_light'),
        'dark' => $addon->i18n('info_center_js_theme_dark'),
    ], (string) $addon->getConfig('darkmode', 'auto'))],
    ['label' => '<label for="ic-position">' . $addon->i18n('info_center_cfg_side') . '</label>', 'field' => $select('position', [
        'right' => $addon->i18n('info_center_js_side_right'),
        'left' => $addon->i18n('info_center_js_side_left'),
    ], (string) $addon->getConfig('position', 'right'))],
], false);
$content .= $fragment->parse('core/form/form.php');
$content .= '<p class="help-block">' . rex_escape($addon->i18n('info_center_cfg_defaults_note')) . '</p>';
$content .= '</fieldset>';

$content .= '<fieldset><legend>' . $addon->i18n('info_center_cfg_widgets') . '</legend>';
$content .= '<p class="help-block">' . rex_escape($addon->i18n('info_center_cfg_widgets_note')) . '</p>';
foreach ($widgets as $id => $title) {
    $content .= $checkbox('widgets[' . $id . ']', $title, (bool) ($widgetConfig[$id]['enabled'] ?? true));
}
$content .= '</fieldset>';

$fragment = new rex_fragment();
$fragment->setVar('elements', [['field' => '<button class="btn btn-save rex-form-aligned" type="submit" name="save" value="1">' . $addon->i18n('info_center_config_save') . '</button>']], false);
$buttons = '<fieldset class="rex-form-action">' . $fragment->parse('core/form/submit.php') . '</fieldset>';

$fragment = new rex_fragment();
$fragment->setVar('class', 'edit', false);
$fragment->setVar('title', $addon->i18n('info_center_settings'), false);
$fragment->setVar('body', $content, false);
$fragment->setVar('buttons', $buttons, false);

echo '<form action="' . rex_url::currentBackendPage() . '" method="post">' . $csrf->getHiddenField() . $fragment->parse('core/page/section.php') . '</form>';
