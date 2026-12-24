<?php

namespace KLXM\InfoCenter;

use rex;
use rex_addon;
use rex_i18n;

/**
 * Basisklasse für Widgets.
 *
 * Isolierte Widgets ({@see $isolated} = true) werden im Shadow DOM des Info Centers gerendert: dort wirken nur
 * die Styles des Info Centers (Bausteine siehe {@see Ui}) und die eigenen Stylesheets aus {@see getStylesheets()}.
 * Verhalten hängt ein Widget per Script an: `InfoCenter.widget('<id>', (element, ctx) => { … })`.
 *
 * Nicht isolierte Widgets (Standard, für ältere Widgets) bleiben im normalen DOM der Seite und werden über
 * einen Slot an ihrer Position angezeigt – Scripte, die mit `document.querySelector` arbeiten, laufen weiter.
 */
abstract class AbstractWidget implements WidgetInterface
{
    protected string $id;
    protected string $title;
    protected float $priority = 999;
    protected bool $enabled = true;
    /** @var array<string, mixed> */
    protected array $config = [];
    protected bool $supportsLazyLoading = false;

    /** Im Shadow DOM rendern (empfohlen) */
    protected bool $isolated = false;

    /** Symbol aus {@see Icon} */
    protected string $icon = 'widgets';

    /** Kurzbeschreibung für die Widget-Galerie */
    protected string $description = '';

    public function __construct()
    {
        $addon = rex_addon::get('info_center');
        $widgetConfig = $addon->getConfig('widgets', []);
        if (is_array($widgetConfig) && isset($widgetConfig[$this->getId()]) && is_array($widgetConfig[$this->getId()])) {
            $this->config = $widgetConfig[$this->getId()];
            $this->enabled = (bool) ($widgetConfig[$this->getId()]['enabled'] ?? true);
            if (isset($widgetConfig[$this->getId()]['prio'])) {
                $this->priority = (float) $widgetConfig[$this->getId()]['prio'];
            }
        }
    }

    public function getId(): string
    {
        if (!isset($this->id)) {
            $className = (new \ReflectionClass($this))->getShortName();
            $this->id = strtolower(str_replace('Widget', '', $className));
        }
        return $this->id;
    }

    public function getTitle(): string
    {
        if (!isset($this->title)) {
            $this->title = rex_i18n::rawMsg('info_center_widget_' . $this->getId() . '_title');
        }
        return $this->title;
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function isIsolated(): bool
    {
        return $this->isolated;
    }

    /**
     * Stylesheets, die im Shadow DOM geladen werden (nur bei isolierten Widgets).
     *
     * @return list<string> URLs
     */
    public function getStylesheets(): array
    {
        return [];
    }

    /**
     * Scripte, die mit dem Info Center geladen werden (defer).
     *
     * @return list<string> URLs
     */
    public function getScripts(): array
    {
        return [];
    }

    public function getPriority(): float
    {
        return $this->priority;
    }

    public function setPriority(float $priority): void
    {
        $this->priority = $priority;
    }

    public function isEnabled(): bool
    {
        $globalConfig = rex_addon::get('info_center')->getConfig('widgets', []);
        if (is_array($globalConfig) && isset($globalConfig[$this->getId()]['enabled'])) {
            return (bool) $globalConfig[$this->getId()]['enabled'];
        }

        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
        $addon = rex_addon::get('info_center');
        $widgetConfig = (array) $addon->getConfig('widgets', []);
        $widgetConfig[$this->getId()]['enabled'] = $enabled;
        $addon->setConfig('widgets', $widgetConfig);
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    public function setConfig(array $config): void
    {
        $this->config = array_merge($this->config, $config);
        $addon = rex_addon::get('info_center');
        $widgetConfig = (array) $addon->getConfig('widgets', []);
        $widgetConfig[$this->getId()] = array_merge((array) ($widgetConfig[$this->getId()] ?? []), $config);
        $addon->setConfig('widgets', $widgetConfig);
    }

    public function supportsLazyLoading(): bool
    {
        return $this->supportsLazyLoading;
    }

    public function getInitialContent(): string
    {
        return $this->render();
    }

    /**
     * Rahmen eines Widgets: Kopf mit Symbol und Titel, darunter der Inhalt.
     * Zuklappen, Ein-/Ausblenden und Sortieren ergänzt das Info Center selbst.
     */
    protected function wrapContent(string $content): string
    {
        return sprintf(
            '<section class="ic-widget info-center-widget" data-id="%1$s" data-lazy="%2$s" aria-labelledby="ic-w-%1$s">'
            . '<header class="ic-widget__head info-center-widget-header"><span class="ic-widget__icon">%3$s</span>'
            . '<h3 class="ic-widget__title info-center-widget-title" id="ic-w-%1$s">%4$s</h3></header>'
            . '<div class="ic-widget__body info-center-widget-content">%5$s</div></section>',
            rex_escape($this->getId()),
            $this->supportsLazyLoading() ? 'true' : 'false',
            $this->isolated ? Icon::get($this->getIcon()) : '',
            rex_escape($this->getTitle()),
            $content,
        );
    }

    /**
     * Frontend der Website (auch bei Aufrufen über die Widget-API für eine Frontend-Seite).
     */
    protected function isFrontendContext(): bool
    {
        return InfoCenter::isFrontendContext();
    }

    protected function isBackendContext(): bool
    {
        return !InfoCenter::isFrontendContext() && rex::isBackend();
    }

    abstract public function render(): string;
}
