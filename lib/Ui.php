<?php

namespace KLXM\InfoCenter;

use function implode;
use function sprintf;

/**
 * Bausteine für Widget-Inhalte. Im Shadow DOM des Info Centers gelten nur dessen eigene Styles,
 * Bootstrap-Klassen (btn, alert …) wirken dort nicht. Widgets nutzen deshalb diese Bausteine.
 *
 * Alle Texte werden escaped, URLs ebenfalls. Rohes HTML nur über die Parameter mit „Html“ im Namen.
 */
final class Ui
{
    /**
     * Schaltfläche als Link.
     *
     * @param 'primary'|'default'|'ghost'|'danger' $variant
     */
    public static function button(string $label, string $url, string $icon = '', string $variant = 'default', bool $newTab = false, array $attributes = []): string
    {
        $attributes['href'] = $url;
        $attributes['class'] = trim('ic-btn ic-btn--' . $variant . ' ' . ($attributes['class'] ?? ''));
        if ($newTab) {
            $attributes['target'] = '_blank';
            $attributes['rel'] = 'noopener';
        }

        return '<a' . self::attributes($attributes) . '>' . ('' !== $icon ? Icon::get($icon) : '') . '<span>' . rex_escape($label) . '</span></a>';
    }

    /**
     * Liste aus Zeilen, siehe {@see row()}.
     *
     * @param list<string> $rowsHtml
     */
    public static function list(array $rowsHtml, string $class = ''): string
    {
        if ([] === $rowsHtml) {
            return '';
        }

        return '<ul class="ic-list ' . rex_escape($class) . '">' . implode('', $rowsHtml) . '</ul>';
    }

    /**
     * Listenzeile mit Titel, Zusatzzeile und optionalem Status/Badge.
     *
     * @param ''|'online'|'offline'|'warning'|'info' $status
     */
    public static function row(string $title, ?string $url = null, string $meta = '', string $icon = '', string $badge = '', string $status = '', string $actionsHtml = ''): string
    {
        $inner = ('' !== $icon ? '<span class="ic-row__icon">' . Icon::get($icon) . '</span>' : '')
            . '<span class="ic-row__text"><span class="ic-row__title">' . rex_escape($title) . '</span>'
            . ('' !== $meta ? '<span class="ic-row__meta">' . rex_escape($meta) . '</span>' : '') . '</span>'
            . ('' !== $badge ? '<span class="ic-badge' . ('' !== $status ? ' ic-badge--' . rex_escape($status) : '') . '">' . rex_escape($badge) . '</span>' : '');

        $main = null !== $url
            ? '<a class="ic-row__main" href="' . rex_escape($url) . '" title="' . rex_escape($title) . '">' . $inner . '</a>'
            : '<span class="ic-row__main">' . $inner . '</span>';

        return '<li class="ic-row' . ('' !== $status ? ' is-' . rex_escape($status) : '') . '">' . $main
            . ('' !== $actionsHtml ? '<span class="ic-row__actions">' . $actionsHtml . '</span>' : '') . '</li>';
    }

    /**
     * Kleiner Symbol-Link (für Zeilen-Aktionen).
     */
    public static function iconLink(string $icon, string $label, string $url, bool $newTab = false): string
    {
        return sprintf(
            '<a class="ic-iconbtn" href="%s" title="%2$s" aria-label="%2$s"%3$s>%4$s</a>',
            rex_escape($url),
            rex_escape($label),
            $newTab ? ' target="_blank" rel="noopener"' : '',
            Icon::get($icon),
        );
    }

    /**
     * Schlüssel/Wert-Liste.
     *
     * @param array<string, string> $items Bezeichnung => Wert (Text)
     */
    public static function facts(array $items): string
    {
        $html = '<dl class="ic-facts">';
        foreach ($items as $label => $value) {
            $html .= '<div><dt>' . rex_escape((string) $label) . '</dt><dd>' . rex_escape($value) . '</dd></div>';
        }

        return $html . '</dl>';
    }

    /**
     * Kennzahlen-Kacheln.
     *
     * @param list<array{label:string, value:string, status?:string}> $items
     */
    public static function stats(array $items): string
    {
        $html = '<div class="ic-stats">';
        foreach ($items as $item) {
            $html .= '<div class="ic-stat' . (isset($item['status']) ? ' is-' . rex_escape($item['status']) : '') . '">'
                . '<span class="ic-stat__value">' . rex_escape($item['value']) . '</span>'
                . '<span class="ic-stat__label">' . rex_escape($item['label']) . '</span></div>';
        }

        return $html . '</div>';
    }

    /**
     * Hinweis.
     *
     * @param 'info'|'success'|'warning'|'danger' $type
     */
    public static function notice(string $text, string $type = 'info', string $actionHtml = ''): string
    {
        $icon = match ($type) {
            'warning', 'danger' => 'warning',
            'success' => 'check',
            default => 'info',
        };

        return '<div class="ic-notice ic-notice--' . $type . '">' . Icon::get($icon) . '<div><p>' . rex_escape($text) . '</p>' . $actionHtml . '</div></div>';
    }

    public static function empty(string $text, string $icon = 'info'): string
    {
        return '<div class="ic-empty">' . Icon::get($icon) . '<span>' . rex_escape($text) . '</span></div>';
    }

    public static function heading(string $text, string $countBadge = ''): string
    {
        return '<h4 class="ic-subhead">' . rex_escape($text) . ('' !== $countBadge ? ' <span class="ic-count">' . rex_escape($countBadge) . '</span>' : '') . '</h4>';
    }

    /**
     * Zeile mit Schaltflächen.
     *
     * @param list<string> $buttonsHtml
     */
    public static function actions(array $buttonsHtml): string
    {
        return [] === $buttonsHtml ? '' : '<div class="ic-actions">' . implode('', $buttonsHtml) . '</div>';
    }

    /**
     * @param array<string, string|int|bool|null> $attributes
     */
    public static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            if (null === $value || false === $value) {
                continue;
            }
            $html .= ' ' . rex_escape((string) $name) . (true === $value ? '' : '="' . rex_escape((string) $value) . '"');
        }

        return $html;
    }
}
