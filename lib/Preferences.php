<?php

namespace KLXM\InfoCenter;

use rex_addon;
use rex_user;

use function in_array;
use function is_array;
use function is_string;

/**
 * Persönliche Einstellungen je Backend-Benutzer: Reihenfolge, ausgeblendete und zugeklappte Widgets,
 * Darstellung (Hell/Dunkel, Breite, Seite), ob der Timetracker eingeblendet ist und der Domain-Filter im Struktur-Reiter.
 *
 * Gespeichert in rex_config (info_center / prefs_user_<id>). Ältere Einstellungen (widget_order_user_<id>,
 * widgets_user_<id>, ui_settings_user_<id>) werden beim ersten Lesen übernommen.
 *
 * @phpstan-type Prefs array{order: list<string>, hidden: list<string>, collapsed: list<string>, theme: string, width: string, side: string, timetracker: bool, tab: string, domain: int, domain_auto: bool}
 */
final class Preferences
{
    public const THEMES = ['auto', 'light', 'dark'];
    public const WIDTHS = ['s', 'm', 'l', 'xl'];
    public const SIDES = ['right', 'left'];
    public const TABS = ['widgets', 'structure'];

    /** @var array<int, array<string, mixed>> */
    private static array $cache = [];

    /**
     * @return Prefs
     */
    public static function get(?rex_user $user): array
    {
        $addon = rex_addon::get('info_center');
        $defaults = [
            'order' => [],
            'hidden' => [],
            'collapsed' => [],
            'theme' => in_array($addon->getConfig('darkmode'), self::THEMES, true) ? (string) $addon->getConfig('darkmode') : 'auto',
            'width' => 'm',
            'side' => in_array($addon->getConfig('position'), self::SIDES, true) ? (string) $addon->getConfig('position') : 'right',
            'timetracker' => false,
            'tab' => 'widgets',
            'domain' => 0,
            'domain_auto' => true,
        ];
        if (!$user) {
            return $defaults;
        }

        $id = (int) $user->getId();
        if (isset(self::$cache[$id])) {
            /** @var Prefs */
            return self::$cache[$id];
        }

        $stored = $addon->getConfig('prefs_user_' . $id);
        if (!is_array($stored)) {
            $stored = self::legacy($id);
        }

        return self::$cache[$id] = self::sanitize($stored, $defaults);
    }

    /**
     * @param array<string, mixed> $values
     * @return Prefs
     */
    public static function save(rex_user $user, array $values): array
    {
        $prefs = self::sanitize($values, self::get($user));
        rex_addon::get('info_center')->setConfig('prefs_user_' . (int) $user->getId(), $prefs);
        self::$cache[(int) $user->getId()] = $prefs;

        return $prefs;
    }

    /**
     * Nur bekannte Schlüssel und erlaubte Werte übernehmen.
     *
     * @param array<mixed> $values
     * @param Prefs $base
     * @return Prefs
     */
    public static function sanitize(array $values, array $base): array
    {
        $prefs = $base;
        foreach (['order', 'hidden', 'collapsed'] as $key) {
            if (isset($values[$key]) && is_array($values[$key])) {
                $prefs[$key] = self::ids($values[$key]);
            }
        }
        foreach (['theme' => self::THEMES, 'width' => self::WIDTHS, 'side' => self::SIDES, 'tab' => self::TABS] as $key => $allowed) {
            if (isset($values[$key]) && in_array($values[$key], $allowed, true)) {
                $prefs[$key] = $values[$key];
            }
        }
        if (isset($values['timetracker'])) {
            $prefs['timetracker'] = (bool) $values['timetracker'];
        }
        if (isset($values['domain']) && is_numeric($values['domain'])) {
            $prefs['domain'] = max(0, (int) $values['domain']);
        }
        if (isset($values['domain_auto'])) {
            $prefs['domain_auto'] = (bool) $values['domain_auto'];
        }

        return $prefs;
    }

    /**
     * @param array<mixed> $list
     * @return list<string>
     */
    private static function ids(array $list): array
    {
        $ids = [];
        foreach ($list as $id) {
            if (is_string($id) && 1 === preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            if (count($ids) >= 100) {
                break;
            }
        }

        return $ids;
    }

    /**
     * Einstellungen aus Version 2 übernehmen.
     *
     * @return array<string, mixed>
     */
    private static function legacy(int $userId): array
    {
        $addon = rex_addon::get('info_center');
        $values = [];

        $order = $addon->getConfig('widget_order_user_' . $userId);
        if (is_array($order)) {
            $values['order'] = $order;
        }

        $widgets = $addon->getConfig('widgets_user_' . $userId);
        if (is_array($widgets)) {
            $hidden = [];
            foreach ($widgets as $id => $config) {
                if (is_array($config) && isset($config['enabled']) && !$config['enabled']) {
                    $hidden[] = (string) $id;
                }
            }
            $values['hidden'] = $hidden;
            // Timetracker war bisher standardmäßig an: wer ihn nicht ausgeschaltet hat, behält ihn
            $values['timetracker'] = !in_array('timetracker', $hidden, true) && isset($widgets['timetracker']);
        }

        $ui = $addon->getConfig('ui_settings_user_' . $userId);
        if (is_array($ui) && isset($ui['width'])) {
            $values['width'] = match ($ui['width']) {
                'compact' => 's',
                'comfortable' => 'l',
                'wide' => 'xl',
                default => 'm',
            };
        }

        return $values;
    }
}
