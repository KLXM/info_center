<?php

namespace KLXM\InfoCenter\Widgets;

use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\Icon;
use KLXM\InfoCenter\InfoCenter;
use rex_i18n;

/**
 * Timetracker: misst die Arbeitszeit im Browser (localStorage, keine Server-Aufrufe).
 * Erscheint nur, wenn der Benutzer ihn über die Symbolleiste einblendet.
 */
class TimeTrackerWidget extends AbstractWidget
{
    protected bool $isolated = true;
    protected string $icon = 'timer';

    public function __construct()
    {
        parent::__construct();
        $this->title = rex_i18n::rawMsg('info_center_timetracker_title');
        $this->description = rex_i18n::rawMsg('info_center_timetracker_description');
    }

    public function render(): string
    {
        $user = InfoCenter::user();
        $name = $user ? (string) ($user->getName() ?: $user->getLogin()) : '';
        $hour = (int) date('G');
        $greeting = match (true) {
            $hour >= 5 && $hour < 12 => 'info_center_timetracker_good_morning',
            $hour >= 12 && $hour < 18 => 'info_center_timetracker_good_afternoon',
            $hour >= 18 && $hour < 22 => 'info_center_timetracker_good_evening',
            default => 'info_center_timetracker_good_night',
        };

        $button = static fn (string $action, string $icon, string $label, bool $disabled = false): string => '<button type="button" class="ic-btn ic-btn--default" data-tt="' . $action . '" title="' . rex_escape($label) . '"' . ($disabled ? ' disabled' : '') . '>' . Icon::get($icon) . '<span>' . rex_escape(rex_i18n::rawMsg('info_center_tt_' . $action)) . '</span></button>';

        $content = '<div class="ic-tt" data-ic-tt data-user="' . (int) ($user?->getId() ?? 0) . '">'
            . '<p class="ic-tt__greeting">' . rex_escape(sprintf(rex_i18n::rawMsg($greeting), $name)) . '</p>'
            . '<div class="ic-tt__clock"><span class="ic-tt__time" data-tt-time>00:00:00</span><span class="ic-tt__state" data-tt-state>' . rex_escape(rex_i18n::rawMsg('info_center_timetracker_ready')) . '</span></div>'
            . '<div class="ic-tt__controls">'
            . $button('start', 'play', rex_i18n::rawMsg('info_center_timetracker_start'))
            . $button('pause', 'pause', rex_i18n::rawMsg('info_center_timetracker_pause'), true)
            . $button('stop', 'stop', rex_i18n::rawMsg('info_center_timetracker_stop'), true)
            . '</div>'
            . '<dl class="ic-facts ic-tt__stats"><div><dt>' . rex_escape(rex_i18n::rawMsg('info_center_timetracker_today')) . '</dt><dd data-tt-today>00:00</dd></div>'
            . '<div><dt>' . rex_escape(rex_i18n::rawMsg('info_center_timetracker_week')) . '</dt><dd data-tt-week>00:00</dd></div></dl>'
            . '</div>';

        return $this->wrapContent($content);
    }
}
