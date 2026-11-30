# Page Export für Grav

Asynchroner Export einzelner veröffentlichter Grav-Seiten über **Gotenberg 8/9**.
Keine Änderungen am Theme erforderlich; noch keine Frontend-Schaltfläche.

## Installation

1. Diesen Ordner als `user/plugins/page-export` installieren.
2. Grav 2, das aktivierte `api`-Plugin und PHP mit cURL, DOM und Fileinfo bereitstellen.
3. Gotenberg intern betreiben und die Verbindung unter **Plugins → Page Export** konfigurieren.
4. PHP-CLI, `nohup` und erlaubtes `exec()` im Webprozess bereitstellen (siehe unten).
5. Nach Installation/Änderung von API-Routen Gravs Routen-Cache mit `bin/grav clear` leeren.

Beispiel für `user/config/plugins/page-export.yaml`:

```yaml
enabled: true
background:
  php_binary: '' # Automatisch erkennen oder absoluter PHP-CLI-Pfad
gotenberg:
  url: 'http://gotenberg:3000'
  username: ''
  password: ''
  connect_timeout: 5
  timeout: 60
queue:
  ttl: 900
  max_jobs: 100
  max_jobs_per_user: 5
  max_html_bytes: 10485760
  max_pdf_bytes: 52428800
pdf:
  stylesheets: []
```

URL und Zugangsdaten sind ausschließlich Betreiber-Konfiguration, keine API-Parameter.
HTTPS-Zertifikate werden überprüft; Redirects werden nicht verfolgt.
Gravs übliche umgebungsspezifische Konfigurationsmechanismen können verwendet werden.
Basic Auth nur über HTTPS oder ein geschütztes internes Netz verwenden.

## PDF-Layout und zusätzliche CSS-Dateien

Alle Optionen unter `pdf` sind auch unter **Plugins → Page Export** einstellbar.
Sie gelten global für neue Exporte und sind keine frei wählbaren API-Parameter.
Die Felder sind nach Papier/Seiten, Rändern, Darstellung/CSS, Dokumentstruktur,
Wartebedingungen und Fehlerbedingungen gruppiert.

**Alles ist optional:** Nicht gesetzte Felder, `null`, leere Texte und leere Listen
werden nicht an Gotenberg gesendet. Bei Ja/Nein-Feldern stehen
**Gotenberg-Standard**, **Ja** und **Nein** zur Wahl. Explizites `false` und
ein Rand von `0` werden dagegen übertragen. Das Basislayout erzwingt keine
`@page`-Größe und keine Seitenränder mehr. Ohne eigene Vorgaben gelten die
Standardwerte der installierten Gotenberg-Version (laut aktueller Dokumentation
Letter, Hochformat, Ränder 0.39in, Skalierung 1, kein Seitenhintergrund).
Bereits gespeicherte Betreiber-Einstellungen bleiben explizite Vorgaben;
zum Zurücksetzen die entsprechenden YAML-Schlüssel entfernen oder im Admin leeren.

