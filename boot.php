<?php

namespace KLXM\InfoCenter;

use rex;
use rex_addon;
use rex_backend_login;
use rex_be_controller;
use rex_extension;
use rex_extension_point;
use rex_perm;
use rex_request;

/** @var rex_addon $this */

// Frontend: Session nur für eingeloggte Redakteure (Login-Cookie vorhanden) – sonst bekäme jeder Besucher ein Session-Cookie
if (rex::isFrontend() && 'cli' !== PHP_SAPI) {
    rex_backend_login::hasSession();
}

if (rex::isBackend()) {
    rex_perm::register('info_center[]');
    rex_perm::register('info_center[config]');
    rex_perm::register('info_center[recent_articles]');
}

$user = InfoCenter::user();
if (!InfoCenter::canUse($user)) {
    return;
}
if (rex::isFrontend() && !$this->getConfig('frontend', true)) {
    return;
}

$infoCenter = InfoCenter::getInstance();

// Mitgelieferte Widgets (Rechte prüfen die Widgets beim Rendern; global abschaltbar in den Einstellungen)
$infoCenter->registerWidget(new Widgets\ArticleWidget());
$infoCenter->registerWidget(new Widgets\TimeTrackerWidget());
if ($user->isAdmin()) {
    $infoCenter->registerWidget(new Widgets\UpkeepWidget());
    $infoCenter->registerWidget(new Widgets\StatsWidget());
    $infoCenter->registerWidget(new Widgets\SystemWidget());
}
if (Widgets\IssueTrackerWidget::isAvailableForUser($user)) {
    $infoCenter->registerWidget(new Widgets\IssueTrackerWidget());
}
$infoCenter->registerCustomWidgets();

// Ausgabe vor </body> – im Backend nicht in Popups und nicht bei PJAX-Teilantworten
rex_extension::register('OUTPUT_FILTER', static function (rex_extension_point $ep) use ($infoCenter) {
    if (rex_request::isPJAXRequest() || rex_request::isXmlHttpRequest()) {
        return null;
    }
    if (rex::isBackend()) {
        $page = rex_be_controller::getCurrentPageObject();
        if (!rex::getUser() || ($page && $page->isPopup()) || 'login' === rex_be_controller::getCurrentPage()) {
            return null;
        }
    }

    $content = (string) $ep->getSubject();
    $pos = strripos($content, '</body>');
    if (false === $pos) {
        return null;
    }

    $html = rex_extension::registerPoint(new rex_extension_point('INFO_CENTER_OUTPUT', $infoCenter->get()));
    if ('' === $html) {
        return null;
    }

    return substr($content, 0, $pos) . $html . substr($content, $pos);
}, rex_extension::LATE);
