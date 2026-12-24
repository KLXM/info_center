# Info Center

Seitenleiste für REDAXO 5 – im Backend und für angemeldete Redakteure auch auf der Website.
Sie zeigt, was auf der aktuellen Seite zu tun ist, findet alles im System und lässt sich von jedem Benutzer
selbst zusammenstellen.

![Info Center auf der Website: oben „Artikel bearbeiten“, darunter Suche und Widgets](https://raw.githubusercontent.com/KLXM/info_center/assets/screenshots/frontend.png)

## Auf einen Blick

- **Aktionen zuerst:** Ganz oben steht, was gerade Sinn ergibt – auf der Website „Datensatz bearbeiten“
  (Seiten des url-AddOns) oder „Artikel bearbeiten“, dazu Struktur und Tabelle. Im Backend
  „Ansehen“ für den Artikel oder Datensatz, der gerade bearbeitet wird.
- **Suche wie eine Befehlspalette** (⌘K / Strg+K): Struktur, Medien, YForm-Datensätze, Backend-Seiten,
  Module, Templates und Benutzer – immer nur, was der Benutzer sehen darf. Favoriten, zuletzt Geöffnetes,
  Werkzeuge und Befehle.
- **Selbst zusammenstellen** („Anpassen“): Widgets ziehen, ausblenden, wieder hinzufügen; Breite, Seite und
  Darstellung wählen. Gespeichert je Benutzer.
- **Struktur-Baum** mit Filter, Sprachwahl und Tastatursteuerung – lädt erst beim Aufklappen. Bei mehreren
  YRewrite-Domains lässt er sich auf eine Domain beschränken; auf Wunsch folgt er der Domain der aktuellen Seite.
- **Zeiterfassung** nur bei Bedarf: über das Uhr-Symbol in der Kopfzeile ein- und ausblenden.
- **Unabhängig vom Layout:** Das Info Center liegt im Shadow DOM. Styles der Website oder des Backends wirken
  nicht hinein, seine Styles nicht hinaus.
- **Hell, dunkel oder automatisch**, ohne Glaseffekte; Tastaturkürzel für alles Wichtige.

## Aufbau

Die Kopfzeile trägt nur Symbole: Zeiterfassung, Darstellung, Anpassen, Wechsel ins Backend bzw. zur Website und
Schließen. Darunter schaltet ein Umschalter zwischen **Widgets** und **Struktur**. Im Reiter Struktur ersetzt der
Filter das Suchfeld und bleibt beim Scrollen oben; die Befehlspalette (⌘K) ist weiterhin erreichbar.

![Struktur-Reiter, Anpassen, eingeblendete Zeiterfassung und dunkle Darstellung](https://raw.githubusercontent.com/KLXM/info_center/assets/screenshots/panel-views.png)

Von links: Struktur mit Filter und Sprachwahl · Anpassen mit Breite, Darstellung, Seite und Widgets zum Ziehen ·
Zeiterfassung, über das Uhr-Symbol eingeblendet · dunkle Darstellung.

Im Backend zeigt das Info Center „Ansehen“ für den Artikel oder Datensatz, der gerade bearbeitet wird. Auf der
Strukturseite selbst gibt es keine Aktionsleiste.

![Info Center im Backend, dunkle Darstellung](https://raw.githubusercontent.com/KLXM/info_center/assets/screenshots/backend-dark.png)

## Voraussetzungen

- REDAXO ab 5.18, PHP ab 8.1
- Optional: YForm, url, YRewrite, issue_tracker, upkeep, media_manager

## Rechte

| Recht | Wirkung |
|---|---|
| `info_center[]` | Info Center anzeigen (Admins immer) |
| `info_center[config]` | Globale Einstellungen |
| `info_center[recent_articles]` | „Zuletzt bearbeitet“ zeigt Änderungen aller Benutzer, nicht nur eigene |

Alle Inhalte prüfen zusätzlich die Rechte des jeweiligen Bereichs (Struktur, Kategorien, Sprachen, Medien,
YForm-Tabellen, Benutzerverwaltung). Den Widget-Builder nutzen nur Admins.

## Bedienung

![Suche: Treffer aus Struktur, Backend-Seiten, Medien sowie Modulen und Templates](https://raw.githubusercontent.com/KLXM/info_center/assets/screenshots/search.png)

| Taste | Wirkung |
|---|---|
| ⌘K / Strg+K | Suche öffnen |
| Alt+I | Info Center ein/aus |
| Alt+E | Erste Aktion (z. B. „Artikel bearbeiten“) |
| Alt+D | Hell / Dunkel / Automatisch |
| Alt+T | Zeiterfassung ein/aus |
| Alt+B | Anpassen |
| ? | Alle Tastaturkürzel |
| Esc | Schließen |

In der Suche: ↑ ↓ auswählen, ↵ öffnen, ⌘↵ in neuem Tab, → weitere Aktionen, ⌘D Favorit, Tab wechselt den
Bereich. Präfixe grenzen ein: `a:` Struktur, `m:` Medien, `y:` Datensätze, `p:` Backend-Seiten,
`t:` Module und Templates, `u:` Benutzer, `f:` Favoriten, `>` Befehle. Eine Zahl findet die Artikel-ID.

Befehle (`>`): Darstellung, Zeiterfassung, Anpassen, neuer Artikel, Medien hochladen, Passwort erzeugen (`pw 20`),
Zeitstempel umrechnen (`ts 1735000000`), Blindtext (`blindtext 400`), REDAXO-Doku durchsuchen (`docs rex_sql`).
Für Admins zusätzlich Cache leeren, Benutzer anzeigen, Speicherbedarf der Medien, Systemlog und Benutzer
anlegen, sperren, entsperren oder Passwort zurücksetzen (mit Rückfrage). Die Suche rechnet außerdem
(`12*7`), wandelt Einheiten um (`24px`, `1.5rem`) und öffnet Adressen (`https://…`).

## Einstellungen

Unter *Info Center → Einstellungen* (Recht `info_center[config]`):

- Auf der Website anzeigen (nur für angemeldete Redakteure – Besucher sehen nichts und bekommen kein Cookie)
- Standard-Darstellung und -Seite
- Verfügbare Widgets: abgeschaltete Widgets stehen niemandem zur Verfügung

Alles Weitere legt jeder Benutzer im Info Center unter „Anpassen“ fest.

## Mitgelieferte Widgets

| Widget | Inhalt | Für |
|---|---|---|
| Artikel | Angaben zur aktuellen Seite, zuletzt bearbeitete Artikel | alle |
| Zeiterfassung | Arbeitszeit im Browser messen, heute und diese Woche | alle, bei Bedarf |
| Upkeep | Wartungsmodus, Einbruch- und Formularschutz, CSP | Admins |
| Performance | Laufzeit, Speicher, Abfragen der aktuellen Seite | Admins |
| System | Versionen, Datenbank, Debug/Safe Mode, Systembericht | Admins |
| Issue Tracker | „Problem mit dieser Seite melden“, mir zugewiesene Themen | mit issue_tracker |
| Eigene Listen | Datensätze einer Tabelle aus dem Widget-Builder | nach Tabellenrechten |

Weitere AddOns bringen eigene Widgets mit, z. B. matomo (Besuche je Domain), domain_sso (zwischen Domains
wechseln) und writeassist (Schreibhilfe).

## Widget-Builder

*Info Center → Widget-Builder* (Admins): Listen aus YForm-Tabellen mit Feldauswahl, Filter, Sortierung, Anzahl
und Verlinkung (YForm-Bearbeitung, url-AddOn, YRewrite oder eigene Adresse mit `{id}`). Filter dürfen keine
Unterabfragen oder mehrere Anweisungen enthalten; Benutzer- und YCom-Tabellen stehen nicht zur Auswahl.
Im Filter stehen Platzhalter wie `{TODAY}`, `{YESTERDAY}`, `{WEEK_START}`, `{MONTH_START}`, `{7_DAYS_AGO}`,
`{30_DAYS_AGO}` oder `{NOW_TIMESTAMP}` zur Verfügung.

## Für Entwickler

### Eigenes Widget

```php
use KLXM\InfoCenter\AbstractWidget;
use KLXM\InfoCenter\InfoCenter;
use KLXM\InfoCenter\Ui;

final class NewsWidget extends AbstractWidget
{
    protected string $id = 'news';
    protected bool $isolated = true;            // im Shadow DOM, nur Styles des Info Centers + eigene
    protected bool $supportsLazyLoading = true;  // erst beim Öffnen laden
    protected string $icon = 'list';             // siehe KLXM\InfoCenter\Icon::all()

    public function __construct()
    {
        parent::__construct();
        $this->title = 'News';
        $this->description = 'Die neuesten Meldungen';
    }

    public function render(): string
    {
        $rows = [];
        foreach (NewsRepository::latest(5) as $news) {
            $rows[] = Ui::row($news->title, InfoCenter::backendUrl(['page' => 'news', 'id' => $news->id]), $news->date, 'article');
        }

        return $this->wrapContent([] !== $rows ? Ui::list($rows) : Ui::empty('Keine News'));
    }

    public function getStylesheets(): array { return []; }   // eigene CSS-Dateien (im Shadow DOM)
    public function getScripts(): array { return []; }       // eigene Scripte (defer)
}

if (rex_addon::get('info_center')->isAvailable()) {
    rex_extension::register('PACKAGES_INCLUDED', static function () {
        if (InfoCenter::canUse(InfoCenter::user())) {
            InfoCenter::getInstance()->registerWidget(new NewsWidget());
        }
    });
}
```

- **Bausteine** (`KLXM\InfoCenter\Ui`): `button`, `list`/`row`, `iconLink`, `facts`, `stats`, `notice`, `empty`,
  `heading`, `actions` – alle Texte werden maskiert.
- **Adressen:** `InfoCenter::backendUrl([...])` liefert immer einen Pfad ab der Domain-Wurzel – nötig, weil das
  Info Center auch auf Website-Seiten läuft. `InfoCenter::isFrontendContext()` sagt, wo es gerade angezeigt wird.
- **Verhalten:** `InfoCenter.widget('news', (element, ctx) => { … })`. `ctx` bietet `fetchJson`, `toast`,
  `escape`, `config` und `root` (Shadow Root). Der Aufruf erfolgt auch für nachgeladene Widgets.
- **Ältere Widgets** (ohne `$isolated`) laufen weiter: Sie bleiben im normalen DOM der Seite und werden über
  einen Slot angezeigt; die CSS-Variablen von Version 2 (`--text-color`, `--widget-border` …) sind gesetzt.
  Kopf, Titel und Abstände bekommen sie vom Info Center, Zuklappen inklusive. Geprüft mit den Widget-Versionen
  vor der Umstellung von domain_sso, matomo, writeassist und uppy.

### Extension Points

| Extension Point | Subject | Parameter |
|---|---|---|
| `INFO_CENTER_CONTEXT_ACTIONS` | Liste der Aktionen (`id`, `label`, `url`, `icon`, `primary`, `newTab`) | `user`, `article`, `frontend` |
| `INFO_CENTER_SEARCH` | Ergebnisgruppen der Suche | `user`, `term`, `scope` |
| `INFO_CENTER_ARTICLE_METADATA` | Zusätzliche Angaben zur Seite (Bezeichnung => Text) | `article` |
| `INFO_CENTER_CONFIG` | Konfiguration für das Script | `user` |
| `INFO_CENTER_OUTPUT` | HTML des Info Centers (leer = nicht ausgeben) | – |

Beispiel: eigene Aktion für Seiten, die kein url-AddOn nutzen.

```php
rex_extension::register('INFO_CENTER_CONTEXT_ACTIONS', static function (rex_extension_point $ep) {
    $id = MyRouter::currentNewsId();
    if (!$ep->getParam('frontend') || !$id) {
        return null;
    }
    $actions = $ep->getSubject();
    array_unshift($actions, [
        'id' => 'news',
        'label' => 'News bearbeiten',
        'url' => \KLXM\InfoCenter\InfoCenter::backendUrl(['page' => 'news/edit', 'id' => $id]),
        'icon' => 'record',
        'primary' => true,
    ]);

    return $actions;
});
```

## Lizenz

MIT – siehe [LICENSE](LICENSE).

## Autor

Thomas Skerbis · [KLXM Crossmedia GmbH](https://klxm.de)
