<?php

namespace KLXM\InfoCenter\Widgets;

use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Ui;
use rex_addon;
use rex_config;
use rex_i18n;

/**
 * Upkeep (nur Admins): Wartungsmodus und Schutzfunktionen auf einen Blick.
 */
class UpkeepWidget extends AbstractWidget
{
    protected bool $isolated = true;
    protected string $icon = 'shield';

    public function __construct()
    {
        parent::__construct();
        $this->title = rex_i18n::rawMsg('info_center_upkeep_title');
        $this->description = rex_i18n::rawMsg('info_center_upkeep_description');
    }

    public function render(): string
    {
        $user = InfoCenter::user();
        if (!$user || !$user->isAdmin() || !rex_addon::get('upkeep')->isAvailable()) {
            return '';
        }

        $on = static fn (string $key): bool => (bool) rex_config::get('upkeep', $key, false);
        $rows = [];
        $rows[] = self::row(rex_i18n::rawMsg('info_center_upkeep_frontend'), $on('frontend_active'), true, 'upkeep/frontend');
        $rows[] = self::row(rex_i18n::rawMsg('info_center_upkeep_backend'), $on('backend_active'), true, 'upkeep/backend');
        $rows[] = self::row(rex_i18n::rawMsg('info_center_upkeep_ips'), $on('ips_active'), false, 'upkeep/ips');
        $rows[] = self::row(rex_i18n::rawMsg('info_center_upkeep_forms'), $on('form_protection_active'), false, 'upkeep');
        $csp = (string) rex_config::get('upkeep', 'csp_mode', '');
        if ('' !== $csp) {
            $rows[] = Ui::row('CSP', InfoCenter::backendUrl(['page' => 'upkeep']), '', 'lock', $csp, 'off' === $csp ? 'warning' : 'info');
        }

        return $this->wrapContent(Ui::list($rows) . Ui::actions([
            Ui::button(rex_i18n::rawMsg('info_center_upkeep_dashboard'), InfoCenter::backendUrl(['page' => 'upkeep']), 'shield', 'ghost'),
        ]));
    }

    /**
     * @param bool $warnWhenOn Wartungsmodus: an = Warnung; Schutzfunktion: aus = Warnung
     */
    private static function row(string $label, bool $active, bool $warnWhenOn, string $page): string
    {
        $warn = $warnWhenOn ? $active : !$active;

        return Ui::row(
            $label,
            InfoCenter::backendUrl(['page' => $page]),
            '',
            $warnWhenOn ? 'wrench' : 'shield',
            rex_i18n::rawMsg($active ? 'info_center_on' : 'info_center_off'),
            $warn ? 'warning' : 'online',
        );
    }
}
