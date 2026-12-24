<?php

namespace KLXM\InfoCenter\Widgets;

use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Ui;
use rex;
use rex_i18n;
use rex_sql;

/**
 * System (nur Admins): Versionen, Datenbank, Links zu Systembericht und Log.
 */
class SystemWidget extends AbstractWidget
{
    protected bool $isolated = true;
    protected string $icon = 'server';

    public function __construct()
    {
        parent::__construct();
        $this->title = rex_i18n::rawMsg('info_center_system_title');
        $this->description = rex_i18n::rawMsg('info_center_system_description');
    }

    public function render(): string
    {
        $user = InfoCenter::user();
        if (!$user || !$user->isAdmin()) {
            return '';
        }

        $db = (array) (rex::getProperty('db')[1] ?? []);
        $content = Ui::facts([
            'REDAXO' => rex::getVersion(),
            'PHP' => PHP_VERSION,
            rex_i18n::rawMsg('info_center_database') => rex_sql::getServerVersion() . ' · ' . (string) ($db['name'] ?? ''),
            rex_i18n::rawMsg('info_center_system_debug') => rex::isDebugMode() ? rex_i18n::rawMsg('info_center_on') : rex_i18n::rawMsg('info_center_off'),
            rex_i18n::rawMsg('info_center_system_safe_mode') => rex::isSafeMode() ? rex_i18n::rawMsg('info_center_on') : rex_i18n::rawMsg('info_center_off'),
        ]);

        $content .= Ui::actions([
            Ui::button(rex_i18n::rawMsg('info_center_system_settings'), InfoCenter::backendUrl(['page' => 'system/settings']), 'settings', 'ghost'),
            Ui::button(rex_i18n::rawMsg('info_center_system_report'), InfoCenter::backendUrl(['page' => 'system/report/html']), 'list', 'ghost'),
            Ui::button(rex_i18n::rawMsg('info_center_system_log'), InfoCenter::backendUrl(['page' => 'system/log/redaxo']), 'history', 'ghost'),
        ]);

        return $this->wrapContent($content);
    }
}
