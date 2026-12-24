<?php

namespace KLXM\InfoCenter;

use rex;
use rex_addon;
use rex_article;
use rex_backend_login;
use rex_be_controller;
use rex_category;
use rex_clang;
use rex_csrf_token;
use rex_extension;
use rex_extension_point;
use rex_i18n;
use rex_logger;
use rex_path;
use rex_url;
use rex_user;
use Throwable;

use function count;
use function in_array;
use function is_array;

/**
 * Info Center: Seitenleiste für Backend und Frontend.
 *
 * Die Leiste wird als Declarative Shadow DOM ausgegeben (<info-center><template shadowrootmode="open">…),
 * damit weder Website- noch Backend-Styles hineinwirken. Isolierte Widgets stehen im Shadow DOM,
 * ältere Widgets im normalen DOM der Seite (Slot), siehe {@see AbstractWidget}.
 */
class InfoCenter
{
    use \rex_singleton_trait;

    public const TIMETRACKER = 'timetracker';

    /** @var array<string, WidgetInterface> */
    private array $widgets = [];

    /** Wird von der Widget-API gesetzt, wenn ein Widget für eine Frontend-Seite nachgeladen wird */
    private static ?bool $frontendContext = null;
    private static ?rex_article $contextArticle = null;
    private static bool $contextArticleLoaded = false;

    /** @var list<string> zusätzliche Stylesheets im Shadow DOM */
    private array $stylesheets = [];
    /** @var list<string> zusätzliche Scripte */
    private array $scripts = [];

    /**
     * @return array<string, WidgetInterface>
     */
    public function getWidgets(): array
    {
        return $this->widgets;
    }

    public function getWidget(string $id): ?WidgetInterface
    {
        return $this->widgets[$id] ?? null;
    }

    public function registerWidget(WidgetInterface $widget): void
    {
        $this->widgets[$widget->getId()] = $widget;
    }

    public function unregisterWidget(string $id): void
    {
        unset($this->widgets[$id]);
    }

    /** Stylesheet, das im Shadow DOM geladen wird (z. B. für ein Widget) */
    public function addStylesheet(string $url): void
    {
        $this->stylesheets[] = $url;
    }

    /** Script, das mit dem Info Center geladen wird */
    public function addScript(string $url): void
    {
        $this->scripts[] = $url;
    }

    public function registerCustomWidgets(): void
    {
        $customWidgets = rex_addon::get('info_center')->getConfig('custom_widgets', []);
        if (!is_array($customWidgets)) {
            return;
        }
        foreach ($customWidgets as $widgetId => $config) {
            if (!is_array($config) || !($config['enabled'] ?? false)) {
                continue;
            }
            $visibility = $config['visibility'] ?? 'both';
            $show = 'both' === $visibility
                || ('backend' === $visibility && !self::isFrontendContext())
                || ('frontend' === $visibility && self::isFrontendContext());
            if (!$show) {
                continue;
            }
            try {
                $this->registerWidget(new Widgets\CustomListWidget((string) $widgetId, $config));
            } catch (Throwable $e) {
                rex_logger::logException($e);
            }
        }
    }

    // ---------------------------------------------------------------------------------------------------------
    // Kontext
    // ---------------------------------------------------------------------------------------------------------

    public static function setFrontendContext(bool $frontend): void
    {
        self::$frontendContext = $frontend;
    }

    public static function isFrontendContext(): bool
    {
        return self::$frontendContext ?? rex::isFrontend();
    }

    /**
     * Angemeldeter Backend-Benutzer (im Frontend über die Backend-Session).
     */
    public static function user(): ?rex_user
    {
        if (rex::isBackend()) {
            return rex::getUser();
        }
        if ('cli' === PHP_SAPI) {
            return null;
        }

        return rex_backend_login::createUser();
    }

    public static function canUse(?rex_user $user): bool
    {
        return null !== $user && ($user->isAdmin() || $user->hasPerm('info_center[]'));
    }

