<?php

use KLXM\InfoCenter\ContextActions;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Preferences;
use KLXM\InfoCenter\Search;
use KLXM\InfoCenter\Tree;

/**
 * Gemeinsame Grundlage der Info-Center-APIs: nur für angemeldete Backend-Benutzer mit Zugriff aufs Info Center,
 * Antworten als JSON. Lesende APIs geben die Session früh frei, damit parallele Seitenaufrufe nicht warten (#23).
 */
abstract class rex_api_info_center_base extends rex_api_function
{
    protected $published = false;

    protected function user(): rex_user
    {
        $user = rex::getUser();
        if (!InfoCenter::canUse($user)) {
            $this->send(['success' => false, 'error' => 'forbidden'], 403);
        }
        /** @var rex_user $user */
        return $user;
    }

    /**
     * @param array<string, mixed> $data
     * @return never
     */
    protected function send(array $data, int $status = 200): never
    {
        rex_response::cleanOutputBuffers();
        if (200 !== $status) {
            rex_response::setStatus(403 === $status ? rex_response::HTTP_FORBIDDEN : rex_response::HTTP_BAD_REQUEST);
        }
        rex_response::setHeader('Cache-Control', 'no-store');
        rex_response::sendJson($data);
        exit;
    }

    /**
     * Session freigeben (nur nach allen Schreibzugriffen auf die Session aufrufen).
     */
    protected function releaseSession(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
    }
}

/**
 * Suche der Befehlspalette.
 */
class rex_api_info_center_search extends rex_api_info_center_base
{
    public function execute(): never
    {
        $user = $this->user();
        $term = mb_substr(trim(rex_request('q', 'string', '')), 0, 200);
        $scope = rex_request('scope', 'string', '');
        $scope = in_array($scope, Search::SCOPES, true) ? $scope : '';

        $search = new Search($user, $term, $scope, rex_request('clang', 'int', 0));
        $search->prepare();
        $this->releaseSession();

        $this->send(['success' => true, 'groups' => $search->run()]);
    }
}

/**
 * Strukturbaum: Kinder einer Kategorie (0 = oberste Ebene bzw. Mountpoints).
 */
class rex_api_info_center_tree extends rex_api_info_center_base
{
    public function execute(): never
    {
        $user = $this->user();
        $this->releaseSession();

        $tree = new Tree($user, rex_request('clang', 'int', 0));
        if ('' !== rex_request('path', 'string', '')) {
            $this->send(['success' => true, 'path' => $tree->path(rex_request('path', 'int', 0))]);
        }
        $q = trim(rex_request('q', 'string', ''));
        if ('' !== $q) {
            $this->send(['success' => true, 'items' => $tree->filter(mb_substr($q, 0, 100))]);
        }

        $this->send(['success' => true, 'items' => $tree->children(rex_request('category_id', 'int', 0))]);
    }
}

/**
 * Ein Widget nachladen (lazy oder nach dem Hinzufügen im Bearbeiten-Modus).
 */
class rex_api_info_center_widget extends rex_api_info_center_base
{
    public function execute(): never
    {
        $this->user();
        $id = rex_request('id', 'string', '');
        if ('frontend' === rex_request('ic_context', 'string', '')) {
            InfoCenter::setFrontendContext(true);
        }

        $infoCenter = InfoCenter::getInstance();
        // Eigene Listen-Widgets mit Sichtbarkeit „nur Frontend“ sind im Backend nicht registriert
        if (InfoCenter::isFrontendContext() && null === $infoCenter->getWidget($id)) {
            $infoCenter->registerCustomWidgets();
        }
        $widget = $infoCenter->getWidget($id);
        if (null === $widget || !$widget->isEnabled()) {
            $this->send(['success' => false, 'error' => 'not_found'], 400);
        }

        // keine releaseSession(): Widgets dürfen CSRF-Tokens erzeugen
        $this->send([
            'success' => true,
            'html' => InfoCenter::renderWidget($widget),
            'meta' => InfoCenter::meta($widget),
        ]);
    }
}

/**
 * Kontext-Aktionen nach einem PJAX-Seitenwechsel im Backend (aufgerufen mit den Parametern der Seite).
 */
class rex_api_info_center_context extends rex_api_info_center_base
{
    public function execute(): never
    {
        $user = $this->user();
        $context = new ContextActions($user);
        $article = InfoCenter::contextArticle();
        $this->send([
            'success' => true,
            'actions' => array_map(ContextActions::normalize(...), $context->getActions()),
            'subject' => $context->getSubject(),
            'article' => $article ? ['id' => $article->getId(), 'clang' => $article->getClangId(), 'category' => $article->getCategoryId()] : null,
        ]);
    }
}

/**
 * Persönliche Einstellungen speichern (Reihenfolge, ausgeblendete Widgets, Darstellung, Timetracker).
 */
class rex_api_info_center_prefs extends rex_api_info_center_base
{
    protected function requiresCsrfProtection(): bool
    {
        return true;
    }

    public function execute(): never
    {
        $user = $this->user();
        if ('post' !== rex_request_method()) {
            $this->send(['success' => false, 'error' => 'method'], 400);
        }
        $raw = rex_post('prefs', 'string', '');
        $values = json_decode($raw, true);
        if (!is_array($values) || strlen($raw) > 20000) {
            $this->send(['success' => false, 'error' => 'invalid'], 400);
        }

        $this->send(['success' => true, 'prefs' => Preferences::save($user, $values)]);
    }
}
