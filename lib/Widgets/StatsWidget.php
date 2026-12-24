<?php

namespace KLXM\InfoCenter\Widgets;

use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Ui;
use rex_i18n;

/**
 * Kennzahlen der aktuellen Seite (nur Admins): Laufzeit bis zur Ausgabe, Speicher, Anfrage.
 */
class StatsWidget extends AbstractWidget
{
    protected bool $isolated = true;
    protected string $icon = 'chart';

    public function __construct()
    {
        parent::__construct();
        $this->title = rex_i18n::rawMsg('info_center_stats_title');
        $this->description = rex_i18n::rawMsg('info_center_stats_description');
    }

    public function render(): string
    {
        $user = InfoCenter::user();
        if (!$user || !$user->isAdmin()) {
            return '';
        }

        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $ms = (int) round((microtime(true) - $start) * 1000);
        $memory = memory_get_peak_usage(true);
        $limit = self::bytes((string) ini_get('memory_limit'));
        $memoryRatio = $limit > 0 ? $memory / $limit : 0;

        return $this->wrapContent(Ui::stats([
            ['label' => rex_i18n::rawMsg('info_center_stats_execution_time'), 'value' => $ms . ' ms', 'status' => $ms < 300 ? 'good' : ($ms < 1000 ? 'warning' : 'critical')],
            ['label' => rex_i18n::rawMsg('info_center_stats_peak_memory'), 'value' => self::format($memory), 'status' => $memoryRatio < .5 ? 'good' : ($memoryRatio < .8 ? 'warning' : 'critical')],
            ['label' => rex_i18n::rawMsg('info_center_stats_request'), 'value' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')],
        ]) . '<p class="ic-hint">' . rex_escape(rex_i18n::rawMsg('info_center_stats_hint')) . '</p>');
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ('' === $value || '-1' === $value) {
            return 0;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private static function format(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < 3) {
            $value /= 1024;
            ++$i;
        }

        return round($value, 1) . ' ' . $units[$i];
    }
}