Die Parameter orientieren sich an der
[Chromium-Dokumentation](https://gotenberg.dev/docs/chromium/convert-markdown).
Der Export verwendet weiterhin die HTML-Route, da Grav Markdown/Shortcodes
vorher im berechtigten Benutzerkontext rendert. Die Chromium-Druckparameter sind
für beide Routen vorgesehen. Die verlinkte Dokumentation beschreibt **Gotenberg 9**:
Insbesondere `native_pages`, `native_bookmarks`, `native_tagged_pdf`,
`emulated_media_features`, `wait_for_selector`, `wait_for_window_status` und
`fail_on_console_message_types` nur mit einem Dienst verwenden, der die jeweiligen
Parameternamen unterstützt. Es erfolgt keine automatische Versionsabfrage.

- **Papierformat:** `A0`–`A5`, `B4`, `B5`, `Letter`, `Legal`, `Tabloid` oder
  `custom`. Das Format wird für Gotenberg-8-Kompatibilität als Breite/Höhe
  übertragen. `width` und `height` können jeweils unabhängig davon eine
  Dimension überschreiben; `custom` allein setzt noch keine Maße.
  `landscape: true` aktiviert Querformat.
- **Längen:** `width`, `height` und Ränder akzeptieren `mm`, `cm`, `in`, `pt`,
  `px` oder `pc`, zum Beispiel `210mm` oder `8.5in`. Zahlen **ohne Einheit sind
  im Plugin weiterhin Millimeter**, anders als bei direkten Gotenberg-Aufrufen.
  Intern werden die Werte in Zoll umgerechnet. Höchstmaß: 2000mm;
  Seitenmaße müssen positiv sein.
- **Seitenränder:** `margin_top`, `margin_right`, `margin_bottom`, `margin_left`
  sind unabhängig optional, mindestens 0. Sie müssen zum gewählten Format passen.
- **Skalierung:** `scale` von 0.1 bis 2, beispielsweise `0.9` für 90 Prozent.
- **Hintergründe:** `print_background` druckt den Seitenhintergrund von `html`
  und `body`; `omit_background` entfernt den weißen Standardhintergrund.
  Für transparente PDFs laut Dokumentation beide aktivieren.
- **CSS-Seitengröße:** Bei `prefer_css_page_size: true` darf eine eigene
  `@page`-Regel die Seitengröße überschreiben. Bei `false` verwendet Chromium das
  konfigurierte Papierformat und passt CSS-Seiten gegebenenfalls daran an.
  CSS-`@page`-Seitenränder können unabhängig davon eigene Ränder vorgeben.
- **Seitenwahl:** `single_page` erzeugt eine Seite in Inhaltshöhe;
  `native_pages` wählt beispielsweise `'1-5, 8, 11-13'` aus.
- **Medien:** `emulated_media_type` ist `print` oder `screen`.
  `emulated_media_features` ist eine Zuordnung, beispielsweise
  `{prefers-color-scheme: dark}`.
- **Struktur:** `native_bookmarks` erzeugt Lesezeichen aus Überschriften und
  aktiviert laut Gotenberg zugleich Tags; `native_tagged_pdf` steuert die
  PDF-Struktur für Screenreader.
- **Warten:** `wait_delay` (z. B. `500ms`, `2s`), `wait_for_selector`,
  `wait_for_expression`, `wait_for_window_status`, `skip_network_idle_event`
  und `skip_network_almost_idle_event`. Für statische Snapshots meist unnötig.
  Die Bedingungen laufen gegen das Gotenberg-Zeitlimit; `wait_delay` muss kürzer
  sein. JavaScript wird durch diese Optionen **nicht aktiviert**.
- **Fehler:** `fail_on_http_status_codes`, `fail_on_resource_http_status_codes`,
  `ignore_resource_http_status_domains` und `fail_on_console_message_types`
  sind Listen, die als JSON übertragen werden. Konsolentypen: `log`, `debug`,
  `info`, `warning`, `error`, `assert`. Statuscodes sind 100–599; beispielsweise
  steht `499` für alle 4xx. `fail_on_resource_loading_failed` und
  `fail_on_console_exceptions` sind optionale Ja/Nein-Parameter.

Nicht durchgereicht werden beliebige Formfelder, Cookies, HTTP-Zugangsdaten,
`downloadFrom`, Archive oder `stages`. Netzwerk-/Dateizugriffe bleiben beschränkt,
und die Antwort muss weiterhin genau ein PDF sein. Separate Uploads für
`header.html`/`footer.html` sind derzeit nicht Teil dieser Konfiguration.

Beispiel für Theme-CSS und ein zusätzliches Drucklayout:

```yaml
pdf:
  format: A4
  landscape: false
  margin_top: 20
  margin_bottom: 20
  stylesheets:
    - 'theme://css/pdf.css'
    - 'user://assets/pdf-overrides.css'
```

```css
/* user/assets/pdf-overrides.css */
h1, h2, h3 { color: #1d3557; }
table { font-size: 8pt; }
.new-page { break-before: page; }
```

Die Dateien werden nach dem Basis-CSS und in Listenreihenfolge in den
HTML-Snapshot eingebettet; der Twig-Block `styles` folgt zuletzt. Erlaubt sind
lokale `.css`-Dateien aus Theme-, Plugin- und `user/assets`-Verzeichnissen über
`theme://`, `plugin://` oder `user://`. Fehlende/unzulässige Dateien führen zu
503, Größenüberschreitungen zu 413. CSS zählt zum HTML-Größenlimit.

Es erfolgen **keine HTTP-Downloads**, auch nicht für Stylesheets der normalen
Website. Relative `url(...)`-Verweise und `@import` werden nicht nachgeladen oder
automatisch eingebettet. Bilder/Schriften im CSS bei Bedarf als passende Data-URLs
bereitstellen; externe Ressourcen bleiben durch die Content Security Policy
gesperrt. CSS-Konfiguration ist vertrauenswürdiger Betreiber-Code und wird nicht
aus Seiteninhalten übernommen.

## Asynchroner Ablauf / kein PDF-Cache

```text
POST Auftrag → 202 + ID
                    ↓
       CLI-Prozess → Gotenberg → temporäres PDF
                    ↓
GET Status → ready → GET PDF → 200 application/pdf
```

Die Web-API kontaktiert Gotenberg **nicht** und wartet weder auf Konvertierung
noch Worker-Sperren. Beim POST werden Seitenrechte geprüft und Markdown/Shortcodes
im aktuellen Benutzerkontext in einen HTML-Snapshot gerendert. Diese lokale
Vorbereitung geschieht noch im Webrequest; die teure Chromium-/PDF-Konvertierung
findet ausschließlich in einem sofort gestarteten, abgekoppelten CLI-Prozess statt.
Der Webrequest wartet höchstens fünf Sekunden auf die Startbestätigung von
PHP/Grav, **nicht** auf die Konvertierung. Weder `onShutdown` noch
`fastcgi_finish_request()` werden verwendet.

Jeder POST erzeugt einen neuen Auftrag, auch für dieselbe Seite. Es gibt weder
PDF-Wiederverwendung noch einen synchronen Fallback. Eingabe, PDF und Status liegen
nur als kurzlebige Auftragsdateien in `user/data/page-export/` und werden spätestens
beim nächsten Auftrag oder Worker-Durchlauf nach Ablauf der TTL gelöscht. Ohne
weitere Aktivität erfolgt keine zeitgesteuerte Dateilöschung; abgelaufene Aufträge
sind trotzdem sofort nicht mehr abrufbar. Die TTL zählt ab
Auftragserstellung, einschließlich Wartezeit. Alle Antworten setzen `Cache-Control:
private, no-store`. Wiederholter Download desselben Auftrags ist innerhalb der TTL
möglich. Ein PDF ist ein Snapshot, keine Live-Ansicht späterer Seitenänderungen.

Das Spool-Verzeichnis enthält vertrauliche Inhalte: **`user/data/` muss im Webserver
gesperrt sein**, darf nicht per CDN ausgeliefert werden und sollte aus Backups
ausgeschlossen werden. Verzeichnisse werden mit 0700, Dateien mit 0600 erstellt.
Webprozess und CLI-Prozess müssen mit derselben UID arbeiten und dasselbe lokale
Dateisystem verwenden. Keine Unterstützung für verteilte/NFS-Queues.

## Sofortiger Hintergrundprozess

Jeder erfolgreiche POST startet genau diesen bestehenden CLI-Befehl für seinen
Auftrag, ohne dauerhaft laufenden Worker und ohne Scheduler:

```sh
/usr/bin/php bin/plugin page-export worker --once --job=<job-id> --env=<grav-umgebung>
```

Das Plugin erkennt PHP-CLI automatisch über Symfonys `PhpExecutableFinder`.
Bei Bedarf unter **PHP-CLI-Pfad** (`background.php_binary`) einen absoluten
Pfad setzen. Es muss ein CLI-Binary sein, nicht `php-fpm` oder `php-cgi`.
Die aktuelle Grav-Umgebung wird übergeben, damit dieselbe Konfiguration gilt.
CLI-PHP benötigt dieselben Erweiterungen wie Web-PHP.

Voraussetzungen sind ein POSIX-System mit `nohup`, freigegebenes PHP-`exec()`,
ein ausführbares PHP-CLI sowie Schreibrechte auf Gravs Daten- und Logverzeichnis.
Der Start erfolgt mit vollständig maskierten Argumenten aus dem Grav-Verzeichnis.
Alle Standard-Streams werden umgeleitet; `nohup` schützt vor SIGHUP. Hosting oder
Container müssen Kindprozesse nach Ende des Webrequests weiterlaufen lassen.
Ein Container-Neustart oder SIGKILL kann einen Export weiterhin abbrechen;
es gibt bewusst keinen automatischen Wiederholungs- oder Scheduler-Fallback.

Der CLI-Worker bestätigt seinen erfolgreichen Bootstrap über eine kurzlebige
Datei im Auftragsverzeichnis. Fehlt diese Bestätigung nach fünf Sekunden oder
schlägt der Start fehl, antwortet die API mit **503** und markiert den Auftrag als
`failed`, sofern er nicht inzwischen von einem Worker übernommen wurde.
Frühe PHP-/Grav-Startfehler landen in `logs/page-export-worker.log`.

Eine nicht blockierende Sperre je Auftrag verhindert Doppelverarbeitung.
Beim nächsten Status-/Downloadabruf oder manuellen Worker-Lauf wird ein freigegebener
`processing`-Auftrag als fehlgeschlagen markiert, nicht automatisch erneut
konvertiert. Ein neuer POST kann den Export wiederholen. Harte Konvertierungs- und
Größenlimits begrenzen belegte Ressourcen.

Für manuelle Diagnose im Grav-Hauptverzeichnis:

```sh
bin/plugin page-export worker --once --job=<job-id> --env=<grav-umgebung>
```

Ohne `--job` verarbeitet `--once` höchstens einen verfügbaren Auftrag.
Eine bisher eingerichtete systemd-/Supervisor-Instanz des Plugin-Workers wird
nicht mehr benötigt. Es wird kein Grav-Scheduler-Job mehr registriert.

### Logging / Diagnose bei `queued`

API und Hintergrundverarbeitung verwenden Gravs Logging-System (`$grav['log']`, normalerweise
`logs/grav.log`). Alle Meldungen beginnen mit `Page Export`; auftragsbezogene
Meldungen enthalten die Job-ID.

- **Debug:** HTML-Vorbereitung, Einreihen, Statusabfragen, Prozessstart mit PID,
  Startbestätigung, Worker-Start/-Ende,
  Queue-Prüfung, übersprungene Sperren und Konvertierungsschritte.
- **Info:** Start und Ende der Job-Verarbeitung, einschließlich Endstatus.
- **Error:** Konfigurations-, Queue-, Prozessstart-, Worker- und Konvertierungsfehler sowie
  erkannte Prozessabbrüche; Exceptions werden als Log-Kontext übergeben.

Gravs Standard-Dateilogger erfasst auch Debug-Meldungen. Bei einem angepassten
Log-Handler muss dessen Mindest-Level für die Diagnose auf `debug` stehen.

Bleibt ein Auftrag `queued`, im Grav-Hauptverzeichnis
`bin/plugin page-export worker --once --job=<job-id> --env=<grav-umgebung>`
unter derselben UID wie den Webprozess ausführen und die Logs anhand der Job-ID
prüfen. Bei Startfehlern zusätzlich `logs/page-export-worker.log`, PHP-CLI-Pfad,
`nohup`, `exec()` und Verzeichnisrechte prüfen.
Eine Meldung `job queued`
ohne anschließendes `job started` bedeutet, dass der Auftrag noch nicht zur
Verarbeitung übernommen wurde. Der API-Aufruf startet die CLI-Verarbeitung,
führt aber selbst keine Konvertierung aus.
HTML, PDF-Inhalte und Gotenberg-Zugangsdaten werden nicht gezielt protokolliert.

## API

Die folgenden Pfade sind relativ zum konfigurierten API-Präfix (normalerweise
`/api/v1`). Die Export-Endpunkte stehen immer auch anonymen Besuchern zur Verfügung,
ohne zusätzliche Freischaltung. Ein Frontend-Login genügt für zugängliche geschützte
Seiten; Backend-Rechte wie `api.access` oder `api.pages.read` sind nicht erforderlich.
Bei mitgesendeten API-Keys müssen die Scopes weiterhin `api.pages.read` erlauben.
Das API-Plugin übernimmt die optionale Authentifizierung und sein übliches Rate-Limit.
Die installierte API-Version muss `onApiCollectPublicRoutes` mit methodenbezogenen
Einträgen und optionaler Authentifizierung unterstützen.

Es werden ausschließlich veröffentlichte, aufrufbare Seiten exportiert.
Es gelten die Frontend-Zugriffsregeln aus `access:` im Seiten-Header, nicht die
Backend-Bearbeitungsrechte unter `permissions:`. Mit aktivem
Login-Dienst wird dessen `isUserAuthorizedForPage()` verwendet, einschließlich
zusätzlicher Autorisierungs-Hooks. Ohne Login-Dienst werden die Header-Regeln
ebenfalls geprüft (kein Freigabe-Fallback bei geschützten Seiten).

Unterstützt werden flache und verschachtelte Regeln sowie Berechtigungslisten,
mit Gravs ODER-Verknüpfung und expliziten `true`-/`false`-Werten. Die Auswertung
erfolgt über `user.authorize()`, einschließlich der Benutzergruppen. Bei
aktiviertem `plugins.login.parent_acl` bzw. `login.parent_acl` im Seiten-Header
werden ohne eigene Regeln die nächstgelegenen Elternregeln verwendet.
Fehlender Zugriff ergibt 403, auch wenn bereits ein fertiges PDF vorliegt.

Bei angemeldeten Benutzern ist ein Auftrag an den Benutzernamen gebunden.
Anonyme Aufträge sind an ein zufälliges, nur für Exporte verwendetes Browser-Cookie
(`page_export_owner`, HttpOnly, SameSite=Strict, bei HTTPS Secure) gebunden.
Status und Download benötigen dasselbe Cookie; andere Besucher bekommen auch mit
bekannter ID keinen Zugriff. Ohne Cookies ist der anonyme Abruf nicht möglich.
Das Cookie ist ein Sitzungscookie; es wird keine Grav-Anmeldung benötigt.
`queue.max_jobs_per_user` gilt für Gäste je Export-Cookie; das globale Queue-Limit
gilt weiterhin für alle. Gegen Cookie-Wechsel und gezielte Überlastung zusätzlich
ein IP-basiertes Rate-Limit am Reverse Proxy verwenden.

POST erfordert `Content-Type: application/json`. Browser-Anfragen mit fremdem
`Origin` oder `Sec-Fetch-Site: cross-site` werden als CSRF-Schutz abgelehnt,
auch wenn API-CORS die Herkunft ansonsten erlauben würde.

### Auftrag erstellen

```http
POST /api/v1/page-export
Content-Type: application/json

{"route":"/wissen/beispiel","lang":"de"}
```

`lang` ist optional. Es werden nur bekannte Grav-Sprachen akzeptiert.

```http
HTTP/1.1 202 Accepted
Retry-After: 2
Cache-Control: private, no-store, max-age=0

{"id":"32-stellige-hex-id","state":"queued","created_at":1795430000,"expires_at":1795430900}
```

Ungültige Eingaben: 400; zu große Inhalte: 413; belegte/volle Queue oder
Benutzerlimit: 429 mit `Retry-After`; ungültige Gotenberg-Konfiguration oder
fehlgeschlagener CLI-Prozessstart: 503.
Nicht vorhandene/nicht veröffentlichte Seiten: 404. Authentifizierungs- und
Berechtigungsfehler: 403. Fehlendes/fremdes Export-Cookie bei Status/Download: 404.

### Status

```http
GET /api/v1/page-export/jobs/{id}
```

Antwort mit `id`, `state`, `created_at`, `expires_at` und bei Fehlern `error`.
Zustände: `queued`, `processing`, `ready`, `failed`. Status-Polling stößt
**keine** Konvertierung an. Abgelaufene/fremde/unbekannte Aufträge: 404.
Seitenrechte werden bei **jedem** Status- und Downloadabruf erneut geprüft.

### PDF herunterladen

```http
GET /api/v1/page-export/jobs/{id}/pdf
```

- `ready`: 200, `Content-Type: application/pdf`, `Content-Disposition: attachment`
- noch nicht fertig: 202 mit Status-JSON und `Retry-After: 2`
- fehlgeschlagen: 409 mit Status-JSON; einen neuen Auftrag anlegen
- abgelaufen/fremd/unbekannt: 404

## Vorlagen und Inhalte

Die Plugin-Vorlagen `templates/pdf/base.html.twig` und `templates/pdf/page.html.twig`
lassen sich im aktiven Theme unter denselben Pfaden überschreiben. Sie sind
unabhängig vom Website-Layout. Verfügbar sind `page`, `export_content` (bereinigtes
HTML), `export_landscape` (ohne Vorgabe `false`) und `export_styles`
(eingebettetes Betreiber-CSS). `export_styles` mit `|raw` innerhalb eines
`<style>`-Elements ausgeben. `export_page_css` bleibt aus Kompatibilitätsgründen
vorhanden, ist aber leer: Papierformat und Ränder werden nur als optionale
Gotenberg-Formfelder übertragen. Alte Theme-Overrides mit festen `@page`-Regeln
bei Bedarf entfernen, damit sie die Gotenberg-Optionen nicht übersteuern.
Für Inhalte `export_content` verwenden, nicht erneut
`page.content` rendern. Vorlagen gelten als vertrauenswürdiger Betreiber-Code.
Das Basislayout enthält eine restriktive Content Security Policy.

Standard: Gotenberg-Papierformat, Titel, Beschreibung und Seiteninhalt, ohne Navigation. Tabs werden
mit ihren Beschriftungen untereinander angezeigt, Akkordeons und native Details
vollständig geöffnet. Kapitel exportieren zunächst nur ihren eigenen Inhalt,
**nicht** ihre Unterseiten oder deren Übersichten. Farben, Schriften und andere
Layoutdetails lassen sich über die zusätzlichen CSS-Dateien anpassen.
Kopf-/Fußzeilen und Seitenzahlen benötigen eigene Theme-Anpassungen.

Lokale PNG-, JPEG-, GIF- und WebP-Bilder werden als Data-URLs eingebettet
(höchstens 5 MiB je Bild). Erlaubt sind Dateien im eigenen Seitenordner, in
`user/images`, `user/assets` und Gravs Bildcache. Symlinks werden über `realpath()`
geprüft. Dateien aus Unterseiten sind nicht allein wegen ihrer Lage unterhalb
der Seite freigegeben. Externe Bilder, SVG und aktive Einbettungen werden nicht
geladen; nicht verfügbare Bilder erhalten einen Texthinweis. JavaScript, fremde
Stylesheets, Inline-Styles und Eventhandler aus Seiteninhalten werden entfernt.
Videos/iframes werden nicht exportiert. Bei komplexen Tabellen/Shortcodes die
Darstellung anhand repräsentativer Seiten prüfen.

**Gotenberg absichern:** Dienst nicht öffentlich exponieren, Chromium-JavaScript
deaktivieren (`--chromium-disable-javascript=true`) und ausgehende Netzwerkzugriffe
auf Infrastruktur-Ebene sperren. Das mitgelieferte Dokument benötigt kein Netz.
Keine Wiki-Cookies oder Benutzerzugangsdaten werden an Gotenberg weitergereicht.
Angepasste Twig-Vorlagen müssen diese Sicherheitsgrenzen ebenfalls erhalten.

## Tests

Ohne laufendes Grav oder zusätzliche Composer-Abhängigkeiten:

```sh
php tests/run.php
```

Die Tests verwenden API-Vertrags-Stubs und einen lokalen Gotenberg-Mock; zusätzlich
ist vor Produktivbetrieb ein Integrationstest mit der installierten API-Version,
geschützten Wiki-Seiten und einem echten Gotenberg-Dienst erforderlich.