    /**
     * Artikel der aktuellen Seite: im Frontend der aufgerufene Artikel, im Backend der bearbeitete,
     * bei der Widget-API der übergebene (ic_article / ic_clang).
     */
    public static function contextArticle(): ?rex_article
    {
        if (self::$contextArticleLoaded) {
            return self::$contextArticle;
        }
        self::$contextArticleLoaded = true;

        $article = null;
        if (rex::isFrontend()) {
            $article = rex_article::getCurrent();
        } else {
            $clang = rex_request('ic_clang', 'int', rex_request('clang', 'int', 0));
            $clang = rex_clang::exists($clang) ? $clang : rex_clang::getStartId();
            $id = rex_request('ic_article', 'int', 0);
            if ($id <= 0) {
                $id = rex_request('article_id', 'int', 0) ?: rex_request('category_id', 'int', 0);
            }
            if ($id > 0) {
                $article = rex_article::get($id, $clang);
            }
        }

        return self::$contextArticle = $article instanceof rex_article ? $article : null;
    }

    /**
     * Absoluter Pfad zum Backend-Controller – auch im Frontend, wo rex_url relativ zur Website-Wurzel ist.
     *
     * @param array<string, string|int> $params
     */
    public static function backendUrl(array $params = []): string
    {
        $query = [] === $params ? '' : '?' . str_replace(['%2F', '%5B', '%5D'], ['/', '[', ']'], http_build_query($params, '', '&'));
        // Immer ab der Domain-Wurzel: Widgets, die per API im Backend gerendert werden, landen auch auf Website-Seiten
        if (rex::isBackend()) {
            return Search::abs(rex_url::backendController()) . $query;
        }

        return self::absolute(rex_url::backendController()) . $query;
    }

    /**
     * Relative URL (./assets/…, ./redaxo/…) im Frontend in einen absoluten Pfad wandeln.
     */
    public static function absolute(string $url): string
    {
        if (!rex::isFrontend() || preg_match('#^(https?:)?//|^/#', $url)) {
            return $url;
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');

        return $dir . '/' . preg_replace('#^(\./)+#', '', $url);
    }

    /**
     * CSRF-Token für Aufrufe des Backend-Controllers. REDAXO trennt Tokens nach Backend/Frontend –
     * im Frontend wird der Token daher im Namensraum des Backends erzeugt.
     */
    public static function backendToken(string $name): string
    {
        if (rex::isBackend()) {
            return rex_csrf_token::factory($name)->getValue();
        }
        rex::setProperty('redaxo', true);
        try {
            return rex_csrf_token::factory($name)->getValue();
        } finally {
            rex::setProperty('redaxo', false);
        }
    }

    public static function asset(string $file): string
    {
        $addon = rex_addon::get('info_center');
        $mtime = @filemtime(rex_path::addonAssets('info_center', $file));

        return self::absolute($addon->getAssetsUrl($file)) . ($mtime ? '?buster=' . $mtime : '');
    }

    /**
     * API-Adresse mit Token.
     */
    public static function apiUrl(string $api, bool $withToken = true): string
    {
        $params = ['rex-api-call' => 'info_center_' . $api];
        if ($withToken) {
            $params['_csrf_token'] = self::backendToken('rex_api_info_center_' . $api);
        }

        return self::backendUrl($params);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Ausgabe
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Sichtbare Widgets in der Reihenfolge des Benutzers (ohne Timetracker).
     *
     * @param array{order: list<string>, hidden: list<string>} $prefs
     * @return array<string, WidgetInterface>
     */
    public function orderedWidgets(array $prefs): array
    {
        $widgets = array_filter($this->widgets, static fn (WidgetInterface $w) => self::TIMETRACKER !== $w->getId() && $w->isEnabled());
        uasort($widgets, static fn (WidgetInterface $a, WidgetInterface $b) => $a->getPriority() <=> $b->getPriority());

        $ordered = [];
        foreach ($prefs['order'] as $id) {
            if (isset($widgets[$id])) {
                $ordered[$id] = $widgets[$id];
            }
        }

        return $ordered + $widgets;
    }

    public function get(): string
    {
        $user = self::user();
        if (!self::canUse($user)) {
            return '';
        }
        /** @var rex_user $user */
        $prefs = Preferences::get($user);
        $frontend = self::isFrontendContext();

        $context = new ContextActions($user);
        $actions = array_map(ContextActions::normalize(...), $context->getActions());

        // Widgets rendern: isolierte im Shadow DOM, ältere im Light DOM (Slot)
        $shadowWidgets = '';
        $lightWidgets = '';
        $hasLegacy = false;
        $gallery = [];
        $stylesheets = $this->stylesheets;
        $scripts = $this->scripts;

        foreach ($this->orderedWidgets($prefs) as $id => $widget) {
            $isolated = $widget instanceof AbstractWidget && $widget->isIsolated();
            $lazy = $widget->supportsLazyLoading();
            $hidden = in_array($id, $prefs['hidden'], true);
            $meta = self::meta($widget);
            $meta['hidden'] = $hidden;
            $gallery[] = $meta;

            $hasLegacy = $hasLegacy || (!$isolated && !$lazy);
            if ($widget instanceof AbstractWidget) {
                $stylesheets = array_merge($stylesheets, $widget->getStylesheets());
                $scripts = array_merge($scripts, $widget->getScripts());
            }
            if ($hidden) {
                continue;
            }

            $html = $lazy ? self::placeholder($widget) : self::renderWidget($widget);
            if ('' === trim($html)) {
                continue;
            }
            if ($isolated || $lazy) {
                $shadowWidgets .= $html;
            } else {
                $slot = 'w-' . $id;
                $shadowWidgets .= '<slot name="' . rex_escape($slot) . '" data-slot-for="' . rex_escape($id) . '"></slot>';
                $lightWidgets .= '<div slot="' . rex_escape($slot) . '" class="info-center-legacy" data-id="' . rex_escape($id) . '">' . $html . '</div>';
            }
        }

        // Timetracker: nur wenn global erlaubt, eingeblendet über die Symbolleiste
        $timetracker = $this->widgets[self::TIMETRACKER] ?? null;
        $timetrackerHtml = '';
        if ($timetracker && $timetracker->isEnabled()) {
            $timetrackerHtml = '<div class="ic-timetracker" data-ic-timetracker' . ($prefs['timetracker'] ? '' : ' hidden') . '>' . self::renderWidget($timetracker) . '</div>';
        }

        $config = $this->config($user, $prefs, $gallery, $actions, null !== $timetracker && $timetracker->isEnabled(), $frontend);

        $links = '<link rel="stylesheet" href="' . rex_escape(self::asset('css/info-center.css')) . '">';
        foreach (array_unique($stylesheets) as $url) {
            $links .= '<link rel="stylesheet" href="' . rex_escape(self::absolute($url)) . '">';
        }

        $subject = $context->getSubject();
        $html = '<info-center id="info-center" class="info-center-host" data-side="' . $prefs['side'] . '">'
            . '<template shadowrootmode="open">' . $links
            . '<script type="application/json" data-ic-config>' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>'
            . '<div class="ic" hidden data-theme="' . $prefs['theme'] . '" data-width="' . $prefs['width'] . '" data-side="' . $prefs['side'] . '" data-context="' . ($frontend ? 'frontend' : 'backend') . '">'
            . $this->launcher($actions, $frontend)
            . (null !== $timetracker && $timetracker->isEnabled() ? $this->miniTimetracker() : '')
            . '<aside class="ic-panel" id="ic-panel" aria-label="' . rex_escape(rex_i18n::rawMsg('info_center_title')) . '" data-open="false">'
            . $this->header($user, $subject, $frontend, null !== $timetracker && $timetracker->isEnabled(), $prefs)
            . $this->actionBar($actions)
            . '<div class="ic-searchbar" data-ic-searchbar' . ('structure' === $prefs['tab'] ? ' hidden' : '') . '><button type="button" class="ic-searchbar__btn" data-ic-cmd="search">' . Icon::get('search') . '<span>' . rex_escape(rex_i18n::rawMsg('info_center_js_search_placeholder') . ' …') . '</span><kbd data-ic-kbd="mod+k"></kbd></button></div>'
            . '<div class="ic-body">'
            . '<section class="ic-pane" data-ic-pane="widgets" role="tabpanel"' . ('widgets' === $prefs['tab'] ? '' : ' hidden') . '>'
            . $timetrackerHtml
            . '<div class="ic-widgets" data-ic-widgets>' . $shadowWidgets . '</div>'
            . '<div class="ic-gallery" data-ic-gallery hidden></div>'
            . '</section>'
            . '<section class="ic-pane" data-ic-pane="structure" role="tabpanel"' . ('structure' === $prefs['tab'] ? '' : ' hidden') . '><div class="ic-tree" data-ic-tree></div></section>'
            . '</div>'
            . '</aside>'
            . '<div class="ic-palette" data-ic-palette hidden></div>'
            . '<div class="ic-toast" data-ic-toast role="status" aria-live="polite"></div>'
            . '</div>'
            . '</template>'
            . $lightWidgets
            . '</info-center>';

        // Ältere Widgets im normalen DOM: Kopf und Abstände wie bei isolierten Widgets
        $tags = $hasLegacy ? '<link rel="stylesheet" href="' . rex_escape(self::asset('css/info-center-legacy.css')) . '">' : '';
        $tags .= '<script src="' . rex_escape(self::asset('js/info-center.js')) . '" defer></script>';
        foreach (array_unique($scripts) as $url) {
            $tags .= '<script src="' . rex_escape(self::absolute($url)) . '" defer></script>';
        }

        return $html . $tags;
    }

    /**
     * Ein Widget sicher rendern (Fehler eines Widgets dürfen die Seite nicht stören).
     */
    public static function renderWidget(WidgetInterface $widget): string
    {
        try {
            return $widget->render();
        } catch (Throwable $e) {
            rex_logger::logException($e);
            return '';
        }
    }

    private static function placeholder(WidgetInterface $widget): string
    {
        $icon = $widget instanceof AbstractWidget ? $widget->getIcon() : 'widgets';

        return '<section class="ic-widget is-loading" data-id="' . rex_escape($widget->getId()) . '" data-lazy="true" data-isolated="' . ($widget instanceof AbstractWidget && $widget->isIsolated() ? 'true' : 'false') . '">'
            . '<header class="ic-widget__head"><span class="ic-widget__icon">' . Icon::get($icon) . '</span><h3 class="ic-widget__title">' . rex_escape($widget->getTitle()) . '</h3></header>'
            . '<div class="ic-widget__body"><div class="ic-skeleton"><span></span><span></span><span></span></div></div></section>';
    }

    /**
     * @return array{id: string, title: string, icon: string, description: string, lazy: bool, isolated: bool}
     */
    public static function meta(WidgetInterface $widget): array
    {
        $isAbstract = $widget instanceof AbstractWidget;

        return [
            'id' => $widget->getId(),
            'title' => strip_tags($widget->getTitle()),
            'icon' => $isAbstract && Icon::has($widget->getIcon()) ? $widget->getIcon() : 'widgets',
            'description' => $isAbstract ? $widget->getDescription() : '',
            'lazy' => $widget->supportsLazyLoading(),
            'isolated' => $isAbstract && $widget->isIsolated(),
        ];
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    private function launcher(array $actions, bool $frontend): string
    {
        $edit = $frontend && [] !== array_filter($actions, static fn ($a) => $a['primary']);

        return '<button type="button" class="ic-launcher" data-ic-cmd="toggle" aria-controls="ic-panel" aria-expanded="false" title="' . rex_escape(rex_i18n::rawMsg('info_center_toggle')) . '">'
            . '<span class="ic-launcher__icon">' . Icon::get($edit ? 'edit' : 'dashboard') . '</span>'
            . '<span class="ic-sr">' . rex_escape(rex_i18n::rawMsg('info_center_toggle')) . '</span></button>';
    }

    /**
     * Kleine Anzeige der laufenden Zeiterfassung unter dem Griff (nur bei geschlossenem Info Center).
     */
    private function miniTimetracker(): string
    {
        $btn = static fn (string $cmd, string $icon, string $label): string => '<button type="button" class="ic-mini__btn" data-tt="' . $cmd . '" title="' . rex_escape($label) . '" aria-label="' . rex_escape($label) . '">' . Icon::get($icon) . '</button>';

        return '<div class="ic-mini" data-ic-mini role="group" aria-label="' . rex_escape(rex_i18n::rawMsg('info_center_timetracker_title')) . '" hidden>'
            . '<button type="button" class="ic-mini__time" data-ic-cmd="toggle" title="' . rex_escape(rex_i18n::rawMsg('info_center_toggle')) . '"><span class="ic-mini__dot" aria-hidden="true"></span><span data-tt-time>00:00:00</span></button>'
            . $btn('start', 'play', rex_i18n::rawMsg('info_center_tt_start'))
            . $btn('pause', 'pause', rex_i18n::rawMsg('info_center_tt_pause'))
            . $btn('stop', 'stop', rex_i18n::rawMsg('info_center_tt_stop'))
            . '</div>';
    }

    /**
     * @param array{type: string, title: string, meta: string, online: ?bool} $subject
     * @param array{theme: string, timetracker: bool, tab: string} $prefs
     */
    private function header(rex_user $user, array $subject, bool $frontend, bool $timetracker, array $prefs): string
    {
        $title = '' !== $subject['title'] ? $subject['title'] : rex_i18n::rawMsg('info_center_title');
        $status = null === $subject['online'] ? '' : '<span class="ic-dot ' . ($subject['online'] ? 'is-online' : 'is-offline') . '" title="' . rex_escape(rex_i18n::rawMsg($subject['online'] ? 'info_center_status_online' : 'info_center_status_offline')) . '"></span>';

        $tools = '';
        if ($timetracker) {
            $tools .= $this->tool('timer', 'timetracker', rex_i18n::rawMsg('info_center_timetracker_toggle'), 'alt+t', ' aria-pressed="' . ($prefs['timetracker'] ? 'true' : 'false') . '"');
        }
        $tools .= $this->tool('contrast', 'theme', rex_i18n::rawMsg('info_center_theme_toggle'), 'alt+d');
        $tools .= $this->tool('sliders', 'customize', rex_i18n::rawMsg('info_center_customize'), 'alt+b', ' aria-pressed="false"');
        if ($frontend) {
            $tools .= '<a class="ic-tool" href="' . rex_escape(self::backendUrl()) . '" title="' . rex_escape(rex_i18n::rawMsg('info_center_goto_backend')) . '">' . Icon::get('backend') . '</a>';
        } else {
            $tools .= '<a class="ic-tool" href="' . rex_escape(self::absoluteFrontend()) . '" target="_blank" rel="noopener" title="' . rex_escape(rex_i18n::rawMsg('info_center_goto_frontend')) . '">' . Icon::get('globe') . '</a>';
        }
        $tools .= $this->tool('close', 'close', rex_i18n::rawMsg('info_center_close'), 'esc');

        $tooltip = trim($title . ('' !== $subject['meta'] ? ' · ' . $subject['meta'] : ''));

        return '<header class="ic-head">'
            . '<div class="ic-head__bar">'
            . '<div class="ic-head__title" data-ic-subject title="' . rex_escape($tooltip) . '">' . $status
            . '<span class="ic-head__label">' . rex_escape(rex_i18n::rawMsg($frontend ? 'info_center_context_frontend' : 'info_center_context_backend')) . '</span></div>'
            . '<div class="ic-head__tools">' . $tools . '</div></div>'
            . '<div class="ic-pill" role="tablist" aria-label="' . rex_escape(rex_i18n::rawMsg('info_center_view')) . '">'
            . $this->tab('widgets', 'widgets', rex_i18n::rawMsg('info_center_widgets_tab'), $prefs['tab'])
            . $this->tab('structure', 'tree', rex_i18n::rawMsg('info_center_structure_title'), $prefs['tab'])
            . '</div></header>';
    }

    private function tab(string $tab, string $icon, string $label, string $current): string
    {
        return '<button type="button" role="tab" class="ic-pill__btn" data-ic-tab="' . $tab . '" aria-selected="' . ($tab === $current ? 'true' : 'false') . '">' . Icon::get($icon) . '<span>' . rex_escape($label) . '</span></button>';
    }

    private function tool(string $icon, string $cmd, string $label, string $kbd = '', string $extra = ''): string
    {
        return '<button type="button" class="ic-tool" data-ic-cmd="' . $cmd . '" title="' . rex_escape($label) . '" aria-label="' . rex_escape($label) . '"' . ('' !== $kbd ? ' data-ic-hint="' . rex_escape($kbd) . '"' : '') . $extra . '>' . Icon::get($icon) . '</button>';
    }

    /**
     * Kontext-Aktionen: Hauptaktionen groß, weitere als Symbol.
     *
     * @param list<array{id: string, label: string, url: string, icon: string, primary: bool, newTab: bool}> $actions
     */
    private function actionBar(array $actions): string
    {
        $primary = '';
        $secondary = '';
        foreach ($actions as $action) {
            $attrs = ' href="' . rex_escape($action['url']) . '" data-ic-action="' . rex_escape($action['id']) . '"' . ($action['newTab'] ? ' target="_blank" rel="noopener"' : '');
            if ($action['primary']) {
                $primary .= '<a class="ic-btn ic-btn--primary ic-btn--lg"' . $attrs . '>' . Icon::get($action['icon']) . '<span>' . rex_escape($action['label']) . '</span></a>';
            } else {
                $secondary .= '<a class="ic-btn ic-btn--default"' . $attrs . ' title="' . rex_escape($action['label']) . '">' . Icon::get($action['icon']) . '<span>' . rex_escape($action['label']) . '</span></a>';
            }
        }

        return '<div class="ic-actionbar" data-ic-actions' . ('' === $primary . $secondary ? ' hidden' : '') . '>'
            . ('' !== $primary ? '<div class="ic-actionbar__primary">' . $primary . '</div>' : '')
            . ('' !== $secondary ? '<div class="ic-actionbar__secondary">' . $secondary . '</div>' : '')
            . '</div>';
    }

    private static function absoluteFrontend(): string
    {
        $article = self::contextArticle();
        if ($article && rex_request('article_id', 'int', 0) > 0) {
            return $article->getUrl();
        }

        // Strukturseite einer Kategorie: deren Startartikel
        $categoryId = rex_request('category_id', 'int', 0);
        if ($categoryId > 0 && str_starts_with((string) rex_be_controller::getCurrentPage(), 'structure')) {
            $category = rex_category::get($categoryId, rex_clang::getCurrentId());
            if ($category && $category->getStartArticle()) {
                return $category->getUrl();
            }
        }

        // Sonst Startseite der aktuellen Domain (YRewrite) bzw. der Website. Nicht index.php:
        // mit YRewrite ist /index.php keine gültige Adresse (404).
        if (rex_addon::get('yrewrite')->isAvailable()) {
            $domain = \rex_yrewrite::getCurrentDomain() ?? \rex_yrewrite::getDefaultDomain();
            if ($domain instanceof \rex_yrewrite_domain && '' !== $domain->getHost() && 'default' !== $domain->getName()) {
                return $domain->getUrl();
            }
        }
        $start = rex_article::getSiteStart();
        if ($start) {
            return $start->getUrl();
        }

        return rex_url::frontend();
    }

    /**
     * Artikel-Kontext für das Script (auch nach PJAX-Wechseln).
     *
     * @return array{id: int, clang: int, category: int, domain: int}|null
     */
    public static function articleData(?rex_article $article): ?array
    {
        if (!$article) {
            return null;
        }

        return ['id' => $article->getId(), 'clang' => $article->getClangId(), 'category' => $article->getCategoryId(), 'domain' => Tree::domainOf($article)];
    }

    /**
     * Domains für den Filter im Struktur-Reiter, nur wenn es mehr als eine gibt.
     *
     * @return list<array{id: int, name: string, mount: int}>
     */
    private static function treeDomains(rex_user $user): array
    {
        $domains = (new Tree($user, rex_clang::getCurrentId()))->domains();

        return count($domains) > 1 ? $domains : [];
    }

    /**
     * Daten für das Script.
     *
     * @param array<string, mixed> $prefs
     * @param list<array<string, mixed>> $gallery
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>
     */
    private function config(rex_user $user, array $prefs, array $gallery, array $actions, bool $timetracker, bool $frontend): array
    {
        $article = self::contextArticle();
        $clangs = [];
        foreach (rex_clang::getAll() as $clang) {
            $clangs[] = ['id' => $clang->getId(), 'code' => $clang->getCode(), 'name' => $clang->getName()];
        }

        $config = [
            'context' => $frontend ? 'frontend' : 'backend',
            'article' => self::articleData($article),
            'clang' => $article ? $article->getClangId() : rex_clang::getCurrentId(),
            'clangs' => $clangs,
            'domains' => $frontend ? [] : self::treeDomains($user),
            'user' => ['id' => (int) $user->getId(), 'admin' => $user->isAdmin(), 'name' => (string) ($user->getName() ?: $user->getLogin())],
            'prefs' => $prefs,
            'widgets' => $gallery,
            'actions' => $actions,
            'timetracker' => $timetracker,
            'api' => [
                'search' => self::apiUrl('search', false),
                'tree' => self::apiUrl('tree', false),
                'widget' => self::apiUrl('widget', false),
                'context' => 'info_center_context',
                'prefs' => self::apiUrl('prefs'),
            ],
            'links' => [
                'backend' => self::backendUrl(),
                'frontend' => self::absolute(rex_url::frontendController()),
                'settings' => $user->isAdmin() || $user->hasPerm('info_center[config]') ? self::backendUrl(['page' => 'info_center/config']) : '',
            ],
            'icons' => Icon::all(),
            'i18n' => self::i18n(),
        ];
        if ($user->isAdmin()) {
            $config['api']['command'] = self::apiUrl('admin_command');
        }

        /** @var array<string, mixed> */
        return rex_extension::registerPoint(new rex_extension_point('INFO_CENTER_CONFIG', $config, ['user' => $user]));
    }

    /**
     * Texte für das Script.
     *
     * @return array<string, string>
     */
    private static function i18n(): array
    {
        $keys = [
            'search_placeholder', 'search_hint', 'search_no_results', 'search_loading', 'search_error', 'search_recent',
            'search_favorites', 'search_commands', 'search_scope_all', 'search_open_new_tab', 'search_more_actions', 'search_favorite_add', 'search_favorite_remove',
            'group_articles', 'group_categories', 'group_media', 'group_pages', 'group_modules', 'group_templates', 'group_users', 'group_records', 'group_commands', 'group_tools',
            'offline', 'customize', 'customize_done', 'customize_hidden', 'customize_add', 'customize_remove', 'customize_drag', 'customize_empty',
            'collapse', 'expand', 'saved', 'error', 'copied', 'shortcuts', 'shortcut_search', 'shortcut_toggle', 'shortcut_edit', 'shortcut_theme',
            'shortcut_timetracker', 'shortcut_help', 'shortcut_close', 'shortcut_navigate', 'shortcut_open', 'shortcut_scope', 'shortcut_favorite',
            'theme_auto', 'theme_light', 'theme_dark', 'width', 'tree_loading', 'tree_empty', 'tree_filter', 'tree_domain', 'tree_domain_all', 'tree_domain_auto', 'tree_domain_auto_on', 'tree_domain_auto_off', 'timetracker_on', 'timetracker_off',
            'cmd_clearcache', 'cmd_clearcache_done', 'cmd_users', 'cmd_mediasize', 'cmd_log', 'cmd_password', 'cmd_timestamp', 'cmd_blindtext',
            'cmd_calc', 'cmd_px', 'cmd_docs', 'cmd_url', 'cmd_new_article', 'cmd_upload', 'cmd_run', 'cmd_user_create', 'cmd_user_disable',
            'cmd_user_enable', 'cmd_passwd', 'cmd_copy_hint', 'cmd_confirm', 'cmd_back', 'actions_more', 'customize_short', 'side', 'title', 'theme', 'settings',
            'tt_ready', 'tt_running', 'tt_paused',
        ];
        $texts = [];
        foreach ($keys as $key) {
            $texts[$key] = rex_i18n::rawMsg('info_center_js_' . $key);
        }

        return $texts;
    }
}
