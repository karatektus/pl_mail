<!-- translated-from: CLIENT_DEVELOPMENT.md sha1:e2c9d71569c7066cfe141392f3f87229105adfbc -->
# Einen Client für plMail bauen

Alles, was eine Entwicklerin (oder ein Agent) braucht, um einen *neuen* plMail-Client zu schreiben
— eine native iOS- oder Android-App, eine Desktop-App, ein CLI, ein weiteres Web-Frontend —, ohne
vorher die gesamte Symfony-Codebasis zu lesen.

Es geht um drei Dinge, in dieser Reihenfolge:

1. **Was plMail ist**, und die Entwurfsphilosophie, die ein Client übernehmen sollte.
2. **Wie es aussehen und sich anfühlen soll** — das visuelle System, die Layoutregeln, die
   Bewegung, die Texte.
3. **Wie es sich verhält, und über welche API** — JMAP, Authentifizierung, Push, Blobs, Suche.

Zum Installieren und Betreiben des Servers siehe [README.md](../README.md). Zur Entwicklung am
*Server* siehe [CONTRIBUTING.md](../CONTRIBUTING.md). Dieses Dokument setzt voraus, dass der
Server bereits irgendwo läuft.

---

## 0. Lies das zuerst: der Server wird aktiv weiterentwickelt

**plMail wird aktiv weiterentwickelt, und die Serverseite steht für die Bedürfnisse deines
Clients vollständig zur Disposition.** Dieses Dokument beschreibt, was es *heute* gibt. Es ist
eine Momentaufnahme, kein festgeschriebener Vertrag, und einiges, was hier als nicht vorhanden
aufgeführt ist, fehlt nur deshalb, weil es bisher niemand gebraucht hat.

Wenn du also gegen eine Wand läufst — eine fehlende JMAP-Methode, ein Endpunkt, der ein von dir
benötigtes Feld nicht herausgibt, ein Konzept, das in der Datenbank lebt und nicht in der API,
ein für Mobilgeräte falsch gesetztes Limit:

> **Frag nach. Bau nichts drumherum.**
>
> Den Endpunkt, die Methode, das Feld oder die Herstellererweiterung zu ergänzen ist ein völlig
> normaler Ausgang und meistens der *richtige*. Eine clientseitige Umgehung, die fehlendes
> Serververhalten nachbaut, ist fast immer die falsche Antwort: Sie dupliziert Logik, die an eine
> Stelle gehört, sie läuft von der Web-Oberfläche weg, und sie wird still und leise tragend.

Konkret: **halt inne und frag nach, bevor du**

- Serverlogik clientseitig neu implementierst, weil die API sie nicht herausgibt;
- die HTML-/Turbo-Stream-Routen scrapest oder fernsteuerst, weil JMAP etwas nicht hat;
- aggressiv pollst, um eine fehlende Methode zur Änderungsverfolgung auszugleichen;
- lokalen Zustand erfindest (eigene Keywords, Schatten-Flags, nur lokale Label), der nicht
  zurückwandern kann;
- etwas so denormalisierst oder cachest, dass es kaputtginge, wenn der Server es später
  ordentlich täte.

Was dieses Dokument als **nicht implementiert** kennzeichnet — `Email/queryChanges`,
Anchor-Paging, JWT-Ausgabe, eine kontoübergreifende
vereinigte Abfrage — sind allesamt *Kandidaten für den Bau*, keine dauerhaften Einschränkungen.
Bring den Bedarf beim Maintainer zur Sprache und entscheidet gemeinsam, ob er in den Server oder
in den Client gehört.

**Der Kalender war genau dafür das Beispiel, und er ist jetzt das Beispiel dafür, dass es
funktioniert.** In diesem Abschnitt stand früher, es gebe keine JMAP-Kalender-API und ein `using`
mit einem Kalender-URN werde rundheraus abgelehnt. Es gibt sie: `Calendar/get`,
`CalendarEvent/get`, `CalendarEvent/query` und `CalendarEvent/set`, unter
`urn:ietf:params:jmap:calendars` in der Form des Entwurfs, ausgewiesen in `Capability::SUPPORTED` und aus dem Konto
bedient, dem der jeweilige Kalender gehört — einem Mail-Konto, einer Verbindung (`c<id>`) oder `local`;
lies jedes Konto, das die Capability ausweist. Siehe [JMAP](internals/jmap.md) zu den ID-Räumen und den zwei Dingen, die
Menschen überraschen — eine `CalendarEvent`-ID ist die *Serie* und nicht eine datierte
Termininstanz, und `CalendarEvent/query` verlangt ein Zeitfenster.

Wenn du etwas baust, das Termine will, **sag es** — die Speicherung ist genau deshalb schon
JSCalendar, damit die API JSCalendar sein kann, und der Zuschnitt der Methoden (`Calendar/get`,
`CalendarEvent/query`, `/changes` gegen den bestehenden `StateManager`) steht fest. Zwei Dinge
solltest du wissen, bevor du fragst:

- JMAP for Calendars ist noch ein **Entwurf** der IETF, und plMail folgt ihm unter seinem eigenen
  URN, `urn:ietf:params:jmap:calendars`. Ein Hersteller-URN `urn:plmail:params:jmap:calendars` in
  plMails eigener Form ist mit #879 weggefallen. Ändert sich der Entwurf, ändern sich Server und
  Apps mit.
- Lies `calendar_event.jscalendar` **nicht** über irgendeinen Seitenkanal, und baue Serienregeln
  nicht clientseitig nach. Termininstanzen werden serverseitig bis zu einem begrenzten Horizont
  materialisiert, und das aus guten Gründen (ein unbegrenztes `FREQ=DAILY` hat keine letzte
  Instanz); ein Client, der Regeln selbst expandiert, wird an Zeitumstellungen und bei
  überschriebenen Instanzen von der Web-Oberfläche abweichen.

**Und die zweite Hälfte dieses Versprechens gibt es jetzt.** „Expandiere Serienregeln nicht
selbst" war eine Anweisung ohne günstigen Weg, ihr zu folgen: Eine eingeklappte
`CalendarEvent/query` benennt eine Serie, ohne zu sagen, an welchen Tagen sie liegt — einen Monat
zu zeichnen hieß also eine Abfrage pro Tag. Schick `expandRecurrences: true`, und dieselbe
Abfrage antwortet mit einem Eintrag je *Termininstanz*, nach Beginn sortiert, wobei
`position`/`limit`/`total` Instanzen zählen — eine Abfrage für den Monat. Jede Instanz-ID lautet
`<eventId>_<recurrenceId>`, z. B. `42_20260304T090000Z`; **behandle sie als opak**, gib sie direkt
an `CalendarEvent/get` (die übliche `#ids`-Paarung funktioniert) und lies `start` und
`recurrenceId` vom Objekt statt aus der ID. Einmalige Termine behalten ihre schlichte Serien-ID,
und ohne das Argument oder mit `false` hat sich an der Antwort nichts geändert.
`CalendarEvent/set` nimmt keine Instanz-ID an und sagt das auch; `seriesId` am Objekt ist die ID,
über die du schreibst. Die vollständige Form, samt dem, was eine expandierte Abfrage verweigert
und warum, steht in [JMAP](internals/jmap.md).

**Ein Termin mit Videoanruf trägt `plmail.org:onlineMeeting`** (#1038), die Daten, die die
Karte „Onlinebesprechung" im Web zeichnet, auf dem Server gelesen, damit keine App Einladungen
selbst auswertet: `{ provider, joinUrl, meetingId, passcode, conferenceId, dialIns: [{ number,
telUri, place }], links: [{ label, url }], description }`. `provider` ist `teams`, `zoom`, `meet`,
`webex`, `goto`, `jitsi`, `nextcloud` oder `other`; `telUri` wählt sich direkt in den Anruf ein;
`description` ist, was der Organisator geschrieben hat, ohne den Teams-/Meet-/Zoom-Textblock —
zeig sie anstelle der normalen `description`, die der volle Text bleibt. Ohne Anruf fehlt die
Eigenschaft ganz (nicht null), und sie wird vom Server gesetzt: Zurückgeschickt bei einem
Schreibvorgang ändert sie nichts.

Daraus folgt: **Wenn du hier etwas Überraschendes liest, gleiche es mit dem Code ab, bevor du
darum herum entwirfst.** `src/Jmap/` ist die maßgebliche Quelle, und sie bewegt sich.

---

## 1. Das Produkt

### Was plMail ist

plMail ist ein **selbstgehosteter Mail-Client**. Er läuft auf einer Maschine, die der Nutzerin
gehört — ein NAS, ein Heimserver, ein kleiner VPS —, verbindet sich mit den Postfächern, die sie
ohnehin hat (IMAP, Gmail, Outlook/Microsoft 365), und synchronisiert jede Nachricht in eine
lokale PostgreSQL-Datenbank.

Er ist nachdrücklich **kein Mailserver**. Er nimmt keine Mail aus der Außenwelt entgegen, hostet
keine Domain und betreibt kein MX. Er ist die *Client-Schicht*: eine Oberfläche, ein Suchfeld,
ein Satz Label über so viele Anbieter hinweg, wie die Nutzerin hat.

### Was das für deine App bedeutet

Drei Konsequenzen treiben fast jede clientseitige Entscheidung:

**Der Server ist die maßgebliche Quelle, und er ist schnell.** Die Mail liegt bereits in
Postgres, indiziert, zu Konversationen gebündelt und volltextdurchsuchbar. Deine App sollte keine
konkurrierende Sync-Engine gegen Gmail oder IMAP bauen — sie spricht mit plMail, und plMail
spricht mit den Anbietern. Ein Client, der am Server vorbeigreift, bricht das
Ein-Datenbank-Versprechen, auf dem das ganze Produkt steht.

**Der Server ist *der Server der Nutzerin*.** Er kann im heimischen LAN stehen, hinter Tailscale
oder an einer langsamen ADSL-Leitung. Er kann kurz unerreichbar sein, wenn das NAS neu startet.
Nimm an: schwankende, mitunter hohe Latenz, gelegentlich selbstsignierte Zertifikate oder solche
von einer privaten CA, kein CDN, kein globales Anycast und ein einzelner PHP-Worker-Pool, den ein
sich schlecht benehmender Client tatsächlich erschöpfen kann. Cache großzügig, polle selten,
verfalle sanft, und geh nie in eine Endlosschleife.

**Mehrere Konten sind der Normalfall, nicht der Randfall.** Eine Nutzerin mit einem
dienstlichen Gmail, einem privaten IMAP und einem Outlook-Konto ist die Zielgruppe. Der
vereinigte Posteingang ist die Standardansicht. Jeder Bildschirm deiner App sollte zuerst für
mehrere Konten entworfen sein und erst danach für eines.

### Entwurfsphilosophie

Die Server-Codebasis ist ungewöhnlich meinungsstark, und die Meinungen sind es wert, übernommen
zu werden, denn sie sind es, die das Produkt stimmig wirken lassen.

- **Gmail ist das Vokabular, nicht die Ästhetik.** Label statt Ordner. Konversationen statt
  Nachrichten. Ein einziges Suchfeld mit den Operatoren `from:`/`is:`/`has:`. Wer von Gmail
  kommt, soll keine neuen Substantive lernen müssen. Aber das *Aussehen* ist plMails eigenes —
  weicher, ruhiger, mehr einstellbar.
- **Alles ist themebar, und das Theme gehört der Nutzerin.** Farbe, Dichte, Eckenradius,
  Transluzenz, Hintergrund — alles von der Nutzerin gesetzt, alles serverseitig synchronisiert.
  Ein Client, der seine Palette fest verdrahtet, ist falsch. Siehe [§2](#2-aussehen-und-verhalten).
- **Label sind das Konzept für die Nutzerin; Postfächer sind Installationstechnik.**
  IMAP-Ordner existieren als Sync-Infrastruktur. Die Nutzerin sieht Label, und eine Nachricht kann
  mehrere tragen. Zeig keine Ordner.
- **Nichts wird je endgültig gelöscht.** „Löschen" heißt „in den Papierkorb verschieben". Der
  Server hat überhaupt keinen Pfad zum endgültigen Löschen — eine Zeile zu löschen verwürfe die
  lokale Kopie einer Mail, die der Anbieter weiterhin hält. Deine destruktive Oberfläche sollte
  „Papierkorb" sagen und rückgängig zu machen sein.
- **Kommentare erklären das *Warum*, und deine Oberfläche sollte es auch.** Der Servercode ist
  voll von „das sieht seltsam aus, weil X uns gebissen hat". Nimm diesen Geist mit in leere
  Zustände und Fehlermeldungen: Sag, was passiert ist und was die Nutzerin tun kann, nie bloß
  „Fehler".
- **Zuerst lokal, dann der Anbieter.** Aktionen wirken lokal und pflanzen sich dann nach außen zu
  Gmail/IMAP/Graph fort. Deine Oberfläche darf und soll optimistisch sein.

### Vorbilder im Repository

Bevor du einen Bildschirm erfindest, sieh dir an, wie die Web-Oberfläche es macht. Die
lehrreichsten Dateien:

| Was | Wo |
|---|---|
| Design-Tokens, Utilities, Theme-Blöcke | [assets/styles/app.css](../assets/styles/app.css) |
| Die App-Hülle (Viewport, PWA, Theme-Bootstrapping) | [templates/\_layout/app.html.twig](../templates/_layout/app.html.twig) |
| Der Aufbau einer Listenzeile | [templates/\_partials/\_thread\_row.html.twig](../templates/_partials/_thread_row.html.twig) |
| Verhalten Liste ⇄ Lesebereich auf Mobilgeräten | [assets/controllers/mail/mail\_pane\_controller.js](../assets/controllers/mail/mail_pane_controller.js) |
| Schublade / Icon-Leiste der Seitenleiste | [assets/controllers/ui/sidebar\_drawer\_controller.js](../assets/controllers/ui/sidebar_drawer_controller.js) |
| Screenshots vom echten Ding | [docs/screenshots/](screenshots/) |

---

## 2. Aussehen und Verhalten

### Das Erscheinungsmodell mit zwei Achsen

plMail trennt **Theme** (die Palette) von **Layout** (die Behandlung). Jedes Theme lässt sich mit
jedem Layout kombinieren. Über beiden liegen numerische Regler, die die Nutzerin einzeln
überschreiben kann.

**Theme** — [`App\Domain\Enum\Theme\Theme`](../src/Domain/Enum/Theme/Theme.php)

| Theme | Fläche | Schrift | Akzent | Dunkel? |
|---|---|---|---|---|
| `system` | folgt dem Betriebssystem | — | `#2563eb` | folgt dem Betriebssystem |
| `light` | `#ffffff` | `#27272a` | `#2563eb` | nein |
| `dark` | `#111827` | `#f4f4f5` | `#3b82f6` | ja |
| `nord` | `#2e3440` | `#eceff4` | `#88c0d0` | ja |
| `dusk` | `#1e1b2e` | `#ede9fe` | `#a78bfa` | ja |
| `solar` | `#fdf6e3` | `#586e75` | `#b58900` | nein |

**Layout** — [`App\Domain\Enum\Theme\Layout`](../src/Domain/Enum/Theme/Layout.php)

| Layout | Radius | Flächenunschärfe | Flächen-Alpha | Charakter |
|---|---|---|---|---|
| `flat` (Standard) | 0.75rem | 0 | 1.0 | Die Rahmenelemente sitzen direkt auf dem Hintergrund; eine deckende Inhaltskarte. |
| `boxed` | 1.0rem | 24px | 0.7 | Alles ist eine schwebende, transluzente Karte über dem Hintergrund. |

Ein Layout auszuwählen *setzt* die Regler unten vor; danach kann die Nutzerin jeden einzeln
überschreiben.

**Dichte** — [`App\Domain\Enum\Theme\Density`](../src/Domain/Enum/Theme/Density.php)

| Dichte | Zeilenabstand (block) | Abstand |
|---|---|---|
| `comfortable` (Standard) | 0.5rem | 0.75rem |
| `cosy` | 0.375rem | 0.5rem |
| `compact` | 0.25rem | 0.375rem |
| `dense` | 0.1875rem | 0.25rem |

**Regler der Nutzerin** — die maßgebliche Liste samt Begrenzungen steht in
[`Appearance`](../src/Entity/Embeddable/Appearance.php):

| Feld | Typ | Bereich | Bedeutung |
|---|---|---|---|
| `accent` | hex | `#rrggbb` | Akzentfarbe. Standard `#2563eb`. |
| `paneAlpha` | float | 0.15 – 1.0 | Deckkraft der Flächen des Gerüsts: Seitenleiste, Kopfleiste, Hauptbereich, Kalender. |
| `popoverAlpha` | float | 0.5 – 1.0 | Deckkraft der Flächen, die darüber schweben: Schreibfenster, Dialoge, Menüs, Hinweise. Die Untergrenze liegt absichtlich höher — wo sich beide überlagern, multiplizieren sich die Durchsichtigkeiten. Vorgabe 1.0. |
| `paneBlur` | int | 0 – 60 | Hintergrundunschärfe in px. |
| `radius` | float | 0.0 – 2.0 | Eckenradius in rem, *nur für Flächen*. |
| `scrimAlpha` | float | 0.0 – 0.7 | Schwarzer Schleier über einem eigenen Hintergrundbild. |
| `inkColor` / `inkMuted` / `inkFaint` | hex\|null | — | Überschreibungen der Textfarbe. |
| `mainTint` / `mainAlpha` | hex\|null / float\|null | — | Tönung und Deckkraft speziell der Hauptinhaltsfläche. |
| `backgroundKind` | enum | `theme` \| `preset` \| `solid` \| `custom` | Woher der App-Hintergrund kommt. |
| `backgroundPreset` / `backgroundSolid` / `backgroundFile` | — | — | Der gewählte Hintergrund. |
| `logoStyle` | enum, **nur lesbar** | eines aus `logoStyles` | Die Farbgebung, in der die „pl"-Marke erscheint. |
| `logoMotif` | enum, **nur lesbar** | eines aus `logoMotifs` | Welches Symbol das Logo ist: die pl-Marke (`pl`) oder eines von neun Motiven. |
| `logoPaint` | enum, **nur lesbar** | `original` oder eines aus `logoStyles` | Worin dieses Symbol gemalt ist: sein eigener Entwurf oder eine Farbgebung. Für `pl` immer eine Farbgebung. |

`Appearance::toArray()` ist das Exportformat (versioniert, `version: 1`), `applyArray()` der
Import. Die Web-Oberfläche lässt Nutzerinnen das als Datei exportieren und importieren.

Dieselbe Capability trägt einen Boolean, der keine Appearance-Eigenschaft ist: **`inboxTabs`**.
Eine Nutzerin kann die Kategorie-Tabs des Posteingangs ausschalten und möchte dann eine einzige
Liste. `Thread.category` wird so oder so geliefert, weil Mail im Hintergrund weiter einsortiert
wird — an der Kategorie lässt sich das also nicht ablesen. Zeichnest du Tabs daraus, zeichne keine,
wenn `inboxTabs` `false` ist. Hier ist der Wert, wie das kompakte `appearance` daneben, ein
Hinweis, der in einer gecachten Session veraltet sein kann. `Appearance/get` liefert den aktuellen
Wert als Eigenschaft `inboxTabs` des Singletons, und `Appearance/set` ändert ihn (ein
JSON-Boolean). Es ist derselbe Schalter wie „Tabs im Posteingang“ im Web, gespeichert bei
den Kategorie-Einstellungen statt bei der Appearance, und Umschalten verschiebt keine Mail zwischen
Kategorien.

### Posteingangs-Tabs (`urn:plmail:params:jmap:inboxtabs`)

Die Tabs so, wie die Nutzerin sie eingerichtet hat: welche eingebauten Kategorien an sind, die Tabs,
die sie selbst angelegt hat, und die Reihenfolge aller. Angekündigt oben in der Session und an jedem
Konto; jedes Konto antwortet mit derselben Liste.

- **`InboxTab/get`** (`accountId` nötig) listet jeden Tab, ausgeschaltet oder nicht. Ein InboxTab ist
  `{ id, name, builtIn, isEnabled, sortOrder }`. `id` ist der Tab-Schlüssel — eine eingebaute
  Kategorie (`primary`, `social`, `promotions`, `updates`, `forums`) oder `c` und eine Zahl für einen
  eigenen. `name` ist bei eingebauten null; die benennst du in deiner eigenen Sprache.
  `isEnabled: false` ist ein ausgeschalteter eingebauter Tab: Lass ihn aus der Leiste weg.
  `sortOrder` ist die Reihenfolge der Leiste; Allgemein ist immer 0.
- **`InboxTab/changes`** ist das übliche /changes, und ein Push-`StateChange` trägt einen
  `InboxTab`-State. Ein Umsortieren meldet jeden Tab als geändert.
- **`Thread.inboxTab`** ist der Tab, in dem das Web die Konversation zeigt: ein eigener, die
  eingebaute Kategorie oder `primary`, wenn diese Kategorie ausgeschaltet ist. Zeichne daraus und
  nicht aus `Thread.category`, wenn du die Capability kennst.
- **`Email/query` `threadInboxTab: "<key>"`** listet genau, was das Web in diesem Tab listet. Ein
  ausgeschalteter Tab trifft nichts; ein ungültiger Schlüssel ist `invalidArguments`.
- **`Thread/set` `{ "inboxTab": "<key>" }`** legt die Konversation in einen Tab, angeheftet, wie ein
  Drag im Web. Ein Tab, den die Nutzerin nicht hat, kommt in `notUpdated` mit `invalidProperties`
  zurück.

- **`InboxTab/set`** (`accountId` nötig, jedes Konto) ist Einstellungen → Kategorien. `create`
  nimmt einen `name` und legt einen eigenen Tab an. `update` setzt `name` eines eigenen, `isEnabled`
  eines eingebauten (aus verschiebt seine Mail nach Primary und sortiert das Postfach auf einem
  Worker neu, wie der Schalter im Web) und `sortOrder` jedes Tabs außer Primary, der zuerst und an
  bleibt; ein verschobener Tab landet an dieser Stelle, die anderen behalten ihre Reihenfolge um ihn
  herum. `destroy` entfernt einen eigenen und sortiert seine Mail neu; ein eingebauter ist
  `forbidden`. Eine Ablehnung, die das Web als Meldung zeigt (ein leerer oder vergebener Name), kommt
  als `invalidProperties` mit dieser Meldung als `description` zurück, in der Sprache der Nutzerin:
  Zeig sie so, wie sie ist.

`Thread.category` und `threadCategory` sind unverändert, und `inboxTabs` in den
[Einstellungen](#einstellungen-urnplmailparamsjmappreferences) sagt, ob überhaupt Tabs gezeichnet
werden.

### Sammel-Posteingänge (`urn:plmail:params:jmap:unifiedinboxes`)

Die Posteingänge der Nutzerin so, wie die Seitenleiste im Web sie zeichnet (#265): eine oder mehrere
benannte Listen über je eine Gruppe von Konten, dazu **Sonstige** mit den Konten, die sie aus ihren
eigenen herausgenommen hat. Angekündigt oben in der Session, mit `icons` (jeder Symbolname, den ein
Posteingang tragen kann), und an jedem Konto; jedes Konto antwortet mit derselben Liste.

- **`UnifiedInbox/get`** (`accountId` nötig) listet jeden Posteingang in der Reihenfolge der
  Seitenleiste. Ein UnifiedInbox ist `{ id, name, icon, sortOrder, isOther, accountIds }`. `name`
  ist null bei einem Posteingang, dem die Nutzerin keinen Namen gegeben hat: Nenn ihn
  „Posteingang“, bei Sonstige „Sonstige“, in deiner eigenen Sprache. `icon` ist ein
  Name aus den `icons` der Capability (`inbox`, `briefcase`, `piggy-bank`, …); bilde ihn auf deine
  eigenen Symbole ab. Die Namen stammen aus Font Awesome und bleiben, wie sie sind, obwohl die
  Web-App inzwischen Material Symbols zeichnet.
  `accountIds` sind die Konten, deren Posteingang er listet, **eine Liste**, und ein Konto kann in
  mehreren Posteingängen sein (Kontogruppen, #783) — außer in Sonstige, das nur die Konten enthält,
  die in keinem der anderen sind.
- Zeichne einen Posteingang wie das Web: den Posteingang seiner Konten als eine Liste, die Tabs nur
  über diese Konten gezählt. Das Web lässt Sonstige weg, solange keines seiner Konten eingeschaltet
  ist.
- **`UnifiedInbox/changes`** ist das übliche /changes, und ein Push-`StateChange` trägt einen
  `UnifiedInbox`-State. Ein hinzugefügtes oder entferntes Konto ändert, welcher Posteingang es listet,
  ohne Änderung hier: Hol die Posteingänge neu, wenn sich die Konten der Session ändern.

- **`UnifiedInbox/set`** (`accountId` nötig, jedes Konto) ist Einstellungen → Posteingänge. `create`
  nimmt `name`, `icon` und wahlweise `accountIds` und `sortOrder`. `update` setzt jedes davon; Other
  behält keinen Namen, und seine `accountIds` lassen sich nicht setzen: Ein Konto verlässt Other,
  indem es in einen eigenen Posteingang kommt, und landet dort, wenn es aus seinem letzten genommen
  wird. Ein Konto, das in keinem Posteingang war, gilt als im ersten und bleibt dort, wenn es einem
  weiteren hinzugefügt wird. Ein Icon außerhalb von `icons` wird als Posteingangsablage gespeichert
  und in `created` oder `updated` zurückgemeldet. `destroy` schickt die Konten des Posteingangs nach
  Other; Other und der letzte eigene Posteingang sind `forbidden`. Ablehnungen tragen die Meldung des
  Webs als `description`, in der Sprache der Nutzerin.

### Label-Gruppen (`urn:plmail:params:jmap:labelgroups`)

Jedes Postfach besitzt seine Labels (#1347), zwei Konten mit einem Label „Rechnungen“ haben also zwei
Labels und zwei Mailboxen. Das Web listet sie in LABELS als eine Zeile, und das hier ist diese Zeile,
damit eine App dieselbe Liste zeichnet. An jedem Konto angeboten; jedes Konto antwortet mit denselben
Zeilen.

- **`LabelGroup/get`** (`accountId` Pflicht) listet die Zeilen in der Tiefe zuerst, in der Reihenfolge
  des Webs. Eine LabelGroup ist `{ id, name, path, parentId, sortOrder, color, myColor, isHidden,
  mailboxes }`. `id` ist der Pfad ohne Unterschied in Groß- und Kleinschreibung und Unicode-Form;
  `mailboxes` ist eine Liste von `{ accountId, mailboxId }`, den Mailboxen der Zeile. Die Zeile listet
  die Mail in jeder davon (`Email/query` mit einem `operator: "OR"` aus `inMailbox`-Filtern).
  `color` ist die eigene Farbe der Person für die Zeile, sonst die des Labels der ersten Mailbox.
  Lass Zeilen mit `isHidden` weg.
- Die Zeilen sind immer zusammengeführt. `labelsApart` und `labelsByAccount` unter
  [Listenansicht](#listenansicht-urnplmailparamsjmaplistview) sagen, wie das Web sie zeichnet:
  getrennt steht jede Mailbox einer Zeile für sich, mit dem Namen ihres Kontos; nach Konto stehen sie
  unter jedem Konto.
- **`LabelGroup/changes`**: Die Zeilen sind abgeleitet, der Zustand ist also ein Hash der Liste.
  Derselbe Zustand antwortet ohne Änderungen, jeder andere mit `cannotCalculateChanges`: hol die
  Zeilen neu. Frag nach einer Mailbox-Änderung, denn die bewegt sie.
- **`LabelGroup/set`** (`accountId` Pflicht, jedes Konto) ändert `myColor` (eine Labelfarbe oder
  `null` für die der Labels) und `isHidden`: wie die Person die Zeile sieht, wie es der Stift der
  Zeile im Web setzt. Zeilen werden weder angelegt noch gelöscht; leg die Mailboxen an, benenne sie
  um oder lösche sie.
- **`LabelGroup/apply`** ist „Label vergeben“ und „Verschieben nach“ auf eine Zeile, wie im Web:
  `{accountId, groupId, emailIds, action}`, `action` ist `add`, `remove` oder `move`, ein Aufruf je
  Konto. Jede Mail kommt unter das Label ihres Kontos mit dem Pfad der Zeile, das der Server anlegt,
  wo das Konto seine Labels besitzt; die App wählt die Mailbox nie selbst. `move` nimmt das Label von
  `fromMailboxId` ab (der Liste, aus der verschoben wird), ohne es den Posteingang. Auf einem reinen
  IMAP- oder Outlook-Konto ohne Label mit dem Pfad heißt Verschieben ein neuer Ordner auf dem
  Mailserver, den auch andere Mail-Apps sehen: Ohne `makeFolder` geschieht nichts, und die Antwort
  sagt `folderNeeded: true`. Frag die Person und ruf dann erneut auf, mit `makeFolder: true`, um ihn
  anzulegen, oder `false`, dann bleibt die Mail dieses Kontos, wo sie ist. Die Antwort ist
  `{accountId, groupId, action, applied, notApplied, folderNeeded}`; `applied` nennt die bearbeiteten
  Mails, `notApplied` einen SetError je nicht gefundener Mail-Id. Ein Konto, das das Label nicht haben
  kann, ist `forbidden`, ein Ordner, den der Server abgelehnt hat, `serverFail` mit seinen Worten.

### Anheftungen (`urn:plmail:params:jmap:pins`)

Eine angeheftete Konversation oder E-Mail steht oben in jeder Postfachliste, in der sie vorkommt
(#654, #615). Eine Anheftung gehört plMail: Kein Mailserver speichert sie. Sie bleibt dort, wo sie
gemacht wurde, an einer Konversation (aus der Konversationsliste) oder an einer E-Mail (aus der
E-Mail-Liste, siehe [Listenansicht](#listenansicht-urnplmailparamsjmaplistview)), und jede Liste
zeigt beide.

- **Das Keyword `$pinned`** steht an einer E-Mail, die selbst angeheftet ist oder die neueste
  empfangene E-Mail (nicht unter Gesendet oder Entwürfe abgelegt) einer angehefteten Konversation
  ist. Eine Konversation ist also angeheftet, wenn eine ihrer E-Mails es trägt: Zeig sie in einer
  Konversationsliste angeheftet, sobald eine ihrer E-Mails es hat.
- **`$pinned` setzen** per `Email/set` heftet diese E-Mail an. **Es löschen** löst alles, was diese
  E-Mail angeheftet hat, auch die Anheftung der Konversation, wie die Reißzwecke im Web. Um eine
  Konversation aus einer Konversationsliste zu lösen, lösche es an jeder ihrer E-Mails, die es
  trägt. Die E-Mails, deren Keyword sich ändert, kommen bei deinem nächsten `Email/changes`.
  `hasKeyword: "$pinned"` filtert danach.
- **Die Sortiereigenschaft `pinned` für `Email/query`** ist 1 für eine E-Mail mit `$pinned`.
  Sortiere nach
  `[{ "property": "pinned", "isAscending": false }, { "property": "receivedAt", "isAscending": false }]`,
  um ein Postfach wie im Web mit den Anheftungen zuerst durchzublättern; mit `collapseThreads` steht
  die angeheftete E-Mail für ihre Konversation.
- **Die Capability**, nur oben in der Session, trägt die Einstellungen des Nutzers:
  `{ reminderAt, durationDays, keepOnMove, pinnedCount }`. `reminderAt` sagt, ab wie vielen
  Anheftungen der Nutzer „Trotzdem anheften?“ gefragt werden will (0 heißt nie). `pinnedCount` sagt,
  wie viele er hat, Konversationen und E-Mails zusammen, Stand der Session. Stell die Frage selbst,
  bevor du `$pinned` setzt: Der Server lehnt nie eine Anheftung ab. `durationDays` (null für für
  immer) wendet der Server an, wenn die Anheftung entsteht.
- Eine Anheftung läuft nach `durationDays` von selbst ab. Der Server räumt abgelaufene alle 15
  Minuten ab, und sie kommen als `Email/changes` wie jede andere Keyword-Änderung.
- Eine Postfachänderung per `Email/set` folgt für die eigene Anheftung dieser E-Mail
  `keepOnMove`, wie ein Verschieben im Web. In Papierkorb oder Spam verschieben löst die Anheftung
  immer.

### Listenansicht (`urn:plmail:params:jmap:listview`)

Ob der Nutzer Mail als Konversationen oder als einzelne E-Mails liest (#615), im Web umgeschaltet über
das Sortiermenü jeder Liste oder die Einstellungen, und ob Labels unter jedem Konto stehen (#690). Nur
oben in der Session: `{ "conversationView": true, "labelsByAccount": false, "labelsApart": false }`.

- `true`: Liste mit `Email/query` und `collapseThreads: true`, eine Zeile pro Konversation.
- `false`: Liste mit `collapseThreads: false`, eine Zeile pro E-Mail, und handle nur an dieser
  E-Mail. Die Postfachfilter prüfen jede E-Mail schon an ihren eigenen Postfächern, deine eigenen
  Antworten stehen also unter Gesendet und nicht im Posteingang. Ungelesenes wird in E-Mails gezählt.

**`labelsByAccount`** (#698). `false`: eine Liste von Labels, gezeichnet aus den
[Label-Gruppen](#label-gruppen-urnplmailparamsjmaplabelgroups) — eine Zeile je Name über die
Postfächer, oder mit **`labelsApart`** das Label jedes Postfachs in einer eigenen Zeile mit dem Namen
des Kontos. `true`: Jedes Konto listet seine eigenen Labels, verschachtelt,
neben seinen Ordnern, und die gemeinsame Liste behält nur Labels, die auf keinem Konto sind. Ein Label
ist geteilt, wenn dieselbe `labelId` auf mehr als einem Konto steht; markier es. Benenne eines unter
einem Konto nur für dieses Konto um:

```json
["Mailbox/set", {"accountId": "1", "update": {"42": {"name": "Trips", "plmail:renameScope": "account"}}}, "r"]
```

Steht das Label auch auf anderen Konten, wird der Teil dieses Kontos zu einem eigenen Label
abgespalten; hat ein anderes Label den Namen schon, schließt sich der Teil dieses Kontos ihm an
(„Flights2“ zurück zu „Flights“), und einen Namen, den ein Label auf diesem Konto schon hat, lehnt der
Server ab. Das Postfach behält seine ID; seine `labelId` ändert sich, wenn es sich anschließt oder
abgespalten wird. Eine solche Änderung nimmt nur `name`, `parentId` und `color`. `"label"` oder gar
kein Geltungsbereich benennt das Label überall um. Ein mit `Mailbox/set` angelegtes Postfach ist sofort
an das Konto gebunden, an das die Anfrage geht, und erreicht seinen Anbieter, wie „Neues Label…“ unter
einem Konto im Web.

Wie die anderen Hinweise oben in der Session gelten sie mit Stand der Session: Hol die Session neu,
wenn sie sich ändern.

### Externe Bilder (`urn:plmail:params:jmap:remoteimages`)

Wessen externe Bilder ohne Nachfrage laden ([#934](https://github.com/karatektus/pl_mail/issues/934)):
dieselbe Liste wie „Bilder von diesem Absender immer anzeigen“ im Web, pro **Benutzer**, damit
Telefon und Browser übereinstimmen. Oben in der Session: `{ "alwaysShowImages": false }`, der
Schalter des Benutzers, die Bilder jeder Nachricht zu laden.

- **`TrustedImageSender/get`** (ohne `accountId`) liefert jeden Eintrag als `{ id, address, kind }`.
  `kind` ist `address` (dieser Absender), `pattern` (ein `*` im lokalen Teil, der dort auf alles
  passt; alles andere gilt wörtlich) oder `domain` (`address` ist `*@domain`). Die Bilder eines
  Absenders laden, wenn ein Eintrag irgendeiner Art auf seine Adresse passt, verglichen in
  Kleinbuchstaben.
- **`TrustedImageSender/set`**: `create` mit `{ "address": … }` vertraut einer Adresse, einem
  Muster oder einer Domain (`*@x.org`, `@x.org` und `x.org` meinen alle die Domain); zweimal
  vertrauen antwortet mit dem vorhandenen Eintrag. `destroy` entfernt einen Eintrag. plMails
  `distrust`, eine Liste von Adressen, ist „Nicht mehr anzeigen“ im Leser: jeder Eintrag, der dem
  Absender vertraut, verschwindet, und seine ID steht in `destroyed`. Einträge werden nicht
  geändert.

Das Zustands-Token ist ein Hash der Liste: Bewegt es sich, lies die Liste neu.

### Reaktionen (`urn:plmail:params:jmap:reactions`)

Gmails Emoji-Reaktionen ([#1151](https://github.com/karatektus/pl_mail/issues/1151)), an der Email
gezeigt, auf die sie antworten, und vom Server gesendet. Oben in der Session:
`{ "sendReactions": false }`, der Schalter der Person – standardmäßig aus, und aus heißt, dass der
Client keinen Weg anbietet, eine zu senden.

- **`Email/get`** hat vier weitere Eigenschaften, die nur kommen, wenn sie in `properties` genannt
  sind:
  - `reaction`: das Emoji, wenn diese Email eine Reaktion ist, sonst `null`.
  - `reactionTo`: die Id der Email, an der sie gezeigt wird. Ist sie gesetzt, versteck diese Email in
    der Unterhaltung, wie das Web es tut; ist sie `null`, ist die Nachricht der Reaktion nicht da und
    die Email bleibt.
  - `reactions`: ein Eintrag pro Emoji, `{ emoji, count, people, mine }` – `people` die Namen der
    anderen, die es gewählt haben, `mine`, ob die Person selbst es tat.
  - `canReact`: ob der Knopf zu zeigen ist. Darin stecken schon die Einstellung, das Senderecht im
    geteilten Postfach und Gmails Grenzen; prüf nichts weiter.
- **`Email/react`** `{ accountId, emailId, emoji }` baut die Reaktion (eine Antwort an alle) und
  sendet sie nach derselben Pause wie eine geschriebene Mail (`undoSendSeconds` der Person). Die
  Antwort ist
  `{ accountId, emailId, undoWindow, newState }` mit der Email-Id der Reaktion und wie viele
  Millisekunden „Rückgängig“ angeboten werden darf; `0`, wenn Senden rückgängig machen aus ist, dann
  biete keins an. `invalidArguments` für alles, was nicht genau ein Emoji ist; `forbidden` mit einem `reason` (`settingOff`, `mailingList`, `tooManyRecipients`,
  `notAddressed`, `tooManyReactions`, …) und einer lesbaren `description`, wenn der Server ablehnt.
- **`Email/unreact`** `{ accountId, emailId }` nimmt eine Reaktion zurück, solange sie noch wartet
  ([#1155](https://github.com/karatektus/pl_mail/issues/1155)), wie Gmail es in seinem Zeitfenster
  zum Rückgängigmachen tut. `emailId` ist die Id der Reaktion aus `Email/react`. Die Antwort ist
  `{ accountId, emailId, newState }`: Die Email der Reaktion wird gelöscht, und die Email, unter der
  sie stand, ändert sich. `cannotUnsend`, wenn sie schon unterwegs ist; dann hat sich nichts
  geändert, und der Chip bleibt.

Kommt eine Reaktion an, ändert sie die Email, auf die sie antwortet: Diese Email kommt in
`Email/changes` zurück, und ihre `reactions` sind neu zu lesen.

### Anhänge in Integrationen speichern (`urn:plmail:params:jmap:integrations`)

„Speichern in …“ aus dem Web-Leser ([#936](https://github.com/karatektus/pl_mail/issues/936)): Der
**Server** lädt den Anhang einer Mail zu einer Verbindung des Benutzers hoch — Paperless-ngx,
Nextcloud, WebDAV, eine Fotobibliothek, jeder Anbieter, der Uploads annimmt —, sodass die Bytes nie
durch den Client gehen. Pro **Benutzer**; der Eintrag in der Session ist ein leeres Objekt.

- **`Integration/get`** (ohne `accountId`) liefert die Verbindungen, die „Speichern in …“ anbietet:
  aktiv und für Uploads geeignet. Jede ist `{ id, name, provider, providerName, destinationKind,
  acceptedTypes, defaultDestination, lastDestination, isHealthy, lastError }`. `destinationKind`
  ist `folder`, `album` oder `tag`. `acceptedTypes` ist null für „alles“ oder eine Liste von
  Medientyp-Mustern (`["image/*", "video/*"]` bei einer Fotobibliothek): Biete einen Anhang anderen
  Typs dort nicht an. `defaultDestination` ist das in den Web-Einstellungen festgelegte Ziel;
  `lastDestination` ist, wohin die letzte gewählte Speicherung ging. Zugangsdaten und Hosts sind
  nicht enthalten.
- **`Integration/upload`** nimmt `{ accountId, integrationId, blobIds, destination? }`. `blobIds`
  sind `blobId`s von Anhängen aus `Email/get` in diesem Konto. Ohne `destination` geht jeder an das
  Standardziel der Verbindung, wie eine Speicherung ohne Auswahl im Web; mit einem (eine Ordner-,
  Album- oder Tag-ID) wird es zuerst beim Dienst geprüft und als `lastDestination` gemerkt. Die
  Antwort nennt die `uploaded` blobIds und `notUploaded` als SetErrors: `notFound` (kein Anhang
  dieses Kontos), `unsupportedType` (ein Typ, den der Dienst ablehnt) oder `serverFail` mit dem
  Grund des Dienstes. Der Aufruf kehrt zurück, wenn die Uploads fertig sind.

Die andere Richtung, „Anhängen aus …“ im Web-Editor
([#938](https://github.com/karatektus/pl_mail/issues/938)): Der Server holt eine Datei aus einer
Verbindung ins Konto, und der Client hängt sie an wie alles, was er hochgeladen hat.
`Integration/get` listet jede Verbindung, die eines von beiden kann; `canUpload` kennzeichnet die,
die „Speichern in …“ anbietet, `canAttach` die, die die Auswahl anbietet. `canThumbnail` heißt,
dass ihre Dateien Vorschaubilder haben, und `isMediaLibrary`, dass sie eine Fotobibliothek ist
(Immich, Google Photos), die die Auswahl im Web als Raster aus Fotos statt als Liste von Namen zeigt.

- **`Integration/browse`** nimmt `{ integrationId, folderId?, cursor?, query? }` und liefert einen
  Ordner: `entries`, jeder `{ id, name, kind, isFolder, size, type, modifiedAt }`, dazu
  `breadcrumb` (Wurzel zuerst), `shortcuts`, `nextCursor` für die nächste Seite und `canSearch`.
  Ohne `folderId` ist es die Wurzel; `query` sucht im Ordner, wo `canSearch`. IDs sind undurchsichtig.
  Einen Ordner (auch eine Person in einer Fotobibliothek) öffnet man, indem man seine `id` als
  `folderId` übergibt. Ein nicht erreichbarer Dienst ist ein `serverFail` mit seinem Grund.
  `buckets` ist die Datumsleiste der Web-Auswahl, die Monate einer Fotobibliothek, neueste zuerst,
  jeder `{ cursor, label, count, title, month }` (`month` ist `2026-07`, `title` sein englischer
  Name): Übergib `folderId: "timeline"` mit dem `cursor` eines
  Monats, um die Bibliothek dort zu öffnen. In einem Ordner, einem Album, bei einer Person und in
  einer Suche ist sie leer.
- **Vorschaubilder** ([#943](https://github.com/karatektus/pl_mail/issues/943)): `thumbnailUrl` der
  Capability ist eine Vorlage wie `downloadUrl`, mit `{integrationId}` und `{fileId}` (die `id` des
  Eintrags, URL-kodiert). Ruf sie per `GET` mit den üblichen Zugangsdaten ab; sie liefert ein Bild
  oder 404, wenn die Datei keine Vorschau hat, dann zeichnest du dein eigenes Symbol.
- **`Integration/fetch`** nimmt `{ accountId, integrationId, fileIds }` und speichert jede Datei als
  Upload dieses Kontos, genau das, was `POST /jmap/upload` daraus machen würde. `created` ordnet
  jeder Datei-ID `{ blobId, type, size, name }` zu; die `blobId` kommt wie bei jedem Upload in einen
  Anhang von `Email/set`. `notCreated` hat `tooLarge` (über dem Anhang-Limit des Editors) oder
  `serverFail`.

### KI-Funktionen (`urn:plmail:params:jmap:ai`)

Die KI-Funktionen des Webs für eine App ([#946](https://github.com/karatektus/pl_mail/issues/946)):
Schreibhilfe im Editor, eine Zusammenfassung der Unterhaltung und das Übersetzen einer Nachricht.
Jeden Aufruf eines Modells macht der **Server**; Host, Modell und Schlüssel bleiben dort. Pro
**Benutzer**: der Session-Eintrag ist `{ "features": { … } }`, ein Schlüssel für jede Funktion, die
diese Person nutzen darf. Eine Funktion, die abgeschaltet ist — von der Installation oder in den
eigenen Einstellungen → KI —, fehlt; biete also nur an, was aufgeführt ist. Ein Server ohne die
Capability hat nichts davon. Unbekannte Schlüssel überspringen: es kommen weitere, und jede nutzt
dasselbe Objekt.

Jede Funktion läuft als **`AiJob`**, denn ein Modell kann eine Minute für eine Antwort brauchen, und
ein Telefon hält eine Verbindung nicht so lange. Einen starten, dann abfragen.

- **`AiJob/set`** `{ accountId, create: { "k1": { feature, input, onlyStored? } } }`. `feature` ist
  ein Schlüssel aus `features`, `input` das, was diese Funktion nimmt (unten), mit IDs aus
  `accountId`. `created` enthält den ganzen Job: oft schon `done`, wenn die Antwort gespeichert war
  (eine Nachricht, die schon im Web oder auf einem anderen Telefon übersetzt wurde). Sonst beginnt
  die Arbeit, sobald die Antwort gesendet ist. `onlyStored: true` fragt das Modell nie: es liefert,
  was gespeichert ist, auch veraltet, oder einen `failed`-Job mit `error: "notStored"`.
  `notCreated`-SetErrors: `forbidden` (abgeschaltet), `notFound` (eine ID nicht in diesem Konto)
  oder `invalidProperties` mit einem `reason`: `unknownFeature`, `unknownTask`, `tooShort`, `empty`,
  `encrypted`, `invalid`. `destroy: [id]` stoppt einen Job: der Aufruf des Modells wird abgebrochen,
  nichts wird gespeichert.
- **`AiJob/get`** `{ accountId, ids }` liefert je Job `{ id, feature, status, text, result, error,
  created }`. `status` ist `waiting` (das Modell lädt oder liest — sag das, es kann eine halbe Minute
  dauern), `generating` (es schreibt; `text` ist, was bisher geschrieben ist), `done` (`result` ist
  die Antwort) oder `failed` (`error` ist eine Art wie `timeout`, `unreachable` oder `no_answer`;
  zeig ein allgemeines „konnte nicht antworten“). Alle ein, zwei Sekunden abfragen, bis `done` oder
  `failed`. Ein Job wird eine Stunde aufbewahrt.

Die Funktionen, und was jede nimmt und liefert:

| `feature` | Capability | `input` | `result` |
|---|---|---|---|
| `writing` | `tasks` (`reply`, `shorten`, `formal`, `proofread`), `systemPrompt` (die Notiz der Person, zum Vorbelegen eines bearbeitbaren Felds), `readsReply` | `task`, `draft`, `subject`, `inReplyToEmailId`, `systemPrompt` | `{ text }` |
| `summary` | `minMessages` | `threadId`, `full` | `{ text, fresh, partial, full }` |
| `translation` | `language` (die Wahl der Person oder null) | `emailId`, `language` (deine Oberflächensprache) | `{ text, from, fromLabel, alreadyInTarget, partial, leavesOutQuote, fresh }` |

- **Schreiben** antwortet mit reinem Text, den der Editor einfügt oder an die Stelle des Entwurfs
  setzt. Die Unterhaltung liest der Server aus `inReplyToEmailId`, so weit, wie die Einstellung der
  Person es sagt. Ohne `systemPrompt` gilt ihre gespeicherte Notiz; `""` setzt sie für diesen
  Versuch aus. Nichts wird gespeichert.
- **Zusammenfassung** wird pro Unterhaltung gespeichert und mit dem Web geteilt. Beim Öffnen eines
  Threads mit `onlyStored: true` eine gespeicherte zeigen; `fresh: false` heißt, die Unterhaltung
  ist seitdem weitergegangen, also neu zusammenfassen anbieten. `partial` heißt, das Modell hat nur
  den jüngeren Teil einer langen Unterhaltung gesehen; dann `full: true` anbieten, das alles auf dem
  Worker des Servers liest und Minuten dauern kann. `full` im Ergebnis sagt, dass eine
  Zusammenfassung der ganzen Unterhaltung gezeigt wird.
- **Übersetzung** wird pro Nachricht und Sprache gespeichert und mit dem Web geteilt. `fromLabel`
  nennt die Ausgangssprache in `language`. `alreadyInTarget` mit leerem `text`: die Nachricht ist
  schon in der Sprache der Person, und nichts wurde übersetzt. `partial`: nur der Anfang einer
  langen Nachricht wurde übersetzt; `leavesOutQuote`: der zitierte Verlauf einer Antwort blieb
  draußen.

Alles, was ein Modell geschrieben hat, ist so gekennzeichnet wie im Web: der Verlauf von Violett
nach Blau heißt KI, eine Übersetzung steht auf einem gestrichelten violetten Blatt mit einem
„KI“-Zeichen unten rechts, und „Original anzeigen“ ist immer einen Tipp entfernt.

### Benachrichtigungs-Einstellungen (`urn:plmail:params:jmap:notifications`)

Welche Mail eine Benachrichtigung wert ist, einmal pro **Person** gewählt und nicht pro Gerät:
dieselben Schalter im Web, in jedem Browser und in deiner App. Die Browser-Pushes filtert der Server
selbst. Deine App bekommt weiterhin jeden `StateChange` (sie braucht ihn zum Synchronisieren) und
wendet die Schalter an, bevor sie klingelt.

- **`NotificationSettings/get`** (ohne `accountId`; die Singleton-Id ist `"singleton"`) liefert
  `{ id, scopes, skipRead }`. `scopes` ist die Liste der Schalter, die **an** sind, immer
  ausgeschrieben: `["category:primary"]` für jemanden, der nie gewählt hat. Ein Schlüssel ist
  `category:<eingebaut>`, `tab:c<id>` für einen eigenen Tab (die `InboxTab`-Id nach dem Präfix) oder
  `label:<labelId>` (`Mailbox.labelId`, damit ein Schalter das Label in jedem Konto abdeckt).
  `skipRead` ist „Nur bei ungelesener Mail benachrichtigen“ der Browser; eine App, die schon weiß,
  was gelesen ist, braucht es nicht.
- **`NotificationSettings/set`** `update: { "singleton": { "scopes": [...], "skipRead": bool } }`.
  `scopes` ersetzt die ganze Liste; ein Schlüssel, der nie ein Scope sein könnte, ist
  `invalidProperties`. Ein Schlüssel für einen Tab oder ein Label, das es nicht mehr gibt, bleibt
  stehen und passt einfach nie. `create` und `destroy` werden mit `singleton` abgelehnt.
- Der State ist ein Hash des Objekts, keine Folge: Es gibt kein `/changes`. Lies es erneut, wenn du
  deinen Benachrichtigungs-Bildschirm öffnest, und bei jeder Synchronisierung.
- Die Capability in der Session trägt `scopePrefixes` und `defaultScopes`.

Unter welche Scopes eine Nachricht fällt: der Tab, in dem das Web sie zeigt, wenn sie im Posteingang
liegt (`Thread.inboxTab`; `category:primary` für alles im Posteingang, wenn `inboxTabs` false ist),
dazu `label:<id>` für jedes Label ohne Rolle. Wo der Posteingang keine Tabs hat, zählt auch das
Posteingangs-Label. Gesendete Mail und Entwürfe fallen unter nichts.

### Einstellungen (`urn:plmail:params:jmap:preferences`)

Der Rest dessen, was man im Web unter Einstellungen festlegt: Profil, Lesen, die Liste, die
Seitenleiste, Pins, Inhalt von Benachrichtigungen, Verschlüsselung und Libravatar. Jede Eigenschaft
ist derselbe Wert, den das Web liest; eine Änderung in deiner App erscheint im Web und umgekehrt.

- **`Preferences/get`** (ohne `accountId`; die Singleton-Id ist `"singleton"`) liefert jede
  Eigenschaft: `firstName`, `lastName`, `jobTitle`, `phone`, `timeZone` (IANA, `null` für die
  Vorgabe des Servers), `locale` (`null` für die Vorgabe des Servers), `markReadAfter` (Sekunden,
  `0` sofort, `null` nie), `archiveMarksRead` (der Server markiert Mail beim Archivieren als
  gelesen und wieder als ungelesen, wenn du sie zurücklegst; schicke bei beidem kein `$seen` mit), `conversationView`, `newestFirst`, `swipeLeft`, `swipeRight`,
  `deleteNowButtons`, `searchSort`, `accountInboxTabs`, `labelsByAccount`, `labelsApart`, `foldersInLabels`,
  `pinDurationDays` (`null` bis zum Lösen), `pinKeepOnMove`, `pinReminderAt`,
  `notificationContent`, `protectSubject`, `autocryptHeader`, `attachPublicKey`, `signPlainMail`,
  `blockPartialEncryption`, `lookUpKeyServers`, `publishLibravatar`, und die Sortierkarte:
  `inboxTabs` (überhaupt Tabs zeichnen), `tabSorting` (`rules` oder `assistant`: was Mail in die Tabs
  einsortiert) und `tabSortingOverridesProvider` (ob das Vorrang vor der Antwort des Mailanbieters
  hat). Eine Änderung an einer der letzten beiden sortiert das Postfach auf einem Worker neu. Dazu
  Einstellungen → Assistent: `assistantFeatures` (`{ search, categorise, writing_help, summary,
  contact_help, translation }`, der eigene Schalter für jede Funktion; ein Patch darf beliebige davon
  nennen), `assistantAboutMe`, `assistantInstructions`, `assistantReplyContext` und
  `assistantTranslateInto` (`null` für die Sprache der Person). Eine Funktion einzuschalten, die die
  Installation nicht anbietet, wird abgelehnt. Dazu der Rest von Lesen und Schreiben: `messageList`
  (das Aussehen der Liste: `layout`, `preview`, `attachments`, `labels`, `sender`, `date`,
  `messageCount`, `replied`, `star`, `avatars`, `accountCorner`, `unreadEmphasis`, `tabUnreadCount`;
  ein Patch darf beliebige davon nennen; zeichne deine Zeilen danach, soweit dein Design es zulässt),
  `forwardQuoteFolded`, `sendFeedback` (`optimistic` gibt den Bildschirm sofort zurück, `hold`
  wartet, bis der Server die Nachricht hat) und `undoSendSeconds`
  ([#1228](https://github.com/karatektus/pl_mail/issues/1228)): wie lange ein Senden zurückgehalten
  wird, damit es noch abgesagt werden kann, einer der Werte aus `undoSendChoices`; `0` ist Aus. Sende
  mit `HOLDFOR` auf diesen Wert (bei `0` ohne) und biete „Rückgängig“ zwei Sekunden kürzer an, wie
  das Web; bei `0` biete keins an. Und `sendAndArchiveByDefault`
  ([#1012](https://github.com/karatektus/pl_mail/issues/1012)): ob der Senden-Knopf einer Antwort auch
  die Konversation archiviert, sobald die Mail raus ist; biete die andere Wahl daneben an. Und
  `startMailbox` ([#1403](https://github.com/karatektus/pl_mail/issues/1403)): wo plMail öffnet.
  `inbox` (auch das, was ohne Wahl gelesen wird), `all` (Alle E-Mails), `starred`, `inbox:<id>`
  (ein Sammelposteingang, nach seiner `UnifiedInbox`-Id) oder `label:<path>` (eine Label-Zeile, nach
  ihrem `LabelGroup`-Pfad). Öffne dort, wenn deine App startet; steht dieser Posteingang oder diese
  Label-Zeile nicht mehr in deinen Listen, öffne den Posteingang und lass den Wert stehen, wie das
  Web. Ein falsch geschriebener Wert ist `invalidProperties`; ein Ort, den es inzwischen nicht mehr
  gibt, nicht, denn er kann zurückkommen.
- **`Preferences/set`** `update: { "singleton": { ... } }` mit beliebigen davon. Ein Patch wird
  als Ganzes geprüft: Ein Wert außerhalb des Bereichs ist `invalidProperties` mit dem Namen der
  Eigenschaft, und nichts aus diesem Patch wird geschrieben. Werte werden abgelehnt, nie
  zurechtgestutzt. `updated` meldet, was der Server geändert hat (ein getrimmter Name, ein geleertes
  optionales Feld kommt als `null` zurück). `create` und `destroy` werden mit `singleton` abgelehnt.
- Der State ist ein Hash des Objekts; es gibt kein `/changes`.
- Die Capability in der Session trägt die Auswahl und die Bereiche: `locales`, `swipeActions`,
  `searchSorts`, `markReadMaxSeconds`, `pinDurationMaxDays`, `pinReminderMax`, `tabSortings` und
  `tabSortingAssistant`: ob `assistant` gewählt werden kann. Das Web bietet es sonst ausgegraut an;
  wird es trotzdem gesetzt, gilt es, und Mail, die der Assistent nicht beurteilt hat, wird nach den
  Regeln sortiert. Für den Assistenten: `assistantFeatures` (die Funktionen, die die Installation
  anbietet; zeig die anderen als von der Administration ausgeschaltet), `assistantReplyContexts`,
  `translationLanguages`, `assistantAboutMeMax` und `assistantInstructionsMax`. Ein längerer Text
  wird abgelehnt, nicht gekürzt. `messageList` ordnet jedem Listenschlüssel seine Auswahl zu (die
  Schalter als `[true, false]`), `sendFeedbacks` listet die Auswahl für die Rückmeldung beim
  Senden und `undoSendChoices` die Zeiten für Senden rückgängig machen in Sekunden
  (`[0, 5, 10, 20, 30]`).

### Einstellungen für die Einstellungsseiten einer App (`urn:ietf:params:jmap:usersettings`)

Jede Benutzereinstellung des Webs, so beschrieben, dass eine App ihre Einstellungsseiten vom Server
aufbauen kann, statt die Karten des Webs nachzubauen. Eine Einstellung, die das Web dazubekommt,
erreicht deine App ohne neue Version.

- **`UserSettings/get`** (ohne `accountId`; `ids` kann Einstellungen nennen, `null` für alle)
  liefert `list`, ein Objekt je Einstellung, und `tree`: die Bereiche, Seiten und Karten in der
  Reihenfolge des Webs, jeweils mit `id` und `label`, und `visible` an einer Seite. Eine
  Einstellung trägt `id`, `area`, `page`, `card`, `type`, `label`, `hint`, `keywords` (für deine
  Suche, aus dem ⌘K-Index des Webs), `visible` und `url` (die Karte im Web). Texte sind in der
  Sprache der Person. Ausgeblendete Einstellungen bleiben in der Liste, damit die Suche sie findet;
  zeichne sie nur, wenn `visible`.
- `type` ist `boolean`, `choice` (`options`: `value`, `label`, `hint`), `number` (`min`, `max`,
  `step`, `unit`; ein Bruch, wo `step` einer ist, wie bei den Glas-Reglern, sonst eine ganze
  Zahl), `text` (`maxLength`, `multiline`), `color` (`"#rrggbb"`) oder `link`. Jeder Typ außer
  `link` hat
  `value`, `default`, `enabled` mit `disabledReason` (etwa ein Schalter der Administration) und
  `nullable` mit `nullLabel`: `null` ist dort ein eigener Wert („Nie“, „Standard des Servers“).
- Ein `link` ist alles, was eine eigene Seite braucht. `screen` benennt sie (`filters`,
  `inboxTabs`, `unifiedInboxes`, `labels`, `templates`, `accounts`, …) für eine App, die dafür
  einen Editor hat; sonst öffne `url`, ebenso bei `screen` `null`, das nur das Web hat. Einen
  `type`, den deine App nicht kennt, zeichnest du ebenfalls als Link.
- **`UserSettings/set`** `update: { "<id>": { "value": … } }`. Jede Einstellung steht für sich,
  wie eine Zeile der Karten im Web: ein abgelehnter Wert ist das `notUpdated` dieser Einstellung,
  mit einer `description` in der Sprache der Person für unter der Zeile, und die anderen werden
  geschrieben. `updated` trägt `{ "value": … }`, wo der Server etwas anderes gespeichert hat (ein
  getrimmter Name). Einen `link` zu setzen wird abgelehnt.
- Der State ist ein Hash aller Werte; `/changes` gibt es nicht.
- Die Capability der Session trägt `types` und `serverVersion`, die Version aus der Fußzeile des
  Webs, für „Server … · App …“ neben dem Konto.

### Filter (`urn:plmail:params:jmap:rules`)

Die Filter, die jemand bearbeitet, so wie Einstellungen → Filter im Web sie führt: die eigenen und
die eigenen Filter jedes geteilten Postfachs, das er oder sie verwaltet. Jede Regel darüber, was ein
Filter sagen darf, liegt auf dem Server; eine App schickt, was gebaut wurde, und zeigt die Antwort
des Servers.

- **`MailRule/get`** (ohne `accountId`) liefert die Filter in der Reihenfolge, in der sie geprüft
  werden: `name`, `accountId` (`null` für jedes Konto; der eigene Filter eines geteilten Postfachs
  nennt das Postfach), `ofMailbox`, `runsOn`, `conditions`, `actions`, `isEnabled`, `stopProcessing`,
  `sortOrder` und, nur lesbar, `runState` (`idle`, `queued`, `running`, `completed`, `failed`) und
  `runProcessed`. Neben `list` nennt `mailboxes` die Konten, deren eigene Filter man bearbeitet.
- `runsOn` nennt bei einem Filter einer Person die Konten, auf denen er läuft: Auf jedem läuft eine
  Kopie, die ihr eigenes Label mit demselben Pfad nennt, und die Kopien stehen nicht als eigene
  Filter in der Liste. Beim eigenen Filter eines Postfachs ist es `null`. Über `MailRule/set`
  werden damit Postfächer an- und abgehakt, jedes eines aus `mailboxes`; ein neuer Filter ohne es
  läuft auf jedem eigenen Postfach der Person. Jede Änderung am Filter erreicht seine Kopien; wer eine
  Kopie für sich ändert, löst sie vom Filter. `MailRule/run` auf einem Filter reiht seine Kopien ein.
- `conditions` ist derselbe Baum, den `Email/query` als Filter nimmt, `{}` für jede Nachricht,
  beschränkt auf das Vokabular, das die Capability der Session nennt. `hasLabel` und `notLabel`
  nennen eine Label-Id, wie `Mailbox.labelId` sie liefert.
- `actions` ist eine Liste von `{type, …}`: `applyLabel`, `removeLabel` und `moveToFolder` tragen
  `labelId`; `fileInCategory` trägt `inboxTabId` (eine InboxTab-Id); `saveToIntegration` trägt
  `integrationId` und kann `folder` tragen; `markRead`, `star`, `archive`, `trash` und `markSpam`
  tragen nichts weiter.
- **`MailRule/set`** legt an, ändert und löscht, mit `ifInState`. `ofMailbox: true` beim Anlegen
  macht einen eigenen Filter eines geteilten Postfachs, `accountId` nennt das Postfach; das lässt
  sich danach nicht ändern. Geprüft wird wie im Web: Eine Bedingung oder Aktion, die das Web nicht
  speichern würde, ist `invalidProperties` mit ihrem Namen. Ein Anlegen meldet jede Eigenschaft, die
  nicht mitgeschickt wurde.
- **`MailRule/preview`** `{conditions, ruleAccountId, ofMailbox}` beantwortet, was das Web unter
  seinem Editor zeigt: `valid`, dann `count` (höchstens 500) und `capped`, oder `error` mit dem,
  was nicht stimmt. Ruf es beim Bearbeiten auf, statt in der App etwas zu prüfen.
- **`MailRule/run`** `{ids}` wendet Filter auf die schon vorhandene Mail an, wie „Ausführen“ im Web:
  in die Warteschlange, und `runState` sagt, wie weit es ist. `notQueued` nennt `notFound` oder
  `alreadyRunning`.
- Die Capability in der Session trägt `conditions` (nach Art), `keywords`, `operators`, `actions`,
  `maxConditions` und `maxDepth`.

> **Das ist über JMAP erreichbar.** `Appearance/get` und `Appearance/set` liefern das
> Singleton-Objekt (Id `"singleton"`, kein `accountId` — es hängt an der `User`-Entität), und die
> Appearance-Capability der Session veröffentlicht die Vokabulare und Wertebereiche: `themes`,
> `logoStyles`, `logoMotifs`, `layouts`, `densities`, `backgroundKinds`, `backgroundPresets`, `unreadEmphases`,
> `fontFamilies`, `ranges.previewLines`, `ranges.fontScale`, `ranges.popoverAlpha`. Modelliere
> dieselbe Form mit zwei Achsen aus Theme × Layout mit denselben semantischen Tokens und lies die
> Werte des Servers hinein. Zwei Dinge solltest du vor dem ersten Schreiben wissen: Booleans werden streng geprüft,
> `"1"` und `"0"` werden also abgelehnt statt umgewandelt; und die drei Dichten pro Oberfläche
> brauchen ein ausdrückliches JSON-`null` für „folge der globalen Dichte" — das ist eine andere
> Anweisung als ein weggelassener Schlüssel. Durchgesetzt wird die Regel „verdrahte keine Palette
> fest".

> **`logoStyle` ist nur lesbar — und es ist die Marke, die die Nutzerin tatsächlich vor sich hat.**
> Der Wert stammt aus der festen Menge, die die Session als `logoStyles` veröffentlicht: `"berry"`
> (die Produktvorgabe), `"product-blue"`, `"petrol-copper"` und neunundzwanzig weitere. Ein Client,
> der sie auf eigene Grafiken abbildet, kann die Liste beim Discovery abholen und erkennt so, wann
> er einen Wert in der Hand hält, für den er nichts hat. Behandle einen unbekannten Wert als die
> Vorgabe und nicht als Fehler; die Menge wächst.
>
> Setzen lässt er sich nicht. Das ist weder ein Versehen noch eine Frage der Berechtigung: auf dem
> Server ist der Wert *abgeleitet* — aus dem Theme, daraus, ob die Nutzerin die Marke vom Theme
> gelöst hat, und erst dann aus einer gespeicherten Farbgebung. Jede der zweiunddreißig ist auch ein
> Theme-Name, und standardmäßig kleidet die Wahl eines Themes die Marke passend ein. Deshalb liest
> du hier die Marke so zurück, wie das Web sie in der Kopfleiste und im Favicon zeichnet, und nicht
> eine Datenbankspalte. `logoStyle` mit einem *anderen* Wert zu senden wird mit `invalidProperties`
> abgelehnt; mit genau dem eben gelesenen Wert wird es angenommen und ignoriert, damit
> get → ein Feld ändern → set genauso funktioniert wie bei jeder anderen Eigenschaft. **Um die
> Marke zu bewegen, setze `theme`** — die neue Farbgebung kommt in der `updated`-Map desselben
> Aufrufs zurück. Die Marke vom Theme zu lösen ist heute eine reine Web-Einstellung.

> **`logoMotif` und `logoPaint` sind das Logo, wie die Nutzerin es sieht — und beide sind nur
> lesbar.** Im Web besteht das Logo aus zwei Entscheidungen: erst ein Symbol, dann seine Bemalung.
> Das Symbol ist die pl-Marke oder eines von neun Motiven, aus den `logoMotifs` der Session —
> `"pl"`, `"blue-horn"`, `"at-horn"`, `"love-letter"`, `"airmail"`, `"happy-mail"`, `"snail-mail"`,
> `"mailbox"`, `"pl-stamp"`, `"wax-seal"`. Die Bemalung ist `"original"`, der eigene Entwurf des
> Motivs, oder eine aus `logoStyles`. Für `"pl"` ist sie immer eine Farbgebung, und immer der Wert,
> den `logoStyle` hat; `"original"` kommt nur zusammen mit einem der neun Motive vor. `logoStyle`
> behält daneben seine Bedeutung — die Farbgebung der pl-Marke, egal welches Symbol —, ein Client,
> der nur die Marke kennt, zeichnet also weiter die Marke. Behandle ein unbekanntes Motiv als `"pl"`
> und eine unbekannte Bemalung als `"original"`; beide Mengen wachsen.
>
> Wie ein Symbol in einer Bemalung aussieht, steht nicht auf der Leitung, und abschreiben solltest
> du es auch nicht. Jedes Symbol × jede Bemalung → die Farbe jedes seiner Teile ist eine einzige
> Tabelle, die `php bin/console app:branding:export-paints` im Schema von
> [`logo-paints.json`](../tests/Domain/Enum/Theme/fixtures/logo-paints.json) ausgibt: Ein Teil
> ist ein `#rrggbb`, ein `null` für einen Teil, der nicht gezeichnet wird, oder sieben
> Verlaufsstopps. Erzeuge deine Grafiken aus dieser Ausgabe und erzeuge sie neu, wenn sie sich
> ändert. Wer ein Bild statt einer Tabelle braucht: `/branding/icon/{motif}/{paint}.svg` liefert das
> Symbol als seine abgerundete Kachel, ohne Sitzung.
>
> Setzen lässt sich keins von beiden: Ein *anderer* Wert wird mit `invalidProperties` abgelehnt, ein
> Echo angenommen — genau wie bei `logoStyle`. Das Symbol wird in der Web-Oberfläche gewählt.

> **Der Radius gilt für Flächen, nicht für Bedienelemente.** Modale, das Verfassen-Fenster,
> Dropdowns, Menüs und Toasts nehmen `--app-radius`. Buttons, Eingabefelder, Chips und
> Listenzeilen behalten einen *festen* kleinen Radius — sie dürfen nicht auf 2rem-Ecken
> anwachsen. Diese Unterscheidung ist Absicht und wird leicht falsch gemacht.

### Semantische Farb-Tokens

Verweise nie auf rohe Palettenwerte. Bau deinen Client gegen denselben Satz semantischer Tokens,
den auch das CSS verwendet, damit ein Themewechsel alles auf einen Schlag neu auflöst. Die
kanonische Liste steht im `@theme inline`-Block von [app.css](../assets/styles/app.css):

| Token | Verwendung |
|---|---|
| `surface` | Hintergrund von Karten und Flächen. |
| `line` | Haarfeine Trenner (sehr geringes Alpha). |
| `raised` / `hover` | Dezente erhabene Füllungen und Hover-Zustände. |
| `ink` / `ink-soft` / `ink-muted` / `ink-faint` | Text, in vier abnehmenden Gewichtungen. |
| `accent` / `accent-strong` / `accent-soft` / `accent-ink` | Der Akzent und seine Varianten. |
| `sunken` | Vertiefte Mulden (Eingabehintergründe, Codeblöcke). |
| `field` / `field-border` | Formularelemente. |
| `danger` / `warning` / `success` / `info` | Status. Jedes hat eine `-soft`-Hintergrundvariante. |
| `inverse` / `inverse-ink` | Tooltips und invertierte Chips. |

Zusammengesetzte Flächen: `pane` (Karte mit Rand und Schatten), `pane-flat` (ohne Schatten),
`popover` (**vollständig deckend** — ein transluzentes Dropdown über einem Fotoraster ist
unlesbar), `main-pane` (die Inhaltskarte, beachtet `mainTint`/`mainAlpha`) und `app-bg` (der
Verlauf beziehungsweise das Bild im Hintergrund plus Schleier).

### Das Mail-Sheet — wo das Theme endet, und wie es endet

Gerenderte Mail-Inhalte übernehmen die Palette der App nicht. Mail kommt für einen weißen
Hintergrund verfasst an, ihr eine dunkle Fläche zu geben ergibt also schwarzen Text auf Schwarz.
Die `mail-sheet`-Utility der Web-Oberfläche deklariert die Palettenkanäle lokal neu, damit
*alles darin* — einschließlich deiner eigenen Rahmenelemente, falls du welche verschachtelst — zu
hellen Werten auflöst.

**Im Web ist das das helle Sheet, und in einem dunklen Theme ist es eine Wahl.** Auf einem
Telefon geht das nicht: Eine Mail-App, deren Lesebereich der eine Bildschirm ist, der nachts weiß
bleibt, ist nicht akzeptabel, und Nutzerinnen werden das auch sagen. Seit #230 macht es das Web
wie die Telefone: Ist `darkReading` im Erscheinungsbild an (die Vorgabe), ist das Sheet eines
dunklen Themes dessen eigene Hauptfläche, und jede Nachricht wird wie unten umgefärbt oder
neu gezeichnet, mit **Wie gesendet anzeigen** darüber (die dritte Zeile kommt dort nicht vor: Der Sanitizer
schreibt das `<style>` einer Mail in Inline-Stile um, und ihre Media Queries gehen dabei
verloren). Aus, bleibt das Sheet in jedem Theme hell. Ein nativer Client
darf `darkReading` lesen, um es genauso zu machen; die Telefon-Apps passen in jedem dunklen Theme
ohnehin an.

Ein Client sollte also dunkel rendern — aber **nicht, indem er alles invertiert**, denn
das ist der Ansatz, der verlässlich kaputt aussieht. Fotos kommen als Negative heraus, Logos in
den falschen Markenfarben, und eine Nachricht, die bereits eigene dunkle Stile mitbringt,
invertiert doppelt zu etwas, das schlimmer ist als beide Extreme.

Wähl je Nachricht eine Strategie, ausgehend davon, was ihr HTML über sich selbst aussagt:

| Die Nachricht | Was zu tun ist |
|---|---|
| Bringt keine eigenen Farben mit — eine getippte Antwort, die meiste private Mail | **Style sie neu** in deiner dunklen Palette. Nichts wird invertiert, also kann nichts wie ein Negativ aussehen. Das ist das beste erreichbare Ergebnis. |
| Hat eine eigene Palette — Newsletter, alles Gestaltete | **Invertiere mit `hue-rotate(180deg)`**, und invertiere `img`, `picture`, `video`, `svg` und Elemente mit Hintergrundbild anschließend *zurück*. Diese zweite Regel ist die, die alle vergessen, und sie auszulassen ist es, was der Invertierung ihren Ruf eingebracht hat. |
| Deklariert bereits `prefers-color-scheme` | Sag ihr, das Schema sei dunkel, und **lass sie in Ruhe.** Die Absenderin hat die Arbeit gemacht. |
| Alles davon, im hellen Erscheinungsbild | Rendere genau so, wie es gesendet wurde. |

Daraus folgt zweierlei. **Biete überall dort einen Weg zurück zum Original an, wo du eine
Nachricht umgeformt hast** — die Invertierung geht bei mancher Mail daneben, und wenn einem
gesagt wird, eine verhunzte Nachricht sei in Ordnung, ist das schlimmer, als zu sehen, dass sie
verhunzt ist. Und beachte, dass `invert`+`hue-rotate` eine Matrixnäherung ist und keine echte
HSL-Rotation; hin- und zurückgedrehte Farben kommen also entsättigt zurück, die kräftigen sichtbar
(ein gelber Knopf wird beige), und das ist der Preis der Technik.

**Das Web zahlt ihn nicht mehr.** Es zeichnet eine Mail mit eigener Palette stattdessen Farbe für
Farbe neu, in OKLab: Die Seite wird zum Sheet, eine weiße Karte auf grauer Seite hebt
sich mit dem gesendeten Kontrast davon ab, ein heller Ton zu einem dunklen Ton derselben Farbe, graue
Schrift tauscht die Enden, und kräftige oder schon dunkle Farben bleiben, wobei Schrift aufgehellt
wird, bis sie mit 4,5:1 lesbar ist. Nichts wird gefiltert, also müssen Bilder auch nicht
zurückgedreht werden. Das Invertieren ist der Rückfall. Der Code ist `plan()` in
`templates/mail/_frame_script.js`, schlichtes JavaScript, das ein Client mit Webansicht übernehmen
kann; wo das nicht geht, ist Invertieren weiterhin in Ordnung.

Was sich nicht geändert hat: **Reich niemals das *Theme* der Nutzerin in den Nachrichtenrenderer
weiter.** Die Nachricht bekommt eine der obigen Behandlungen, berechnet aus dem Sheet und seiner
Schriftfarbe, nicht die Akzentfarbe, nicht das
Flächen-Alpha und nicht das Hintergrundbild.

### Layout und Navigation

**Desktop / Tablet (≥768px)** — drei Bereiche:

```
┌──────────────────────────────────────────────┐
│ topbar: search, sync, account, settings      │
├────────────┬─────────────────────────────────┤
│ sidebar    │ list        │ reading pane      │
│ Compose ▸  │ (threads)   │ (thread)          │
│ Inbox   12 │             │                   │
│ Starred    │             │                   │
│ Sent       │             │                   │
│ Labels…    │             │                   │
└────────────┴─────────────────────────────────┘
```

Die Seitenleiste klappt zu einer **56px breiten Icon-Leiste** zusammen (Zustand bleibt erhalten;
im Web wird er vor dem ersten Zeichnen angewandt, damit die breite Seitenleiste nie aufblitzt).
Aktive und überfahrene Navigationszeilen verwenden eine Pille im Gmail-Stil, die links über den
Rand hinausläuft und rechts mit vollem Radius abschließt.

**Mobil (<768px)** — die Seitenleiste wird zu einer **einfahrenden Schublade über einem
Hintergrundschleier**, und Liste und Lesebereich werden zu **zwei gestapelten Flächen**: Ein Tipp
auf eine Zeile ersetzt die Liste durch die Konversation, und Zurück führt zur Liste. Im Web wird
das mit `history.pushState` gemacht, sodass der Zurück-Knopf von Gerät oder Browser natürlich
funktioniert — ein nativer Client sollte das auf ein normales Push auf den Navigationsstapel
abbilden.

Das Verfassen ist mobil **bildschirmfüllend**; auf dem Desktop ist es ein **angedocktes Fenster**
unten rechts (`fixed bottom-4 right-6`), und mehrere können gleichzeitig offen sein.

### Die Listenzeile

Aus [`_thread_row.html.twig`](../templates/_partials/_thread_row.html.twig); eine Zeile zeigt:

- **Beteiligte** — alle, die in der Konversation geschrieben haben, älteste zuerst. Nicht die
  neueste Absenderin; das ließ jede Konversation, die man beantwortet hatte, so aussehen, als
  käme sie von einem selbst.
- **Betreff**, mit Rückfall auf ein übersetztes „(kein Betreff)".
- **Ausschnitt** — die ersten rund 100 Zeichen des Klartextkörpers der neuesten Nachricht, ohne
  Tags.
- **Anzahl der Nachrichten**, wenn > 1.
- **Datum** — Zeit der letzten Nachricht.
- **Zustandsmerkmale**: ungelesen (Schriftschnitt/Indikator), markiert, Büroklammer für Anhänge.
- **Hover-Aktionen** (Desktop): archivieren, in den Papierkorb, zurückstellen, gelesen/ungelesen
  markieren, Label.

Ungelesen und markiert stehen als `data-unread` / `data-starred` an der Zeile, sodass das Styling
am Zustand hängt statt an duplizierten Klassen. Mach das nach: eine Zeilenkomponente,
zustandsgesteuert.

**Entwurfsregel (subtil, mach sie richtig):** Eine Zeile öffnet die *Verfassen*-Oberfläche statt
des Lesebereichs nur dann, wenn die Zeile der Entwurf **ist** — also eine Konversation, die eine
einzelne Entwurfsnachricht enthält, oder eine nackte Entwurfszeile. Eine echte Konversation, die
eine ungesendete Antwort trägt, öffnet weiterhin die Konversation, und dieser Entwurf wird von
innerhalb des Lesebereichs bearbeitet. In der Entwurfsliste wird das überstimmt: Dort öffnet jede
Zeile ihren Entwurf.

### Bewegung, Geste und Berührung

- **Bewegung ist funktional, nicht dekorativ.** Schublade fährt ein, Fläche wechselt, Toast
  kommt und geht. Keine Federphysik, kein Parallaxe-Effekt, keine Heldenanimationen auf
  Mail-Zeilen.
- **Beachte reduzierte Transparenz.** Das CSS erzwingt `paneAlpha: 1`, `popoverAlpha: 1`,
  `paneBlur: 0`, `scrimAlpha: 0` unter `prefers-reduced-transparency: reduce`. Mach dasselbe, und
  beachte auch reduzierte Bewegung.
- **Sichere Bereiche.** Die Web-App läuft mit `viewport-fit=cover` und polstert per
  `env(safe-area-inset-*)`. Native Clients bekommen das geschenkt, dürfen aber weder das
  Verfassen-Dock noch die Werkzeugleiste unter dem Home-Indikator sitzen lassen.
- **Die Web-App hat keine Wischgesten auf Zeilen** — Aktionen sind Buttons. Ein nativer Client
  *sollte* Wischen zum Archivieren und in den Papierkorb ergänzen, denn das ist das
  Plattform-Idiom; achte nur darauf, dass alles, was ein Wisch tut, auch über ein ausdrückliches
  Bedienelement erreichbar und rückgängig zu machen ist.
- **Nichts scrollt die Seite seitwärts.** Flächen scrollen ihren eigenen Überlauf. Werkzeugleisten,
  die nicht passen, scrollen horizontal mit ausgeblendeter Bildlaufleiste.

### Texte und Tonfall

Die tatsächlichen Zeichenketten stehen in [translations/](../translations/). Das Register ist
durchgehend ruhig, konkret und eher kleingeschrieben — schlichte Sätze, keine Ausrufezeichen, kein
„Hoppla!". Fehler benennen die Ursache. Die Oberfläche wird auf **Englisch und Deutsch**
ausgeliefert; wenn du Zeichenketten ergänzt, ergänze beide, und entwirf dafür, dass Deutsch etwa
30 % länger ist.

### Grundlinie für Barrierefreiheit

- Texteingaben werden auf kleinen Bildschirmen mit ≥16px gerendert (darunter zoomt iOS beim
  Fokussieren ungeachtet der Viewport-Einstellungen). Halte dich daran.
- Alles Anklickbare muss anklickbar aussehen und sich so verhalten, und alles, was mit dem Zeiger
  erreichbar ist, muss auch per Tastatur und Screenreader erreichbar sein.
- Bedienelemente, die nur aus einem Icon bestehen, tragen in der Web-Oberfläche `aria-label`s.
  Setz native Barrierefreiheitsbeschriftungen.
- Der Kontrast muss in allen sechs Themes halten, und genau dafür gibt es die semantischen Tokens.

---

## 3. Die API

### Welche API du verwenden sollst

plMail stellt unter `/jmap` **JMAP** bereit (RFC 8620 / RFC 8621). **Das ist die API für
Drittanbieter- und native Clients.** Sie ist die einzige stabile, dokumentierte, versionierte
Oberfläche.

Die eigenen Routen der Web-Oberfläche (`/mail/*`, `/compose/*`, `/settings/*`) liefern **HTML und
Turbo Streams**, kein JSON. Sie sind intern, unversioniert, CSRF-geschützt und werden sich ohne
Ankündigung ändern. Bau nicht dagegen.

Bekannte JMAP-Clients, die bereits gegen diesen Server funktionieren: **ltt.rs** (Bearer) und
**Sterna** (Basic). Gegen einen von ihnen zu testen ist der schnellste Weg, deine eigene
Implementierung auf Plausibilität zu prüfen.

### Authentifizierung

Die JMAP-Firewall ist **zustandslos** und akzeptiert zwei Arten von Anmeldegeheimnissen.

**App-Passwörter — heute verfügbar, und das, was du verwenden solltest.**

Die Nutzerin legt eines unter **Einstellungen → App-Passwörter** an. Das Geheimnis wird genau
einmal angezeigt und sieht so aus:

```
plmail_<64 hex chars>
```

Serverseitig wird nur ein SHA-256-Digest gespeichert, dazu ein 6 Zeichen langer Hinweis, damit
die Liste zeigen kann, welches welches ist. Token sind **nutzerbezogen, nicht kontobezogen**: Ein
Anmeldegeheimnis zählt jedes verbundene Mail-Konto auf. Sie lassen sich einzeln widerrufen.
`lastUsedAt` wird höchstens alle 5 Minuten aktualisiert, es ist also ein grobes Signal für
„kürzlich aktiv" und kein Prüfprotokoll.

Schick es auf eine der beiden Arten:

```http
Authorization: Bearer plmail_abc123…
```

```http
Authorization: Basic base64(user@example.com:plmail_abc123…)
```

Wenn du Basic schickst, **wird** der Benutzername gegen die Eigentümerin des Tokens geprüft —
eine falsche Adresse wird mit einer klaren Meldung abgelehnt, statt dass stillschweigend als
diejenige agiert wird, der das Token gehört.

**JWT — verdrahtet, aber noch nicht ausstellbar.** Die Firewall akzeptiert JWTs (für eine
künftige eigene App), und der Server erzeugt beim ersten Start ein Schlüsselpaar, aber **es gibt
derzeit keinen Endpunkt, der eines ausstellt**. Ein `Bearer`-Token, das mit `plmail_` beginnt,
wird zum App-Passwort-Authenticator geleitet; alles andere fällt an JWT durch.

Heute baust du gegen App-Passwörter. Aber wenn du die *eigene* App schreibst, ist ein
ordentlicher Anmelde-Endpunkt, der kurzlebige JWTs ausstellt, genau die Art Sache, um die man
bitten sollte — die meiste Verkabelung ist schon da. Täusch keine Session-Schicht über
App-Passwörtern vor, um darum herumzukommen; frag.

**Form eines Fehlschlags** — `401` mit `application/problem+json` und einer Aufforderung
`WWW-Authenticate: Basic realm="plMail JMAP"`:

```json
{ "type": "urn:ietf:params:jmap:error:unauthorized", "status": 401, "detail": "Invalid or revoked app password." }
```

### Die Session finden

```http
GET /.well-known/jmap        (or GET /jmap/session)
Authorization: Bearer plmail_…
```

Liefert das Session-Objekt. Alles Weitere wird daraus entdeckt — **verdrahte die anderen Pfade
niemals fest**, und lies `apiUrl` und Konsorten immer wieder von hier:

```json
{
  "capabilities": {
    "urn:ietf:params:jmap:core": {
      "maxSizeUpload": 50000000,
      "maxConcurrentUpload": 4,
      "maxSizeRequestObject": 10000000,
      "maxConcurrentRequests": 4,
      "maxCallsInRequest": 32,
      "maxObjectsInGet": 500,
      "maxObjectsInSet": 500,
      "collationAlgorithms": ["i;ascii-numeric", "i;ascii-casemap", "i;unicode-casemap"]
    },
    "urn:ietf:params:jmap:mail": {},
    "urn:ietf:params:jmap:submission": {},
    "urn:plmail:params:jmap:push": {
      "vapidPublicKey": "BN…",
      "fcm": true,
      "fcmConfig": {
        "projectId": "plmail-abc123",
        "applicationId": "1:1234567890:android:0123456789abcdef",
        "apiKey": "AIza…",
        "senderId": "1234567890",
        "packageName": "de.pluetzner.plmail"
      }
    }
  },
  "accounts": {
    "7": {
      "name": "me@example.com",
      "isPersonal": true,
      "isReadOnly": false,
      "accountCapabilities": {
        "urn:ietf:params:jmap:mail": {
          "maxMailboxesPerEmail": null,
          "maxMailboxDepth": null,
          "maxSizeMailboxName": 255,
          "maxSizeAttachmentsPerEmail": 50000000,
          "emailQuerySortOptions": ["receivedAt", "sentAt", "from", "to", "subject", "size", "pinned", "relevance"],
          "mayCreateTopLevelMailbox": true
        },
        "urn:ietf:params:jmap:submission": {
          "maxDelayedSend": 2592000,
          "submissionExtensions": { "FUTURERELEASE": ["HOLDFOR", "HOLDUNTIL"] }
        }
      }
    }
  },
  "primaryAccounts": { "urn:ietf:params:jmap:mail": "7" },
  "username": "me@example.com",
  "apiUrl": "https://mail.example.com/jmap/api",
  "downloadUrl": "https://mail.example.com/jmap/download/{accountId}/{blobId}/{name}?accept={type}",
  "uploadUrl":   "https://mail.example.com/jmap/upload/{accountId}",
  "eventSourceUrl": "https://mail.example.com/jmap/eventsource?types={types}&closeafter={closeafter}&ping={ping}",
  "state": "…"
}
```

**Entscheidendes Modellierungsdetail:** *Je verbundenem Mail-Konto wird ein JMAP-Konto
offengelegt.* Eine Nutzerin mit drei Postfächern sieht unter einer Anmeldung drei JMAP-Konten.
**Der vereinigte Posteingang ist Sache des Clients** — du führst eine `Email/query` je Konto aus
und führst die Ergebnisse selbst zusammen, sortiert nach `receivedAt`. Es gibt keine
serverseitige kontoübergreifende Abfrage.

`urn:plmail:params:jmap:push` ist eine **Herstellererweiterung**, die beschreibt, über welche
Push-Transporte diese Instanz tatsächlich zustellen kann; RFC 8620 definiert für nichts davon
einen standardisierten Platz.

| Schlüssel | Bedeutung |
|---|---|
| `vapidPublicKey` | Dein `applicationServerKey` für eine Web-Push-Subscription. **Leer** heißt, Web Push ist nicht konfiguriert — biete es dann nicht an. |
| `fcm` | Ob Firebase konfiguriert *und* eingeschaltet ist. Immer vorhanden, `true` oder `false`. |
| `fcmConfig` | Die Eingaben für Androids `FirebaseOptions.Builder`. **Fehlt vollständig, wenn `fcm` false ist** — nicht null. |
| `fcmEncryption` | `true`, wenn eine FCM-Subscription `keys` tragen darf und der Server Nutzlasten mit Inhalt versiegelt — siehe [Versiegelte Nutzlasten über FCM](#versiegelte-nutzlasten-über-fcm). Fehlt auf einem Server, der das noch nicht kann und `keys` bei einem FCM-Create ablehnt. |

`fcm` ist immer vorhanden, damit du „dieser Server kann kein FCM" von „dieser Server ist älter als
FCM" unterscheiden kannst; die richtige Reaktion ist jeweils die entgegengesetzte. Bei `fcmConfig`
gilt aus dem entgegengesetzten Grund die entgegengesetzte Regel: Ein Null-Objekt verleitet dazu,
`.projectId` davon zu lesen und null zu bekommen, ein fehlender Schlüssel lässt sich nicht
dereferenzieren. Prüfe zuerst `fcm`.

Beachte: `capabilities` weist den Push-URN aus, aber die *unterstützte* `using`-Liste besteht nur
aus Core, Mail und Submission. Setz den Push-URN nicht in `using`.

#### Push auf Android

Web Push setzt einen **Push-Dienst** voraus: etwas, dem die Endpunkt-URL gehört, das die
Verbindung zum Gerät hält und den verschlüsselten POST des Servers entgegennimmt. Browser bringen
so etwas mit. Eine native Android-App nicht, und Androids eigener Dienst ist FCM, der sein
eigenes Protokoll spricht — der `WebPushSender` kann nicht dorthin posten.

Ein Android-Client hat also drei Möglichkeiten:

1. **UnifiedPush.** Die Nutzerin installiert eine *Distributor*-App; die liefert einen Endpunkt
   nach RFC 8030 und entschlüsselt die `aes128gcm`-Nutzlast nach RFC 8291, die dieser Server
   ohnehin schon sendet. Überhaupt keine Serverkonfiguration.
2. **Firebase.** Nichts, was die Nutzerin installieren müsste, und das, was die meisten
   Android-Nutzerinnen erwarten. Unterstützt, seit der Server einen `FcmSender` hat; die
   Administration muss vorher die Zugangsdaten eines Firebase-Projekts einfügen — Google erfährt
   dann, dass eine Nachricht angekommen ist und wann.
3. **Ein eingebetteter Distributor**, bei dem die App den Socket selbst hält. Kostet je App
   einen Vordergrunddienst und eine dauerhafte Benachrichtigung.

**Firebase gegen eine selbstgehostete Instanz initialisieren.** Die übliche Android-Anordnung —
eine `google-services.json`, die zur Bauzeit verarbeitet wird — kann hier nicht funktionieren: Ein
APK bedient jede Installation, und jede Installation hat ihr eigenes Firebase-Projekt. Also
veröffentlicht der Server stattdessen die vier öffentlichen Werte als `fcmConfig` oben, und du
baust `FirebaseOptions` zur Laufzeit daraus, nachdem du die Session geholt hast:

```kotlin
val options = FirebaseOptions.Builder()
    .setProjectId(config.projectId)
    .setApplicationId(config.applicationId)
    .setApiKey(config.apiKey)
    .setGcmSenderId(config.senderId)
    .build()
```

Alle vier stecken im APK jeder Firebase-App und sind ihrer Natur nach öffentlich; der
Dienstkonto-Schlüssel, der tatsächlich *senden* kann, verlässt den Server nie. Hat die Instanz
mehrere Android-Pakete registriert, wird `de.pluetzner.plmail` (die App aus dem Play Store)
veröffentlicht, sofern vorhanden, dann `de.plmail.google` (die auf GitHub veröffentlichten APKs),
sonst der erste registrierte Client.

`packageName` ist der fünfte Wert und der einzige, der kein Eingabewert für `FirebaseOptions` ist:
Es ist das Android-Paket, für das die anderen vier registriert wurden, veröffentlicht damit ein
Client es mit seinem eigenen vergleichen kann. Firebase bindet eine `mobilesdk_app_id` an genau
ein Paket und weist eine Registrierung aus jedem anderen ab — eine Instanz, deren Projekt ein
Paket registriert, das dein Build nicht verwendet, ist also vollständig, gültig, laut Admin-Seite
aktiv und dennoch nicht zustellbar. Vergleiche den Wert, bevor du `register()` aufrufst, und nenne
beide Namen; sonst ist der Fehler von einem defekten Firebase nicht zu unterscheiden. **Ein
fehlender oder leerer `packageName` bedeutet unbekannt, nicht falsch**: Jeder Server, der älter ist
als dieses Feld, veröffentlicht vier Werte und nichts weiter.

Für (1) kann dieses Repository auch gleich den Push-Dienst liefern, damit Selbsthostende keinen
suchen müssen:

```bash
docker compose --profile push up -d ntfy
```

Das ist die ganze Einrichtung. Es ist standardmäßig aus, fügt keinen plMail-Code hinzu und
braucht keinerlei eigene Konfiguration: Die Endpunkt-URL wird aus dem beim ersten Start gesetzten
`SERVER_NAME` abgeleitet, denn der Host, den die Telefone ohnehin schon erreichen, ist das
Einzige, was sie sein muss. Überschreib `NTFY_BASE_URL`, wenn Push woanders leben soll.

Die abgeleitete URL ist `http://$SERVER_NAME:8090`. Zwei Konsequenzen, die man kennen sollte. Sie
lässt sich nicht so hinter dem eigenen Caddy der App an einem Pfad einfalten, wie der
Mercure-Hub unter `/.well-known/mercure` liegt — ntfy verweigert beim Start eine `base-url` mit
Pfad —, deshalb bekommt sie einen eigenen Port. Und die Endpunkt-URL ist selbst das Geheimnis;
zum offenen Internet hin willst du also TLS davor und `NTFY_BASE_URL` auf die https-Adresse
gesetzt, während im LAN oder über Tailscale der Standard so genügt, wie er ist.

Sie ist in jeden ausgegebenen Endpunkt eingebacken, sie später zu ändern zwingt also jedes Gerät
zur Neuregistrierung.

Auf einer LAN- oder Tailscale-Adresse musst du dem Server außerdem sagen, dass der Endpunkt so
gemeint ist: Push-Endpunkte auf einer privaten Adresse werden abgewiesen, solange ihr Host nicht in
`PUSH_ALLOWED_HOSTS` steht, denn der Server schickt bei jeder Änderung einen POST dorthin. Setz die
Variable auf denselben Host wie `SERVER_NAME`.

Nutzlasten werden zum geräteeigenen Schlüssel verschlüsselt, bevor sie dort ankommen; der
Push-Dienst kann Mail also nicht lesen, welchen du auch nimmst. Er erfährt aber, *wann* Mail
ankommt, und das ist das Argument dafür, einen eigenen zu betreiben statt eines öffentlichen.

### Der API-Endpunkt

```http
POST /jmap/api
Content-Type: application/json
Authorization: Bearer plmail_…
```

```json
{
  "using": ["urn:ietf:params:jmap:core", "urn:ietf:params:jmap:mail"],
  "methodCalls": [
    ["Email/query", { "accountId": "7", "filter": { "inMailbox": "42" }, "sort": [{ "property": "receivedAt", "isAscending": false }], "limit": 50 }, "q0"],
    ["Email/get",   { "accountId": "7", "#ids": { "resultOf": "q0", "name": "Email/query", "path": "/ids" }, "properties": ["id","threadId","subject","from","receivedAt","preview","keywords","hasAttachment","mailboxIds"] }, "g0"]
  ]
}
```

Rückverweise (`#ids`) werden unterstützt und sind der vorgesehene Weg, Query und Get in einem
Roundtrip zu paaren — über eine langsame Heimleitung wichtig.

Zwei Argumentdetails, deren Nachlesen billiger ist als ihre Fehlersuche:

- **`accountId` muss eine JSON-Zeichenkette sein.** Eine ganze Zahl wird mit `invalidArguments`
  abgelehnt, nicht umgewandelt.
- **`Email/get` liefert `list` in Repository-Reihenfolge, nicht in der, die du angefragt hast**,
  und berechnet `notFound` über die Differenz. Wenn du es mit `Email/query` gepaart hast, musst
  du das Ergebnis selbst gegen die `ids` der Abfrage neu sortieren, sonst kommt deine Liste nach
  Datenbank-ID sortiert an.

Fehler auf Anfrageebene kommen als `application/problem+json` mit Status 400 und einem `type` von
`urn:ietf:params:jmap:error:notJSON` / `notRequest` / `unknownCapability` zurück.

### Implementierte Methoden

Alles, was in [`src/Jmap/Method/`](../src/Jmap/Method/) registriert ist:

| Methode | Anmerkungen |
|---|---|
| `Core/echo` | |
| `PushSubscription/get` / `PushSubscription/set` | Keine `accountId`; je Nutzerin. |
| `Mailbox/get` / `Mailbox/query` / `Mailbox/changes` / `Mailbox/set` | `Mailbox/set` nimmt `"plmail:renameScope": "account"`, um für ein Konto umzubenennen; siehe [Listenansicht](#listenansicht-urnplmailparamsjmaplistview). |
| `Email/get` / `Email/query` / `Email/changes` / `Email/set` | `/get` hat zwei plMail-Erweiterungen, jede nur, wenn sie mit Namen abgefragt wird: `replyFrom` und `senderPicture`. |
| `Thread/get` / `Thread/changes` | `/get` trägt vier plMail-Erweiterungen: `snoozedUntil`, `category`, `inboxTab`, `isNew`. |
| `Thread/set` | plMail-Erweiterung. `snoozedUntil`, `isNew`, `inboxTab` und die Anweisung `moveTo` — siehe [Verschieben](#verschieben-threadset-moveto) und §4. |
| `InboxTab/get` / `InboxTab/changes` / `InboxTab/set` | `urn:plmail:params:jmap:inboxtabs`. Die Tabs der Nutzerin, an jedem Konto dieselben. Siehe [Posteingangs-Tabs](#posteingangs-tabs-urnplmailparamsjmapinboxtabs). |
| `UnifiedInbox/get` / `UnifiedInbox/changes` / `UnifiedInbox/set` | `urn:plmail:params:jmap:unifiedinboxes`. Die Sammel-Posteingänge der Nutzerin und ihre Konten, an jedem Konto dieselben. Siehe [Sammel-Posteingänge](#sammel-posteingänge-urnplmailparamsjmapunifiedinboxes). |
| `LabelGroup/get` / `LabelGroup/changes` / `LabelGroup/set` / `LabelGroup/apply` | `urn:plmail:params:jmap:labelgroups`. Die Zeilen der zusammengeführten Labelliste und die Mailboxen jeder Zeile; eigene Farbe und Ausblenden; Label vergeben und Verschieben nach auf eine Zeile. Siehe [Label-Gruppen](#label-gruppen-urnplmailparamsjmaplabelgroups). |
| `SearchSnippet/get` | |
| `Calendar/get` / `Calendar/changes` | `urn:ietf:params:jmap:calendars`, in der Form des Entwurfs. Jeder Kalender liegt im Konto seines Eigentümers: einem Mail-Konto, einer Verbindung (`c<id>`) oder `local`. |
| `CalendarEvent/get` / `CalendarEvent/query` / `CalendarEvent/set` / `CalendarEvent/changes` | Eine ID ist die Serie, nicht eine Termininstanz; `/query` verlangt einen Zeitraum, und `expandRecurrences: true` lässt sie je Termininstanz antworten. |
| `TaskList/get` / `TaskList/changes` / `TaskList/set`, `Task/get` / `Task/changes` / `Task/set` / `Task/query` / `Task/queryChanges` | `urn:ietf:params:jmap:tasks`, draft-ietf-jmap-tasks-07, jede Liste im Konto ihres Eigentümers, wie Kalender. Ein Schritt ist eine Task mit `plmail.org:parentId`; „Mein Tag“ ist eine Ansicht nach Daten. Siehe [Aufgaben](internals/jmap.md#aufgaben). |
| `EmailSubmission/get` / `EmailSubmission/set` / `EmailSubmission/changes` | |
| `Identity/get` / `Identity/set` | `bcc` ist die Standard-Bcc der Adresse aus den Einstellungen und schreibbar; plMail ergänzt `bccInherited`. Siehe [Identitäten](#identities-bcc). `replyTo` ist das Standard-Reply-To der Adresse, auf dieselbe Weise, mit `replyToInherited`. `/get` trägt außerdem `replyHtmlSignature` und `replyTextSignature`, nur lesbar: womit eine Antwort von dieser Identität unterschreibt; das weicht von `htmlSignature` ab, wenn das Konto eine Signatur für Antworten hat. Unterschreib Antworten damit und neue Mails mit den RFC-Eigenschaften. |
| `Template/get` / `Template/set` / `Template/render` | `urn:plmail:params:jmap:templates`. Kein `accountId`-Argument bei get und set; pro Benutzer. Siehe [Vorlagen](#vorlagen). |
| `TemplateFolder/get` / `TemplateFolder/set` | Dieselbe Capability. Die Ordner, die ein Benutzer angelegt hat; die Konto-Ordner des Web-Baums sind keine Objekte. |
| `Email/import` | RFC 8621 §4.8, plus das plMail-Argument `fingerprints` für einen verschlüsselten Entwurf. Siehe [Ende-zu-Ende-Verschlüsselung](#ende-zu-ende-verschlüsselung-urnplmailparamsjmapkeys). |
| `Keyring/get` / `ContactKey/get` / `ContactKey/lookup` / `ContactKey/smimeSigner` / `RecipientPolicy/set` / `DecryptedMail/pending` / `DecryptedMail/store` | `urn:plmail:params:jmap:keys`. Siehe [Ende-zu-Ende-Verschlüsselung](#ende-zu-ende-verschlüsselung-urnplmailparamsjmapkeys). |
| `SharedMailbox/get` / `SharedMailbox/set` | `urn:plmail:params:jmap:shared-mailbox`. Die eigenen Einstellungen eines Mitglieds für jedes mit ihm geteilte Postfach; kein `accountId`-Argument. Siehe [Geteilte Postfächer](#geteilte-postfächer-urnplmailparamsjmapshared-mailbox). |
| `AiJob/get` / `AiJob/set` | `urn:plmail:params:jmap:ai`. Schreibhilfe, Zusammenfassungen und Übersetzungen als Jobs zum Abfragen. Siehe [KI-Funktionen](#ki-funktionen-urnplmailparamsjmapai). |
| `AddressBook/get` / `AddressBook/changes`, `ContactCard/get` / `ContactCard/changes` / `ContactCard/query` / `ContactCard/set` | `urn:ietf:params:jmap:contacts`, RFC 9610, Karten in JSContact (RFC 9553). Jedes Adressbuch liegt im Konto seines Eigentümers, wie Kalender. Das Adressbuch, auf dem du aufbauen solltest. |
| `Contact/autocomplete` / `Contact/query` / `Contact/get` / `Contact/set` / `Contact/referenceEmails` / `Contact/duplicates` / `Contact/merge` / `Contact/mergeUndo` | `urn:plmail:params:jmap:contacts`, plMails eigene. `autocomplete` reiht Empfängervorschläge aus Adressen, die in Mails vorkamen, und aus den Adressbüchern (`inAddressBook: true`); `duplicates`, `merge` und `mergeUndo` finden und vereinen doppelte Kontakte. Ihr `get`, `query` und `set` überschneiden sich mit den IETF-Methoden darüber und sind für die heutigen Apps da; ein neuer Client nimmt `ContactCard/*`. |
| `Appearance/get` / `Appearance/set` | `urn:plmail:params:jmap:appearance`. Kein `accountId`; pro Benutzer. Siehe [Das Erscheinungsmodell mit zwei Achsen](#das-erscheinungsmodell-mit-zwei-achsen). |
| `NotificationSettings/get` / `NotificationSettings/set` | `urn:plmail:params:jmap:notifications`. Siehe [Benachrichtigungs-Einstellungen](#benachrichtigungs-einstellungen-urnplmailparamsjmapnotifications). |
| `TrustedImageSender/get` / `TrustedImageSender/set` | `urn:plmail:params:jmap:remoteimages`. Siehe [Externe Bilder](#externe-bilder-urnplmailparamsjmapremoteimages). |
| `Email/react` / `Email/unreact` | `urn:plmail:params:jmap:reactions`. Siehe [Reaktionen](#reaktionen-urnplmailparamsjmapreactions). |
| `Email/purge` | `urn:plmail:params:jmap:disposal`. Löscht Mail aus Papierkorb oder Spam endgültig. Siehe [Endgültig löschen](#endgültig-löschen-urnplmailparamsjmapdisposal). |
| `AttachmentPreview/get` | `urn:plmail:params:jmap:attachmentpreview`. Der Dokumentbetrachter des Webs für eine App. Siehe [Anhangsvorschau](#anhangsvorschau-urnplmailparamsjmapattachmentpreview). |
| `Integration/get` / `Integration/upload` / `Integration/browse` / `Integration/fetch` | `urn:plmail:params:jmap:integrations`. Siehe [Anhänge in Integrationen speichern](#anhänge-in-integrationen-speichern-urnplmailparamsjmapintegrations). |
| `Blob/copy` | RFC 8620 §6.3 ([#940](https://github.com/karatektus/pl_mail/issues/940)): kopiert Uploads, Anhänge (`p-`) und Nachrichten (`m-`) zwischen zwei Konten des Benutzers; jede Kopie ist ein Upload des Zielkontos, wie ihn `POST /jmap/upload` anlegen würde. Nutze es, wenn das Absender-Konto eines Entwurfs wechselt, damit seine Anhänge mitgehen, ohne durch den Client zu laufen. Ein Blob, der nicht zum Quellkonto gehört, ist `blobNotFound`. |

**Heute nicht implementiert.** Nichts davon ist ein bewusster Ausschluss — es wurde bisher nur
nicht gebraucht. Wenn dein Client etwas davon will, **frag danach, statt darum herum zu
konstruieren** (siehe [§0](#0-lies-das-zuerst-der-server-wird-aktiv-weiterentwickelt)):

- **`Email/queryChanges` und `Mailbox/queryChanges` gibt es nicht.** `Email/query` liefert
  `canCalculateChanges: false`. Um eine Liste aufzufrischen, führst du die Abfrage erneut aus.
  Nimm `Email/changes` für das Delta auf Objektebene und frag für die Sortierung neu ab.
- **Anchor-basiertes Paging wird nicht unterstützt.** `anchor` löst `unsupportedFilter` aus; nimm
  `position` + `limit`. Negative Positionen (Verankern vom Ende her) werden **von `Email/query`**
  abgelehnt; `Mailbox/query` nimmt sie an und verankert vom Ende.
- **`Email/query` liefert `total`, außer du schickst `calculateTotal: false`; `Mailbox/query` nur
  mit `calculateTotal: true`.** Das Zählen ist eine zweite Abfrage, ein Pager ohne Anzeige der
  Anzahl sollte also `false` schicken.
- **`VacationResponse/*`** fehlt. `SearchSnippet/get` nicht — es stand hier als fehlend, während
  `SearchSnippetGetMethod` bereits im Baum lag.
- **`Calendar/set` gibt es nicht.** Kalender werden in der Web-App oder auf ihrem CalDAV-Server
  angelegt, umbenannt und entfernt; ihre Termine schreibt `CalendarEvent/set`.

### Objektabbildung — die vier Dinge, die Menschen überraschen

**1. Eine JMAP-`Mailbox` ist ein plMail-*Label-Binding*, kein IMAP-Ordner.**

Label sind nutzerbezogen und reichen über Konten hinweg; ein `LabelBinding` ist die kontobezogene
Ausprägung eines Labels, und *das* ist es, was innerhalb eines JMAP-Kontos eine stabile Identität
hat. Also:

- `Mailbox.id` = Binding-ID.
- `Mailbox.labelId` = die **nutzerbezogene Label-ID**, die dieses Binding materialisiert. Eine
  plMail-Erweiterung, nicht RFC 8621. Binding-IDs sind notwendigerweise kontobezogen, ein aus
  drei Konten erreichbares Label sind also drei Mailboxes mit drei zusammenhanglosen IDs und
  nichts, was sie verbände. Genau das erlaubt es einem Client, sie zu einer einzigen
  Seitenleistenzeile zusammenzuklappen — über `name` abzugleichen bricht in dem Moment, in dem
  das Label in einem Konto umbenannt wird. Es ist **keine** ID, die du an `inMailbox` oder
  `Email/set` übergeben kannst; die nehmen immer Binding-IDs.
- `Mailbox.name` = der **Blatt**-Name (JMAP modelliert Hierarchie über `parentId`, also
  `"Invoices"`, nicht `"Work/Invoices"`).
- `Mailbox.parentId` = die *Binding*-ID des Elternteils, oder `null`, wenn das Elternteil in
  diesem Konto kein Binding hat (damit ein Kind nie auf eine unauflösbare ID zeigt).
- Rollen werden aus plMails `LabelRole` abgebildet: `inbox`, `sent`, `drafts`, `trash`, `junk`
  (plMails `Spam`), `archive`, dazu `flagged`, `important` und `all`. Eine nicht abgebildete
  Rolle verfällt zu `null` — die Mailbox erscheint trotzdem.
- `myRights`: Systemlabel (`role !== null`) lassen sich weder umbenennen noch löschen; eigene
  Label sind vollständig veränderbar. Alles andere ist erlaubt.
- `isSubscribed` spiegelt den Sichtbarkeitsschalter des Labels. Beachte: **Archiv wird
  standardmäßig verborgen angelegt** und erscheint erst, wenn die Nutzerin es sichtbar schaltet.

Die Reihenfolge der Systemlabel in der Seitenleiste liegt fest: Posteingang 0, Gesendet 10,
Entwürfe 20, Spam 30, Papierkorb 40, Archiv 50. Eigene Label sortieren danach, alphabetisch.

**2. `Email.mailboxIds` stammt aus dem Label-Join je Nachricht, übersetzt in den Raum der
Binding-IDs.**

Nicht aus der Vereinigung auf Konversationsebene — die zu lesen meldete für jede Nachricht der
Konversation eine Mailbox. Standardform einer JMAP-Map (`{"42": true}`), und `{}`, wenn leer
(niemals `[]`).

Der Join speichert nutzerbezogene **Label**-IDs, veröffentlicht werden hier aber **Binding**-IDs,
damit sie zu `Mailbox.id` passen und sich unmittelbar an `inMailbox` und `Email/set`
zurückgeben lassen. **Ein ID-Raum durchgehend — es gibt keinen Fall, in dem du übersetzen
musst.** Ein Label, für das das Konto kein Binding hat, wird weggelassen statt als ID
veröffentlicht, die du nicht auflösen könntest.

> Bis Mitte 2026 gab diese Eigenschaft unübersetzte Label-IDs aus. Weil beide
> Autoincrement-Ganzzahlen aus verschiedenen Tabellen sind, *sahen* die falschen IDs meist gültig
> aus und benannten irgendeine unbeteiligte Mailbox; das Symptom war also eine plausible falsche
> Antwort und kein Fehler — und auf einer Installation mit einem Konto war es unsichtbar, weil
> die beiden Sequenzen dort meist gleichlaufen. Wenn du das hier gegen einen älteren Server
> liest, ist es das, was du siehst.

**3. Bodys sind synthetische Parts.**

plMail speichert einen *flachgeklopften* Body (`bodyText` / `bodyHtmlSafe`), keinen MIME-Baum.
Jede Email veröffentlicht deshalb höchstens zwei Body-Parts mit den festen `partId`s **`"text"`**
und **`"html"`**. Sie sind je Nachricht stabil, was alles ist, was `fetchTextBodyValues` /
`fetchHTMLBodyValues` brauchen. Behandle `partId` trotzdem als opak, wie die Spezifikation es
verlangt.

**Achte auf die Groß-/Kleinschreibung: `fetchHTMLBodyValues`, nicht `fetchHtmlBodyValues`.** Das
ist die Schreibweise aus RFC 8621 und das, was der Server liest. Ein nicht erkanntes Argument ist
schlicht abwesend, falsch geschrieben bekommst du also leere `bodyValues` und überhaupt keinen
Fehler.

**Das veröffentlichte HTML ist immer die bereinigte Fassung**, nie die rohe Spalte — dieser Body
wird direkt an Drittanbieter-Clients gereicht, die ihn rendern.

`preview` ist der Klartextkörper, mit zusammengefallenen Leerräumen, gedeckelt auf 256 Zeichen.

**4. Keywords sind teils Spalten, teils Flags.**

| Keyword | Gestützt auf |
|---|---|
| `$seen` | Zeitstempelspalte `seen_at` |
| `$flagged` | Zeitstempelspalte `starred_at` |
| `$draft` | das IMAP-JSON-Array `flags` |
| `$answered` | das IMAP-JSON-Array `flags` |

Jedes **andere Keyword wird abgelehnt**, mit `unsupportedFilter`, wenn danach gefiltert wird.
Erfinde keine eigenen Keywords für deinen eigenen Zustand; sie werden nicht zurückwandern.

Die Form von Adressen wird an der Grenze übersetzt: plMail speichert `{name, address}`, JMAP gibt
`{name, email}` aus. `messageId` / `inReplyTo` / `references` werden als nackte IDs ohne spitze
Klammern ausgegeben.

### Der Neu-Marker: `Thread.isNew`

plMail markiert eine Konversation als **neu**, bis ihre Zeile der Nutzerin tatsächlich vorgelegt
wurde — und danach höchstens noch 24 Stunden, was auch geschieht. Daraus zeichnet das Web seine
„Neu"-Abzeichen, seine Kategorie-Tabs und seine Punkte in der Seitenleiste, und es ist bewusst
**nicht** dieselbe Achse wie ungelesen:

> neu = der Nutzerin nie angezeigt **UND** innerhalb von `MessageThread::NEW_WINDOW` (`PT24H`)
> eingetroffen

Eine Konversation, die du am Laptop gelesen hast, ist für einen Client, der ihre Zeile nie
gezeichnet hat, weiterhin neu; und den Marker zurückzuziehen markiert nichts als gelesen. Die
beiden dürfen sich widersprechen — das ist das Feature, nicht ein Fehler darin. Siehe
[`MessageThread::isNewAt()`](../src/Entity/Mail/MessageThread.php).

**Lesen.** `Thread/get` liefert `isNew` (Boolean) auf jedem Thread, immer vorhanden. Das Zeitfenster
wird serverseitig gegen *eine* Uhrzeitablesung pro Antwort angewendet, zwei Threads einer Antwort
können die Grenze also nicht unterschiedlich sehen. Bau die 24 Stunden nicht im Client nach: das
wäre eine zweite Kopie von `NEW_WINDOW`, die auseinanderläuft, sobald jemand den Wert ändert.

**Zurückziehen.** `Thread/set` nimmt `isNew: false` an und sonst nichts — `true` wird mit
`invalidProperties` abgelehnt. Sende es für die Zeilen, die du der Nutzerin wirklich gezeigt hast,
nachdem du sie gezeigt hast. Es ist idempotent: eine Wiederholung verschiebt den gespeicherten
Zeitstempel nicht, der Eintrag sagt also weiterhin, wann die Zeile *zuerst* angezeigt wurde — du
darfst es gefahrlos bei jedem Zeichnen für jede Zeile senden.

**Warum das wichtiger ist, als es aussieht.** Vorher öffnete sich ein Postfach, das vollständig am
Telefon aufgeräumt worden war, im Browser mit jeder Konversation des letzten Tages noch immer als
„Neu" markiert und allen fünf Kategorie-Tabs noch immer bepunktet, weil nur das Web einen Marker
zurückziehen konnte. Wenn dein Client Nachrichtenlisten zeichnet, melde die Anzeigen zurück — sonst
lässt du die anderen Clients der Nutzerin falsch dastehen.

Das Zurückziehen wird bewusst **nicht** als `Thread`-Statusänderung gemeldet. Ein Client, der eine
Seite Post zeichnet, würde sonst dutzende Statusänderungen an jedes andere Gerät der Nutzerin
schicken, für eine Spalte, von der keines davon dringend erfahren muss; das nächste gewöhnliche
`Thread/get` trägt den neuen Wert.

### Filter für Email/query

Kompiliert vom [`EmailFilterCompiler`](../src/Jmap/Query/EmailFilterCompiler.php). **Alles, was
nicht verstanden wird, löst `unsupportedFilter` aus, statt stillschweigend ignoriert zu werden**
— ein leise verworfener Filter liefert zu viele E-Mails zurück, und der Client kann es nicht
merken.

| Bedingung | Verhalten |
|---|---|
| `inMailbox` | Mailbox-(Binding-)ID. |
| `inMailboxOtherThan` | Nicht leeres Array von Binding-IDs. |
| `before` / `after` | UTCDate gegen `received_at` (`<` und `>=`). |
| `minSize` / `maxSize` | `>=` / `<` auf die Größe in Byte. |
| `hasKeyword` / `notKeyword` | Nur die vier Keywords von oben. |
| `hasAttachment` | Boolescher Wert. |
| `text` | **Echte Volltextsuche** — Postgres `tsvector` + `websearch_to_tsquery('english')`. Gestemmt, gewichtet, kein Teilstring-Scan. |
| `body` / `subject` / `from` | `ILIKE` auf Teilzeichenketten. `from` deckt Adresse und Anzeigename ab. |
| `fromAddress` | **plMail-Erweiterung.** Die ganze Adresse des Absenders, ohne Beachtung der Groß- und Kleinschreibung. Keine Teilzeichenkette, und nicht der Anzeigename. |
| `fromDomain` | **plMail-Erweiterung.** Der Teil der Absenderadresse hinter dem `@`, vollständig und ohne Beachtung der Groß- und Kleinschreibung; ohne das `@` angegeben. Eine Subdomain trifft nicht. |
| `fromAddressPattern` | **plMail-Erweiterung.** Die ganze Adresse des Absenders gegen ein Muster, in dem `*` für eine beliebige, auch leere Zeichenfolge steht; ohne Beachtung der Groß- und Kleinschreibung. Sonst hat kein Zeichen eine besondere Bedeutung. |
| `fromDomainPattern` | **plMail-Erweiterung.** Die Domain des Absenders (hinter dem letzten `@`) gegen ein Muster: `*.example.com` ist jede Subdomain, nicht `example.com` selbst. |
| `subjectPattern` | **plMail-Erweiterung.** Der ganze Betreff gegen ein Muster. |
| `to` / `cc` / `bcc` | Teilzeichenkette über dem serialisierten JSON-Adressarray (trifft Name oder Adresse). |
| `filename` | Teilzeichenkette über Dateinamen von Anhängen. Inline-Parts haben leere Dateinamen und treffen nie. |
| `listId` | Teilzeichenkette über den kanonisierten `list-id`-Header. |
| `header` | RFC 8621: `[name]` trifft, wenn die Nachricht diesen Header hat, `[name, text]`, wenn einer seiner Werte den Text enthält (ohne Beachtung der Groß- und Kleinschreibung). Der Name wird ohne Doppelpunkt angegeben. Ein Header, der mehrfach vorkommt, trifft über jeden seiner Werte. |
| `headerPattern` | **plMail-Erweiterung.** `[name, muster]`: einer der Werte des Headers, ganz, gegen ein Muster. |

`AND` / `OR` / `NOT` als FilterOperator lassen sich beliebig verschachteln. Beachte, dass `NOT`
als `NOT (a OR b …)` implementiert ist.

Der `EmailFilterCompiler` versteht außerdem `hasLabel` / `notLabel`, die **nutzerbezogene
Label-IDs** nehmen statt Mailbox-(Binding-)IDs. Die gibt es für Mail-Regeln, die keinen Grund
haben, vom JMAP-ID-Raum zu wissen. Sie gehören nicht zum Filtervokabular für Clients — nimm
`inMailbox`.

**Sortierung:** `receivedAt`, `sentAt`, `from`, `to`, `subject`, `size`, `pinned` und die
plMail-Erweiterung `relevance` ([#1402](https://github.com/karatektus/pl_mail/issues/1402)): wie gut
die Mail zu den `text`-Bedingungen des Filters passt, wobei ein Treffer im Betreff mehr zählt als
einer beim Absender und der mehr als einer im Text. Gleich gut passende Mail kommt neueste zuerst.
Ohne `text`-Bedingung ist jede Nachricht gleich gut, `relevance` ist dann die Datumsreihenfolge; ein
`text` innerhalb von `NOT` zählt nicht. Nimm sie absteigend für die Suchreihenfolge, die das Web
„Relevanteste“ nennt (`searchSort: "relevance"` in Preferences). **Limit:** gedeckelt bei 500
(`null` oder größer wird 500). `collapseThreads` wird unterstützt.

Die Volltext-Konfigurationszeichenkette (`'english'`) muss zu der passen, mit der die Spalte
erzeugt wurde — eine Abweichung liefert stillschweigend nichts zurück, weil die gestemmten Token
nie zusammenfallen. Versuch einfach nicht, das zu umgehen.

### Die Suchsyntax der Web-Oberfläche

Dein Suchfeld sollte dieselben Operatoren im Gmail-Stil annehmen wie die Web-Oberfläche und sie
in JMAP-Filterbedingungen übersetzen. Aus dem
[`SearchQueryParser`](../src/Service/Search/SearchQueryParser.php):

| Eingetippt | Bedeutet |
|---|---|
| `from:alice` | `from` |
| `to:bob` | `to` |
| `subject:invoice` | `subject` |
| `has:attachment` | `hasAttachment: true` |
| `is:unread` / `is:read` | `notKeyword: "$seen"` / `hasKeyword: "$seen"` |
| `is:starred` | `hasKeyword: "$flagged"` |
| `in:inbox\|sent\|drafts\|trash\|archive\|junk` | `inMailbox` der Mailbox dieser Rolle |
| `after:2024-01-01` / `before:2024-12-31` | `after` / `before` |
| alles Übrige | freier Text → `text` |

Zeichenketten in Anführungszeichen bleiben zusammen. Unbekannte Operatoren fallen zu freiem Text
durch, statt einen Fehler auszulösen — mach diese Nachsicht nach.

### Schreiben: Email/set

Legt Entwürfe an, aktualisiert Keywords und `mailboxIds`, und „zerstört".

- **`destroy` ist ein Verschieben in den Papierkorb**, kein Löschen der Zeile. Es gibt im ganzen
  Produkt keinen Pfad zum endgültigen Löschen. Stell es in deiner Oberfläche als Papierkorb dar.
- Jede Änderung an Mailbox oder Keyword geht durch denselben Propagator, den auch die
  Web-Oberfläche verwendet; eine von deinem Client gemachte Änderung erreicht Gmail / IMAP / Graph
  also genauso wie eine im Browser gemachte. Aus deiner App zu archivieren archiviert in Gmail.
- `ifInState` wird beachtet — nimm es zur Konflikterkennung bei Stapelmutationen.
- Das Anlegen von Entwürfen geht durch denselben Draft-Writer, den auch der Editor verwendet.
- **`attachments` funktioniert bei `update` genauso wie bei `create` und ist ein ganzer Wert.**
  Häng eine Datei an einen bereits bestehenden Entwurf, indem du die vollständige Liste schickst,
  die am Ende dranhängen soll — die `p-`-BlobIDs, die dir `Email/get` für die behaltenen Teile
  gegeben hat, plus die `u-`-BlobID des gerade Hochgeladenen. Weggelassene Teile werden entfernt
  und ihre Bytes gelöscht. Ein per `p-`-BlobID erneut aufgeführter Teil behält seine ID und wird
  nicht neu hochgeladen; gibst du dabei einen anderen `name` an, wird die Datei umbenannt. Du
  musst den Entwurf nicht neu anlegen.
- **Eine BlobID, die sich nicht auflösen lässt, bringt das ganze Update zu Fall.** Du bekommst
  `notUpdated[id].type = "invalidProperties"`, und *nichts* aus diesem Patch wird angewendet —
  weder die Anhänge noch der Betreff daneben. Lade neu hoch und schick den ganzen Patch erneut.

**Semantische Erinnerung:** „archiviert" heißt in plMails Domänenmodell *trägt kein
Posteingangs-Label*. Zum Archivieren entfernst du die Mailbox-ID des Posteingangs. Das
Archiv-Label selbst ist Buchführung über den IMAP-Ort für reine IMAP-Konten und standardmäßig
verborgen.

### Endgültig löschen: `urn:plmail:params:jmap:disposal`

`Email/set` `destroy` verschiebt Mail in den Papierkorb, weil ein Client, der nur RFC 8621 kennt, zu
Recht ein Löschen erwartet, das sich noch rückgängig machen lässt. Endgültiges Löschen, hier und beim
Mailanbieter, hat eine eigene Methode, nach der ein Client mit Absicht fragen muss
([#1401](https://github.com/karatektus/pl_mail/issues/1401)):

```json
["Email/purge", { "accountId": "7", "ids": ["456", "457"] }, "p"]
→ { "accountId": "7", "purged": ["456"],
    "notPurged": { "457": { "type": "notDiscarded", "description": "…" } }, "newState": "…" }
```

- **Nur mit eingeschaltetem Schalter.** Der Wert der Capability auf oberster Ebene ist
  `{ "deleteNow": true|false }`, im Web Einstellungen → Posteingang → Entsorgen (`deleteNowButtons`
  in Preferences). Ist er aus, zeichne keinen Knopf für endgültiges Löschen; der Aufruf wird mit
  `forbidden` abgelehnt.
- **Nur Mail, die schon weggeworfen ist.** Eine E-Mail, die nicht im Papierkorb oder im Spam liegt,
  ist `notDiscarded` und bleibt, wo sie ist; eine unbekannte Id ist `notFound`. Den Papierkorb
  leeren heißt `Email/query` auf den Papierkorb, dann dies, bis zu 500 Ids pro Aufruf
  (`requestTooLarge` darüber).
- Es lässt sich nicht rückgängig machen, also frag vorher, wie das Web. Die gelöschten E-Mails und
  jeder leer gewordene Thread kommen über `Email/changes` und `Thread/changes` als gelöscht zurück.

### Verschieben: Thread/set `moveTo`

„Verschieben nach" — eine Konversation unter einem Label ablegen und aus der Liste nehmen, in der
du gerade warst — ist eine einzige Anweisung an `Thread/set`, kein `mailboxIds`-Patch, den du
selbst zusammensetzt:

```json
["Thread/set", {
  "accountId": "7",
  "update": { "812": { "moveTo": { "mailboxId": "17", "fromMailboxId": "42" } } }
}, "m0"]
```

- **`mailboxId`** ist das Ziel: eines der eigenen Labels oder das Postfach für Posteingang, Spam
  oder Papierkorb. Alles andere — Gesendet, Entwürfe, Archiv — wird mit `invalidProperties`
  abgelehnt.
- **`fromMailboxId`** ist die Liste, in der du warst. Schick das Postfach, das die Liste zeigt;
  schick `null` oder lass es weg bei einer Liste ohne eigenes Postfach (eine Suche, Markiert, ein
  Kategorie-Tab). **Du benennst die Ansicht; der Server entscheidet, was dadurch wegfällt.** Aus
  dem Posteingang heißt das „Label vergeben und archivieren", aus einem Label wird dieses Label
  gegen das Ziel getauscht, aus Papierkorb oder Spam kommt die Mail heraus, ohne wieder im
  Posteingang zu landen, und von überall sonst fällt nur der Posteingang weg. Die ganze Tabelle
  steht unter [Mail → Verschieben nach](features/mail.md#verschieben-nach).
- Ein `fromMailboxId`, das sich nicht auflösen lässt, wird abgelehnt und nicht als „keine
  Ansicht" gelesen — die beiden unterscheiden sich darin, ob der Posteingang wegfällt.
- Es ist keine Eigenschaft: Nichts liest sie zurück. Das Ergebnis sind die geänderten
  `mailboxIds`, gemeldet über den `Email`- und `Thread`-State wie jede andere Label-Änderung.
- **Rückgängig ist ein Verschieben in die andere Richtung**: Ziel und Ansicht getauscht. Das ist
  genau für eine einzelne Konversation zwischen zwei Orten; es stellt keine Labels wieder her,
  wie es das Rückgängig der Web-Oberfläche tut.

**Bau das nicht aus `Email/set` nach.** Das Ziel anhängen und die Ansicht abnehmen sieht
gleichwertig aus und ist es nicht: Den Posteingang für ein Schlagwort zu verlassen ist auf einem
reinen IMAP-Konto ein *Archivieren*, den Papierkorb zu verlassen ist ein *Wiederherstellen* beim
Anbieter, und nur die Nachrichten, die das Label der Ansicht trugen, verlieren es. Die Android-App
hat es eine Version lang so gemacht und Mail auf reinem IMAP an zwei Orten abgelegt.

Ein Server, der älter ist als das hier, antwortet mit `notUpdated[id].type = "invalidProperties"`
und nennt `moveTo` als nicht setzbar. Das ist der eine Fall, in dem der Rückfall auf einen
`Email/set`-Patch richtig ist.

### Senden: EmailSubmission/set

Das Senden wird auf demselben Message-Bus eingereiht, den auch der Web-Editor verwendet. Diese
Kette führt den gesamten Übergang vom Entwurf zur gesendeten Nachricht selbst durch (fügt
„Gesendet" hinzu, entfernt „Entwürfe", löscht `\Draft`, setzt `sentAt`, richtet das Postfach neu
aus), sodass auch ein Client, der `onSuccessUpdateEmail` weglässt, am Ende richtig dasteht.

```json
["EmailSubmission/set", {
  "accountId": "7",
  "create": { "s1": { "emailId": "#draft1", "identityId": "3" } },
  "onSuccessUpdateEmail": { "#s1": { "mailboxIds/42": null, "mailboxIds/17": true } }
}, "c0"]
```

Was du wissen solltest:

- **Eine Submission hat keine eigene Tabelle — ihre ID *ist* die Email-ID.** plMail sendet jeden
  Entwurf höchstens einmal, die Zuordnung bleibt also eineindeutig. Abrufbar ist sie trotzdem
  vollständig: siehe [Eine Submission zurücklesen](#eine-submission-zurücklesen) weiter unten.
- `undoStatus` wird als **`"pending"`** gemeldet: Der Versand steht wirklich in der Warteschlange
  und hat, wenn der Aufruf zurückkehrt, noch nicht stattgefunden.
- **Die Kulanzfrist der Web-Oberfläche zum Rückgängigmachen wird bei JMAP-Submissions bewusst
  NICHT angewandt.** Ein JMAP-Client hat darum gebeten, *jetzt* zu senden. Wenn du in deiner App
  ein Rückgängig-Fenster willst, bau es clientseitig, indem du den Submission-Aufruf verzögerst.
- **Terminiertes Senden** wird unterstützt, und zwar in der Schreibweise der Spezifikation:
  RFC 8621 §7 führt die SMTP-Erweiterung FUTURERELEASE (RFC 4865) als Envelope-Parameter mit,
  statt eine eigene Eigenschaft zu definieren. Setze `HOLDFOR` (Sekunden) *oder* `HOLDUNTIL`
  (einen Zeitpunkt) — nicht beides — in `envelope.mailFrom.parameters` und lies die echte
  Freigabezeit an `sendAt` ab:

  ```json
  ["EmailSubmission/set", {
    "accountId": "7",
    "create": { "s1": {
      "emailId": "#draft1",
      "envelope": { "mailFrom": { "parameters": { "HOLDFOR": "3600" } } }
    } }
  }, "c0"]
  ```

  `maxDelayedSend` in den Submission-Capabilities des Kontos ist die Obergrenze — 30 Tage — und
  sie wird durchgesetzt, nicht gekappt: Eine längere Haltezeit wird abgelehnt statt verkürzt.
  Eine bereits verstrichene Haltezeit sendet sofort. Der Rest des Envelopes wird geprüft, aber
  nicht angewandt: plMail sendet an die auf der Email gespeicherten Empfänger und mit der dort
  gespeicherten Absenderadresse, eine abweichende `mailFrom.email` oder ein abweichendes
  `rcptTo` wird also abgelehnt statt stillschweigend ignoriert.
- **Abbrechen vor der Freigabe**: Setze `undoStatus` der Submission per Update auf `"canceled"`.
  Das ist verlässlich, solange die Nachricht gehalten wird, ein Wettlauf, sobald sie ohne
  Haltezeit eingereiht wurde, und wird mit `cannotUnsend` abgelehnt, sobald sie gesendet ist.
  Ein Abbruch auf einer Email, die du nie eingereicht hast, wird mit `notFound` abgelehnt — es
  gibt keine Submission zum Abbrechen, und früher hinterließ ein solcher Aufruf eine Markierung,
  die den nächsten Versand der Nutzerin verschluckte.
- Fehler: `invalidProperties` (fehlende/unbekannte `emailId`, fehlerhafter Envelope, zu lange
  Haltezeit), `forbiddenFrom` (eine `identityId`, unter der dieses Konto nicht senden darf),
  `invalidRecipients`, `alreadyExists` (bereits gesendet), `noRecipients`, `cannotUnsend`,
  `notFound` (nichts abzubrechen).

### Eine Submission zurücklesen

`EmailSubmission/get` antwortet ab dem Moment der Annahme, und zwar in allen drei Zuständen der
Spezifikation:

| Zustand | `undoStatus` | `sendAt` |
|---|---|---|
| Eingereiht oder gehalten, noch nicht raus | `"pending"` | wann sie fällig ist — die echte Freigabezeit |
| Vor dem Versand abgebrochen | `"canceled"` | wann sie hinausgegangen *wäre* |
| Gesendet | `"final"` | wann sie tatsächlich hinausging |

Eine Email, die nie eingereicht wurde, ist `notFound`. Das ist der einzige `notFound`-Fall: Er ist
das Fehlen einer Submission, nicht einer ihrer Zustände.

**Das hat sich geändert, und wenn du gegen das alte Verhalten gebaut hast, kannst du jetzt Code
löschen.** Eine gehaltene Submission antwortete früher die ganze Haltezeit über mit `notFound` und
tauchte dann als `"final"` auf — die Freigabezeit aus der Create-Antwort war also die einzige
Kopie, die existierte. Ging diese Antwort verloren, war der Termin nicht mehr erfahrbar. Clients
mussten eine eigene, gerätelokale Liste terminierter Sendungen führen, und ein Telefon und ein
Laptop im selben Konto konnten sich nicht darüber einigen, wann eine Nachricht hinausgeht. Tu das
nicht mehr: `sendAt` aus `EmailSubmission/get` ist maßgeblich und gilt für jedes Gerät.

Praktisch heißt das:

- **Frage die Submission ab, nicht die Email**, wenn es um den Versand geht.
  `EmailSubmission/changes` meldet alle drei Übergänge — das Einreichen als `created`, einen
  angenommenen Abbruch als `updated` und das tatsächliche Hinausgehen als `updated` —, eine Liste
  terminierter Sendungen lässt sich also allein aus dem Änderungsprotokoll aktuell halten.
- **`sendAt` einer `"pending"`-Submission ist eine Zusage über die Warteschlange, keine Garantie
  auf die Sekunde.** Es ist der Zeitpunkt, ab dem der Worker starten darf, und eine ausgelastete
  Installation startet später. Zeig es als Uhrzeit, nicht als Countdown auf null.
- Eine Submission, die beim Ausrollen dieser Funktion gerade gehalten wurde, behält ihr altes
  Verhalten — `notFound`, bis sie gesendet ist —, weil ihre Freigabezeit nur je im
  Warteschlangeneintrag stand. Davon gibt es höchstens eine Haltezeit lang welche.

**Identitäten** kommen aus derselben Liste, die auch das Von-Auswahlfeld des Web-Editors zeigt —
die sendefähigen Aliase des Kontos, das primäre zuerst. Ein Konto ohne Alias-Zeilen ergibt eine
synthetische Identität für die Kontoadresse selbst. Lass immer die Nutzerin wählen, und
voreingestellt ist das primäre: Die `identityId` einer Submission entscheidet über die
Absenderadresse, mit der die Nachricht tatsächlich hinausgeht, und eine, die keine Identität
dieses Kontos ist, wird mit `forbiddenFrom` abgelehnt, statt auf die Kontoadresse
zurückzufallen.

<a id="identities-bcc"></a>**Das `bcc` einer Identität** ist die Standard-Bcc, die der Web-Editor für
diese Adresse setzt (die Einstellung „Immer Bcc an“). Setz sie in Bcc, wenn die Identität gewählt wird,
und tausch sie beim Wechsel des Absenders aus, wie im Web: nur die Adressen der alten Identität
heraus, was die Nutzerin selbst eingetragen hat, bleibt, und niemand kommt hinzu, an den die
Nachricht schon geht. Die Einstellung hat drei Zustände — die Liste des Kontos, eine eigene Liste
der Adresse, bewusst keine — und `bcc` allein unterscheidet den ersten nicht vom letzten. Darum
ergänzt plMail an jeder Identität den booleschen Wert `bccInherited`:

```json
["Identity/set", {"accountId": "1", "update": {
  "3": {"bcc": [{"email": "archive@example.org"}]},
  "4": {"bcc": null},
  "5": {"bccInherited": true}
}}, "s"]
```

Identität 3 hat jetzt eine eigene Liste, 4 setzt niemanden in Bcc (`[]` bedeutet dasselbe), und 5
nutzt wieder die Liste des Kontos. `bccInherited: false` allein beginnt eine eigene Liste mit der
gerade geltenden. Es gelten die Grenzen der Einstellungsseite: gültige Adressen, höchstens 10.
Schreibbar ist nur die eigene Bcc eines Alias; die Liste des Kontos selbst wird in den
Einstellungen gesetzt.

<a id="identities-reply-to"></a>**Das `replyTo` einer Identität** ist das Standard-Reply-To, das der
Web-Composer für diese Adresse einträgt. Setz es beim Wählen der Identität ins `replyTo` des
Entwurfs und tausch es, wenn die Nutzerin Von wechselt; `Email/set` behält das `replyTo` eines
Entwurfs wie sein `bcc`. Geschrieben wird es wie `bcc`, mit `replyToInherited`: `null` oder `[]`
heißt, Antworten gehen an die eigene Adresse der Identität.

**Welche Identität eine Nachricht beantwortet**, sagt der Server, und zwar in `replyFrom` — einer
plMail-Eigenschaft von `Email/get`. Frag sie namentlich an, wenn du die Nachricht holst, aus der
eine Antwort oder eine Weiterleitung gebaut wird; bei einem Get ohne `properties` fehlt sie, weil
sie eine Signatur mitbringt:

```json
["Email/get", {"accountId": "1", "ids": ["42"], "properties": ["subject", "from", "to", "replyFrom"]}, "g"]
```

```json
"replyFrom": {
  "id": "addr-eW9Ac2hvcC5leGFtcGxl", "name": "John Smith", "email": "yo@shop.example",
  "replyTo": null, "bcc": null, "textSignature": "", "htmlSignature": "", "mayDelete": false
}
```

Es ist eine vollständige Identität oder `null`. Öffne die Antwort damit — Absender, Name und
Signatur — und gib ihre `id` als `identityId` der Submission mit; bei `null`, oder gegenüber einem
Server, der die Eigenschaft nicht kennt und sie weglässt, bleibst du bei der primären Identität.
Es ist die Adresse, an die die Nachricht ging: dieselbe Antwort, mit der auch der Web-Editor eine
Antwort öffnet — leite sie also nicht selbst aus An und Cc ab.

- Bei einer Nachricht, die für einen Alias ankam, ist es die Identität dieses Alias, mit der `id`,
  die sie in `Identity/get` hat.
- Bei einer Nachricht, die für eine Adresse an einer der **Catch-all-Domains** des Kontos ankam,
  ist es eine Identität, die `Identity/get` nicht auflistet — es gibt eine pro Adresse, an die je
  jemand schreibt. Ihre `id` gilt in `EmailSubmission/set` wie jede andere, solange das Konto die
  Domain noch hat; danach gibt es `forbiddenFrom`. Zeig sie für diese eine Nachricht in deinem
  Von-Auswahlfeld neben den aufgelisteten, und speichere sie nicht als etwas, das du bei der
  nächsten wieder anbietest.
- Bei einem Entwurf ist es die Adresse, von der der Entwurf bereits geschrieben ist — damit
  öffnest du ihn wieder.
- Ist das Konto so eingestellt, dass es von seiner Standardadresse antwortet (Settings → Aliases,
  **Antworten von**), ist es bei einer Nachricht, die für einen Alias ankam, `null`, und die Antwort
  bleibt bei der primären Identität.

**Eine getippte Adresse an einer Catch-all-Domain.** Die `urn:ietf:params:jmap:mail`-Capability des
Kontos nennt seine `catchAllDomains` ([#1173](https://github.com/karatektus/pl_mail/issues/1173));
eine leere oder fehlende Liste heißt: keine. Für eine neue Nachricht darf deine Absenderauswahl
jede Adresse an einer davon anbieten: Ihre Identitäts-ID ist `addr-`, gefolgt vom Base64url der
kleingeschriebenen Adresse ohne Auffüllzeichen, und `EmailSubmission/set` und `Email/set` nehmen
sie wie jede andere.

**Wen „Allen antworten“ in Kopie setzt**, sagt ebenfalls der Server: `replyAllCc`, eine Liste von
EmailAddress-Objekten ([#1251](https://github.com/karatektus/pl_mail/issues/1251)), wie `replyFrom`
beim Namen anzufragen. Die eigenen Adressen des Kontos und alle, an die die Antwort ohnehin geht,
fehlen darin. Biete „Allen antworten“ nur an, wenn sie nicht leer ist, und öffne die Antwort mit
ihr als Cc. Ein älterer Server lässt die Eigenschaft weg.

**Eine Adresse kann mehrere Identitäten haben, eine pro Name.** Ein Alias mit weiteren Namen in
Settings → Aliases steht in `Identity/get` einmal unter seinem eigenen Namen, mit der Alias-ID, und
einmal pro weiterem Namen, mit einer ID der Form `41-n`, gefolgt vom base64url des Namens. Sie
teilen sich `email`, Signatur und `bcc`; nur `name` unterscheidet sich, und die Mail geht unter dem
`name` der Identität hinaus, mit der sie abgeschickt wird. `Identity/set` mit einem `create`, das
eine Adresse nennt, die das Konto schon hat, und einen `name`, unter dem sie noch nicht sendet, fügt
diesen Namen hinzu und antwortet mit der neuen ID; ein Update von `name` an einer solchen Identität
benennt sie um und antwortet mit ihrer neuen `id`, denn die alte bezeichnet jetzt nichts mehr;
`destroy` nimmt den Namen weg. Wer Signatur oder `bcc` an einer von ihnen ändert, ändert sie für
die Adresse und damit für alle ihre Namen.

**Sag beim Speichern, von welcher Identität ein Entwurf geschrieben ist.** RFC 8621 nennt die
Identität nur an der Submission; ein Entwurf hätte sonst bis zum Senden keinen Absender, und einer,
der von einem Alias geschrieben wurde, käme aus den Entwürfen mit der primären Adresse zurück.
plMail nimmt `identityId` auch in `Email/set` an, beim Anlegen und im Patch eines Updates:

```json
["Email/set", {"accountId": "1", "update": {"87": {"identityId": "addr-eW9Ac2hvcC5leGFtcGxl", "subject": "Re: Order"}}}, "s"]
```

Der Entwurf wird dann von dieser Adresse gespeichert, `from` und `replyFrom` melden sie, und mit
ihr öffnet sich der Entwurf wieder, auf jedem Gerät. Schick die id bei jedem Speichern mit, und
nimm sie in das auf, was entscheidet, ob ein Entwurf ungespeicherte Änderungen hat — ein
Von-Auswahlfeld, das sonst nichts ändert, muss trotzdem speichern.

- Die ids sind die, die `EmailSubmission/set` annimmt, eine Adress-Identität eingeschlossen.
- Eine id, unter der das Konto nicht senden darf, wird **ignoriert**, und der Rest des Speicherns
  geht durch: Das hier ist ein automatisches Speichern, und den Text wegen des Absenders zu
  verlieren, wäre der schlimmere Fehler. Die Submission nennt ihre Identität weiterhin selbst, und
  dort wird mit `forbiddenFrom` geantwortet.
- **Prüf zuerst die Session.** Ein Server, der die Eigenschaft kennt, sagt das mit
  `"draftIdentity": true` in der `urn:ietf:params:jmap:mail`-Capability des Kontos. Einer, der sie
  nicht kennt, lehnt den ganzen Update-Patch als `invalidPatch` ab, weil er eine Eigenschaft nennt,
  die er nicht ändern kann — lass den Schlüssel dort also weg.

### Geteilte Postfächer: `urn:plmail:params:jmap:shared-mailbox`

Mit eingeschalteten **Team-Funktionen** ist ein Postfach, das jemand mit der Person geteilt hat, ein
eigenes JMAP-Konto in der Session, nach den eigenen Konten. Es hat `"isPersonal": false`, und
`"isReadOnly": true`, wenn die Person es nur lesen darf. Seine `accountCapabilities` tragen
`urn:plmail:params:jmap:shared-mailbox` mit dem, was die Person dort darf. Das sind dieselben Rechte,
die das Web prüft:

```json
"urn:plmail:params:jmap:shared-mailbox": {
  "owner": {"name": "Sam Owner", "email": "sam@example.com"},
  "mail": "organize",
  "send": "on_behalf",
  "manage": false,
  "mayFlag": true,
  "mayDraft": true,
  "maySend": true,
  "addresses": ["support@example.com"],
  "senderName": "Chris vom Support"
}
```

- `mail` ist `read` oder `organize`. `send` ist `none`, `draft` (nur Entwürfe), `on_behalf` oder
  `as`. `manage` schließt alles ein.
- `addresses` sind die Adressen des Postfachs, von denen die Person schreiben darf. `Identity/get`
  auf dem Konto listet dieselben.
- `urn:ietf:params:jmap:submission` steht nur da, wenn die Person senden darf.
  `mayCreateTopLevelMailbox` ist ohne `organize` false.
- `urn:plmail:params:jmap:account` liefert die Farbe, `managed: true` und `hidden`, wenn die Person
  das Postfach weggeräumt hat. Lass ein verstecktes Postfach weg, wie das Web es tut.

Jede Methode auf dem Konto prüft das Recht, das sie braucht:

| Braucht | Methoden |
|---|---|
| Lesen | jedes `/get`, `/query` und `/changes`, `SearchSnippet/get`, Downloads, `Identity/get` |
| ein Senderecht oder Organisieren | `Email/set`-Änderungen nur an `keywords` (gelesen, markiert, beantwortet) |
| ein Entwurfsrecht | `Email/set` create und Änderungen an allem außer `keywords` und `mailboxIds` |
| Organisieren | `Email/set` `mailboxIds`, Löschen einer Nicht-Entwurfs-Mail, `Mailbox/set`, `Thread/set`, `Email/import` |
| Senden | `EmailSubmission/set` |
| Verwalten | `Identity/set` |

Ein Aufruf ohne das Recht bekommt `forbidden`: bei `Email/set` pro Eintrag in `notCreated`,
`notUpdated` oder `notDestroyed`, bei den anderen als Methodenfehler. Wird die Freigabe entzogen
oder werden die Team-Funktionen ausgeschaltet, ist das Konto weg. Ein Aufruf, der es nennt, bekommt
`accountNotFound`, und der Session-Zustand ändert sich, also lies die Session neu. Der
Session-Zustand ändert sich auch, wenn sich die Rechte der Person ändern.

Eine Submission aus einem geteilten Postfach ist an die `addresses` der Person gebunden; jedes
andere From ist `forbiddenFrom`. Die Person wird als Schreibende festgehalten. Mit `on_behalf` geht
die Mail mit dem Postfach in `From:` und der Person in `Sender:` hinaus. Ein zurückgehaltener oder
geplanter Versand prüft das Recht erneut, wenn er fällig ist, und wird abgelehnt, wenn das Recht
bis dahin weg ist.

Push schickt die Zustandsänderungen eines geteilten Postfachs an jedes Mitglied, außer an Mitglieder,
die es versteckt haben.

**Die eigenen Einstellungen des Mitglieds.** `SharedMailbox/get` und `SharedMailbox/set` (kein
`accountId`-Argument, ein Objekt pro mit der Person geteiltem Postfach, `id` = dessen Konto-ID) halten,
was die Person für jedes Postfach eingestellt hat. Nichts davon ändert das Postfach für andere:

| Eigenschaft | |
|---|---|
| `name` | Der Name der Eigentümerin dafür. Vom Server gesetzt. |
| `nickname` | Wie die Person es nennt (höchstens 40 Zeichen), oder `null`. |
| `colorIndex` / `customColor` | Ein Paletteneintrag (0–7) oder `#rrggbb`, oder beide `null` für die Farbe der Eigentümerin. Eins zu setzen leert das andere. |
| `hidden` | Weggeräumt: aus der Liste, den Zählern, der Suche und den gemeinsamen Posteingängen, und Push lässt es aus. Abgelehnt, solange `alwaysVisible` gilt (die Wahl einer Administratorin, vom Server gesetzt). |
| `sortOrder` | Seine Position unter den geteilten Postfächern, ab 0. Setzen verschiebt das Postfach dorthin. |
| `unifiedInboxId` | Der gemeinsame Posteingang der Person, der auch seine Mail listet, oder `null`. Nicht erlaubt, solange es versteckt ist. |
| `showLabels` | Ob seine Labels zu den Label-Gruppen der Person kommen, solange es in einem Posteingang liegt (#1347). Standard `true`. |
| `sendMode` | `none`, `draft`, `on_behalf` oder `as`. Vom Server gesetzt. |
| `senderName` | Der Name, unter dem die Person daraus sendet (Mitglieder, die senden dürfen), oder `null` für den des Postfachs. |
| `signature` | Ihre Signatur dafür als HTML (Mitglieder, die schreiben dürfen), oder `null` für die des Postfachs. Bereinigt. |

`SharedMailbox/set` nimmt nur Änderungen an, denn Freigaben gibt und nimmt eine Administratorin. Eine
abgelehnte Änderung steht in `notUpdated`: `invalidProperties` für einen falschen Wert, `forbidden`
für einen Absendernamen oder eine Signatur ohne das Recht dazu, und `notFound` für ein Postfach, das
nicht mit der Person geteilt ist. `state` ist ein Hash der Liste, wie bei Vorlagen. `nickname`, Farbe
und `hidden` des Kontos in der Session folgen diesen Einstellungen.

**Zusammenarbeiten.** `people` in der Capability listet alle auf dem Postfach: zuerst die
Eigentümerin, dann die Mitglieder, jeweils mit `id`, `name` und `mayBeAssigned`. Nimm es für die
Namen im Folgenden.

- **Zuweisen.** `Thread.assigneeId` ist die Benutzer-ID, der die Unterhaltung gegeben wurde, oder
  `null`. Wer ein Senderecht hat, setzt sie mit `Thread/set`, auf jemanden mit `mayBeAssigned: true`
  oder auf `null`. Alle anderen bekommen `invalidProperties`. Die Änderung steht im Aktivitätsprotokoll
  des Postfachs, wie im Web.
- **Wer sie offen hat.** Solange eine Unterhaltung eines geteilten Postfachs offen ist, schick alle
  10 Sekunden `Thread/set {"presence": "reading"}`. Schick `"replying"`, während die Person eine
  Antwort schreibt, und `null`, wenn sie geht. `Thread.presence` listet die anderen, die gerade
  darauf sind, als `[{"userId", "name", "state"}]`, nie die Person selbst. Ein Beat hält 25 Sekunden.
  Presence gehört nicht zum Thread-Zustand, also lies sie im selben Takt mit `Thread/get` neu. Auf
  einem nicht geteilten Postfach wird der Beat angenommen und tut nichts.
- **Wer sie geschrieben hat.** Frag `Email/get` namentlich nach `writers`. Es liefert
  `{"startedBy", "sentBy", "onBehalf"}` für Mail, die in plMail geschrieben wurde: wer den Entwurf
  begonnen hat, wer ihn zuletzt gespeichert oder gesendet hat, und ob er im Auftrag hinausging. Für
  eingegangene Mail ist es `null`.

Auf einem geteilten Postfach braucht `Thread/set` Lesen für `isNew` und `presence`, ein Senderecht
für `assigneeId` und Organisieren für `snoozedUntil`, `moveTo` und `inboxTab`.

**Kalender, Aufgabenlisten und Adressbücher.** Die Kalender, Aufgabenlisten und Adressbücher eines
geteilten Postfachs liegen ebenfalls auf seinem Konto. Sie tragen die üblichen Capabilities
`urn:ietf:params:jmap:calendars`, `...:tasks` und `...:contacts`, und dieselben Methoden funktionieren
mit dieser `accountId`.

- Jedes Mitglied liest sie. Nur Mitglieder, die `organize` dürfen, schreiben Termine, Aufgaben und
  Karten. Sonst antworten `CalendarEvent/set`, `Task/set` und `ContactCard/set` mit `forbidden`, und
  die `myRights` eines Kalenders erlauben nur Lesen.
- Alles, was ein Mitglied schreibt, gehört der Eigentümerin des Postfachs, wie im Web.
- Die Listen selbst ordnet die Eigentümerin: `TaskList/set` ist `forbidden`.
- Kontaktfotos liefert `/jmap/contacts/photo/{id}` an jedes Mitglied. Nur Mitglieder, die
  `organize` dürfen, laden eins mit der `accountId` dieses Kontos hoch.
- `Contact/duplicates`, `Contact/merge`, `Contact/mergeUndo` und `Contact/referenceEmails` arbeiten
  nur auf den eigenen Kontakten der Person, wie im Web. Auf einem geteilten Konto sind sie
  `forbidden`.
- `isVisible` eines Kalenders ist die eigene Wahl des Mitglieds, ihn zu zeigen oder auszublenden.
- Die Zustände sind die der Eigentümerin, also sehen alle Mitglieder dieselben Tokens. Push reicht
  die Änderungen der Eigentümerin an die Mitglieder weiter.

### Richtlinien: `urn:plmail:params:jmap:policies`

Was eine Administratorin der Person erlaubt, nachdem ihre Gruppen und ihre eigenen Einstellungen
zusammengerechnet sind. Es steht oben in der Session, weil es pro Person gilt:

```json
"urn:plmail:params:jmap:policies": {
  "isAdmin": false,
  "features": {"ai": true, "rules": true, "templates": false, "labels": true,
               "encryption": true, "integrations": true, "groupware": true, "signature": true},
  "mailboxes": {"add": "domains", "domains": ["example.com"], "max": 3,
                "oauth": true, "managedServerSettings": false, "shareOwn": true}
}
```

- Blende aus, was aus ist. Der Server lehnt die Methoden einer ausgeschalteten Funktion ohnehin mit
  `forbidden` ab. Zum Beispiel wird `Template/*` bei ausgeschaltetem `templates` abgelehnt, und das
  Anlegen eines Labels bei ausgeschaltetem `labels`.
- `isAdmin` sagt, ob die Person diesen Server verwaltet, damit eine App sie auf
  `/admin?section=mailboxes` schicken kann, um ein Postfach der Organisation zu reparieren. Es
  beschreibt die Person, keine Richtlinie, und gilt auch bei ausgeschalteten Team-Funktionen. Ein
  Server, der es nicht sendet, ist älter als v0.6.0: Behandle die Person dann wie jemanden ohne
  Verwaltungsrechte.
- `signature: false` heißt, die Signatur der Person kommt von der Organisation. `Identity/get`
  liefert diese Signatur bereits.
- `mailboxes.add` ist `yes`, `domains` (nur Adressen unter `domains`) oder `no`. `max` ist die
  höchste Zahl an Postfächern, die die Person haben darf, oder `null` für keine Grenze.
- `mailboxes.shareOwn` sagt, ob die Person ihre eigenen Postfächer mit anderen auf diesem Server
  teilen darf. Das geht auch bei ausgeschalteten Team-Funktionen.
- Bei ausgeschalteten Team-Funktionen ist alles erlaubt.

Die Werte können sich ändern, während die App offen ist. Lies die Session neu, wenn eine Methode
`forbidden` für eine Funktion antwortet, die du angezeigt hattest.

#### Das eigene Postfach teilen

Für das Teilen gibt es keine JMAP-Methode; es passiert im Web. Verlinke auf
`/settings/accounts?share={accountId}`. Die Seite öffnet den Teilen-Dialog für das Postfach. Ein
Server älter als v0.6.0 übergeht `share` und zeigt die Kontenliste.

Biete den Link bei einem eigenen Konto der Person an (`isPersonal: true`, kein
`urn:plmail:params:jmap:shared-mailbox`), dessen Eintrag `urn:plmail:params:jmap:account`
`managed: false` hat, wenn eins von beiden gilt:

- `mailboxes.shareOwn` ist true, oder
- derselbe Eintrag hat `shared: true`. Das Postfach ist schon geteilt, und die Person kann diese
  Freigaben auch bei ausgeschalteter Richtlinie wieder entfernen.

```json
"urn:plmail:params:jmap:account": {"color": "#1d4ed8", "darkColor": "#60a5fa",
                                   "managed": false, "hidden": false, "shared": true}
```

### Absenderbilder

`senderPicture` ist eine zweite plMail-Eigenschaft von `Email/get`: das Bild, das das Web neben dem
Absender der Nachricht zeigt, als Pfad auf diesem Server, oder `null` für Initialen. Es ist die Wahl
des Webs, getroffen vom selben Code: das Profilbild eines anderen Benutzers, ein Foto an einem der
Kontakte des Benutzers, dann was der Server nachgeschlagen hat und dieser Benutzer erlaubt (das
BIMI-Logo einer Firma nur an einer Nachricht, die die Absenderprüfung bestanden hat, Gravatar oder
Libravatar, ein Website-Symbol). Frag es mit Namen ab; ohne `properties` wird es weggelassen.

```json
["Email/get", {"accountId": "1", "ids": ["42"], "properties": ["from", "senderPicture"]}, "g"]
```

```json
"senderPicture": "/jmap/sender-picture/s678-3f2a9c01b7de"
```

Lade es vom Origin des Servers mit demselben `Authorization`-Header wie jede JMAP-Anfrage. Der Pfad
ändert sich, wann immer sich das Bild ändert, also darfst du die Bytes beliebig lange nach Pfad
cachen. Die Antwort ist ein PNG, ein JPEG oder WebP (ein Profil- oder Kontaktbild) oder ein SVG (ein
BIMI-Logo). Ein Pfad, der mit 404 antwortet, wurde ersetzt; frag `Email/get` erneut.

### Vorlagen

Wiederverwendbare Nachrichten: Der Benutzer schreibt eine unter **Einstellungen → Vorlagen** (oder
in deiner App) und fügt sie beim Verfassen ein. Was der Benutzer davon sieht, steht unter
[Vorlagen](features/templates.md); hier geht es um das Protokoll. Gib
`urn:plmail:params:jmap:templates` in `using` an.

**Zwei Objekte, beide pro Benutzer.** Keines der beiden Methodenpaare nimmt ein
`accountId`-Argument — schickst du eines, bekommst du `invalidArguments`, wie bei `Appearance/get`.
`accountId` ist stattdessen eine *Eigenschaft*: das E-Mail-Konto, unter dem ein Objekt abgelegt
ist, oder `null` für die oberste Ebene.

| `Template` | |
|---|---|
| `id` | |
| `name` | Pflicht. Steht in Listen, wird nie gesendet. |
| `subject` | String oder `null`. Darf Variablen enthalten. |
| `htmlBody` | Bereinigtes HTML mit den Variablen darin als `{{tokens}}`. |
| `accountId` | Eine Konto-ID aus der Session oder `null`. |
| `folderId` | Die ID eines `TemplateFolder` oder `null`. |
| `organisation` | `null` für die eigenen. Für eine Vorlage, die die Organisation für die Person geschrieben hat: `{"everyone": true, "group": null}` oder `{"everyone": false, "group": "Support"}`. **Nur lesbar**, und das gilt für die ganze Vorlage. |

**Vorlagen der Organisation.** `Template/get` listet auch die Vorlagen, die eine Administratorin für
alle oder für eine der Gruppen der Person geschrieben hat (Team-Funktionen). Biete sie zum Einfügen
an und rendere sie wie die eigenen mit `Template/render`. Biete nicht an, sie zu bearbeiten oder zu
löschen, denn `Template/set` ändert nur die eigenen. Ist die Vorlagen-Richtlinie für die Person aus,
fehlen ihre eigenen Vorlagen und `Template/set` wird abgelehnt. Die Vorlagen der Organisation werden
weiter gelistet und gerendert. `Template/get` wird nur abgelehnt (`forbidden`), wenn es keine gibt.

| `TemplateFolder` | |
|---|---|
| `id` | |
| `name` | Pflicht. |
| `accountId` | Eine Konto-ID aus der Session oder `null`. **Nur beim Anlegen.** |
| `parentId` | Die ID eines anderen Ordners oder `null`. **Nur beim Anlegen** — ein Ordner lässt sich nicht verschieben. |

**Zeichne den Baum selbst.** Das Web zeigt oben im Baum einen Ordner pro E-Mail-Konto. Das sind
keine `TemplateFolder`-Objekte und sie haben keine ID: Zeichne einen Knoten pro Konto aus der
Session und leg jede Vorlage und jeden Ordner hinein, deren `accountId` dieses Konto ist und deren
`folderId` / `parentId` `null` ist. Objekte, bei denen alles `null` ist, liegen auf der obersten
Ebene. Biete jede Vorlage an, egal von welchem Konto der Benutzer schreibt, und führ die des
aktuellen Kontos zuerst auf — die Ablage sagt, wo eine Vorlage meistens gebraucht wird, nicht, wo
sie erlaubt ist.

**Ein Ordner bestimmt das Konto seines Inhalts.** Beim Schreiben darfst du `folderId` (oder
`parentId`) allein schicken, und der Server ergänzt `accountId` und gibt es in `created` /
`updated` zurück. Beides zu schicken wird angenommen, wenn es zusammenpasst, und ist sonst
`invalidProperties`. Änderst du bei einer Vorlage nur `accountId`, landet sie auf der obersten
Ebene dieses Kontos, und `folderId` wird geleert.

**`/get` mit `ids: null` liefert alles; es gibt kein `/query` und kein `/changes`.** Ein Benutzer
hat ein paar Dutzend davon. `state` ist ein Hash der Liste, kein Zähler: Weicht er von deinem ab,
hol die Liste neu. Für Vorlagen wird nichts gepusht, lies also neu, wenn dein Auswahlfenster
aufgeht.

**Texte werden beim Eintreffen bereinigt**, mit derselben Erlaubnisliste wie eingehende Mail, weil
eine in deiner App geschriebene Vorlage auch ins Verfassen-Fenster im Web eingefügt wird. Weicht
der gespeicherte `htmlBody` von dem ab, was du geschickt hast, steht der gespeicherte in der
Antwort.

**Einen Ordner zu löschen löscht keine Vorlage.** Ordner darin verschwinden mit; die Vorlagen in
ihnen rücken dorthin, wo der Ordner war, und der `Template`-State ändert sich.

#### Variablen

Eine Variable ist der Text `{{name}}` oder `{{name|schlüssel=wert|schlüssel=wert}}` in `subject`
oder `htmlBody`. Das Capability-Objekt der Session führt das Vokabular auf, biete also genau diese
an:

```json
"urn:plmail:params:jmap:templates": {
  "variables": [
    { "name": "recipient.first_name", "group": "recipient", "filledBy": "recipient" },
    { "name": "recipient.name",       "group": "recipient", "filledBy": "recipient" },
    { "name": "recipient.email",      "group": "recipient", "filledBy": "recipient" },
    { "name": "sender.name",          "group": "sender",    "filledBy": "server" },
    { "name": "sender.email",         "group": "sender",    "filledBy": "server" },
    { "name": "signature",            "group": "sender",    "filledBy": "server" },
    { "name": "date",                 "group": "date",      "filledBy": "server" }
  ],
  "dateFormats": ["short", "medium", "long", "full", "weekday", "iso"],
  "dateOffsetUnits": ["d", "w", "m"],
  "maxNameLength": 255
}
```

Zwei Variablen nehmen Argumente:

- `{{date|offset=+7d|format=long}}` — `offset` ist ein Vorzeichen, eine Zahl und eine der
  `dateOffsetUnits`; `format` ist eines der `dateFormats` oder `pattern:` gefolgt von einem
  ICU-Muster (`pattern:dd.MM.yyyy`). Beide sind optional; die Vorgabe ist heute, `long`. Kein `{`,
  `}` oder `|` in einem Argument.
- `{{signature}}` folgt der Adresse in Von. `{{signature|account=<accountId>}}` oder
  `{{signature|alias=<identityId>}}` benennt eine, die genommen wird, egal welche Adresse in Von
  steht.

Geschweifte Klammern um alles, was keiner der aufgeführten Namen ist, sind normaler Text und
bleiben stehen. Zeig Variablen in einem Editor als Plaketten, wenn du kannst; speichere sie als
Tokens.

#### Eine einfügen: `Template/render`

**Füg nie `htmlBody` aus `Template/get` ein.** Lass den Server rendern:

```json
["Template/render", {
  "id": "12",
  "accountId": "3",
  "identityId": "7",
  "recipient": { "name": "Dana Whitfield", "email": "dana@example.org" }
}, "r1"]
```

`accountId` ist **hier Pflicht** — es ist das Konto, von dem die Nachricht geschrieben wird.
`identityId` ist die Identity in Von, wenn das nicht die eigene Adresse des Kontos ist; sie
entscheidet, welche Signatur `{{signature}}` meint. `recipient` ist die erste **An**-Adresse und
optional.

```json
["Template/render", {
  "accountId": "3",
  "id": "12",
  "subject": "Reminder: invoice from September 25, 2026",
  "htmlBody": "<p>Hi Dana,</p><p>…</p><div class=\"pl-signature\" data-pl-signature>…</div>",
  "textBody": "Hi Dana,\n…",
  "openVariables": []
}, "r1"]
```

Was du mit der Antwort machst:

- **`subject` füllt nur eine leere Betreffzeile.** Überschreib nie einen, den der Benutzer getippt
  hat, und nie den einer Antwort.
- **Füg `htmlBody` an der Schreibmarke ein** (oder `textBody` in einem Nur-Text-Editor). Von da an
  ist es der Text des Benutzers.
- **Eine Signatur.** Enthält `htmlBody` einen `data-pl-signature`-Block und die Nachricht hat schon
  einen, ersetz den vorhandenen, statt einen zweiten anzuhängen. Ein Block, der zusätzlich
  `data-pl-signature-pinned` trägt, wurde von der Vorlage benannt: Tausch ihn nicht, wenn sich Von
  ändert.
- **`openVariables` ist nicht leer, wenn eine Empfänger-Variable nicht beantwortet werden konnte**
  — es wurde kein `recipient` geschickt, oder er hat eine Adresse und keinen Namen. plMail rät
  keinen Vornamen aus einer Adresse. Diese Variablen stehen noch in den Texten: in `htmlBody` als
  `<span data-pl-var="recipient.first_name">First name</span>`, in `subject` und `textBody` als
  `{{recipient.first_name}}`. Render entweder noch einmal, sobald der Empfänger bekannt ist (wenn
  der Benutzer den eingefügten Text noch nicht bearbeitet hat), oder ersetz die Markierungen
  selbst, wenn An eine Adresse bekommt. **Frag vor dem Senden nach, solange welche offen sind** —
  eine Nachricht, die mit einer offenen rausgeht, lautet „Hi First name,“.

Daten werden in der Zeitzone des Benutzers berechnet und in der Sprache geschrieben, die er in
plMail eingestellt hat, ebenso die Beschriftungen in offenen Markierungen.

### Ende-zu-Ende-Verschlüsselung: `urn:plmail:params:jmap:keys`

plMail verschlüsselt mit OpenPGP und S/MIME Ende zu Ende. **Der Server hat nie einen lesbaren Schlüssel und nie
den Text einer verschlüsselten Nachricht**; deine App macht die Kryptografie selbst, wie die Web-App
im Browser (Konzept: [Issue #28](https://github.com/karatektus/pl_mail/issues/28), Abschnitt 13).
Diese Capability liefert, was du dafür brauchst. Das Capability-Objekt trägt die Konstanten;
`accountCapabilities` trägt pro Konto `keepsDecryptedMail`.

**Jede Verpackung** ist `v1.<iv>.<chiffrat>`, beides Base64 (Standardalphabet), AES-256-GCM, mit dem
**Zweck-String als Associated Data**: `purposes.userKey` für einen User-Key,
`purposes.addressKeyToken` für das Token eines Adress-Keys, `purposes.smimeKey` für einen privaten
S/MIME-Schlüssel, `purposes.pairingTransfer` für das Kopplungspaket.

**Die Schlüssel aufs Gerät bringen — Kopplung.** Hat der Browser, der den Kopplungs-QR-Code zeigt,
den Schlüsselbund offen, trägt die URI den Übertragungsschlüssel im Fragment:
`plmail://pair?host=…&code=…#k=<base64url, 32 Bytes>`. Das Fragment erreicht den Server nie. Die
Antwort beim Einlösen (`POST /device/pair`) hat dann neben `secret` und `username` ein Feld `keys`;
öffne es mit dem Übertragungsschlüssel (`purposes.pairingTransfer`) und du bekommst JSON
`{"v": 1, "userKeys": [{"id": 3, "key": "<base64, 32 Bytes>"}]}`. Leg die User-Keys unter einem
eigenen Keystore-Schlüssel ab. Ein QR-Code ohne `#k=` koppelt ohne Schlüssel.

**Anmelden über den Browser (#950).** Statt eines QR-Codes kann eine App
`/device/connect?name=<Gerät>&challenge=<S256>` in einem Browser-Tab öffnen (auf Android ein Custom
Tab). Die Seite liegt hinter der Web-Anmeldung, also funktionieren dort Passwort, Zwei-Faktor und
Single Sign-on. Die Challenge entsteht wie bei OAuths PKCE: ein zufälliger Verifier (32 Bytes,
base64url) und `challenge = base64url(SHA-256(verifier))` ohne Padding, 43 Zeichen; ohne sie
verweigert die Seite. Bestätigt die Person, öffnet der Browser denselben Link
`plmail://pair?host=…&code=…`, den ein QR-Code trägt, mit `#k=`, wenn dieser Browser den
Schlüsselbund offen hatte. Löse ihn mit `{"code": …, "deviceName": …, "verifier": …}` ein: Ein Code
von dieser Seite wird ohne den passenden Verifier abgelehnt und ist durch den Versuch verbraucht, also
ist ein Code, den unterwegs eine andere App abgefangen hat, nichts wert. Codes aus einem QR-Code haben
keine Challenge und ignorieren einen Verifier.

**Notlösung — einmal das Geheimnis des Schlüsselbunds.** `Keyring/get` (ohne `accountId`, ein
Objekt mit der id `singleton`) liefert `root`, `rootKdf: {salt, iterations}` und
`userKeys: [{id, wrapped, status}]`. `root` sagt, an welchem Geheimnis der Schlüsselbund hängt, und
damit, wonach du die Person fragst:

- `password` — ihr plMail-Passwort. `rootKdf` ist dasselbe wie `kdf`, die Parameter der Anmeldung.
  Es ist null, solange der gespeicherte Hash des Kontos noch vom Passwort selbst stammt; ein solches
  Konto hat noch keinen Schlüsselbund.
- `passphrase` — ihre **Verschlüsselungs-Passphrase**, bei einem Konto, das sich nur über Single
  Sign-on anmeldet und kein plMail-Passwort hat. Frag nach der Passphrase, nie nach einem Passwort,
  und sag dazu, dass es nicht das Passwort des Anmeldedienstes ist. Ein `rootKdf.salt` von null
  heißt, die Verschlüsselung ist noch nicht eingerichtet: Es gibt nichts zu öffnen, und eingerichtet
  wird sie in der Web-App (Einstellungen → Verschlüsselung), nicht über JMAP.

In beiden Fällen leite `masterKey = PBKDF2-SHA256(geheimnis, rootKdf.salt, rootKdf.iterations,
32 Bytes)` (das Geheimnis NFC-normalisiert, UTF-8) und
`wrapKey = HKDF-SHA256(masterKey, salt = leer, info = kdf.wrapKeyInfo, 32 Bytes)` ab und öffne damit
jedes aktive `wrapped` mit `purposes.userKey`. Ein Geheimnis, das keinen öffnet, ist falsch — bei
einer Passphrase ist das die einzige Prüfung, die es gibt; der Server hat nichts, womit er sie
vergleichen könnte. Die Passphrase kann sich in der Web-App ändern; öffnet ein zwischengespeicherter
`wrapKey` die User-Keys nicht mehr, frag erneut.

**Adress-Keys.** `Keyring/get` liefert außerdem `addressKeys: [{id, userKeyId, fingerprint,
publicKey, privateKey, token, status, addresses: [{email, primary}]}]`. Öffne `token` mit dem
User-Key `userKeyId` (`purposes.addressKeyToken`); es ist die Passphrase des gepanzerten
`privateKey`. Neue Adressen, erneuerte Schlüssel und Passwortwechsel in der Web-App brauchen keine
neue Kopplung: Sie hängen am User-Key, den du schon hast. Signiere mit dem `active`-Schlüssel, in
dessen `addresses` die From-Adresse `primary` ist; entschlüsseln geht mit jedem.

Jeder Adress-Key trägt außerdem `publications: [{host, email, state, checkedAt}]` — wo die Person
ihn auf einem Schlüsselserver veröffentlicht hat und was der Server zuletzt sagte (`unpublished`,
`pending`, `published`, `revoked`) —, und der Schlüsselbund `publishTo: [host]`, die Server, auf
denen sie veröffentlichen kann. Veröffentlicht wird in der Web-App (Einstellungen → Verschlüsselung);
eine JMAP-Methode dafür gibt es nicht.

**Lesen.** Email hat fünf plMail-Properties: `cryptoType` (`pgp_encrypted`, `pgp_signed`,
`pgp_inline_encrypted`, `pgp_inline_signed`, `smime_encrypted`, `smime_signed` oder null),
`encrypted`, `signatureState` (`valid`, `untrusted`, `invalid`, `unknown_key`, `key_changed` oder
null — für signierte Mails, vom Server geprüft), `signer` und `decryptedOnServer`. Für eine
verschlüsselte Nachricht sind die `bodyValues` leer, außer bei `decryptedOnServer`; lade ihre
`blobId` (das Chiffrat, wie es ankam), entschlüssele und zerlege die innere MIME-Nachricht selbst.
Eine Signatur innerhalb der Verschlüsselung prüfst du gegen `ContactKey/get`.

**Kontaktschlüssel und Schreiben.** `ContactKey/get` listet die Schlüssel, die plMail kennt
(`status: current` ist der verwendete; `changed` wartet darauf, in der Web-App angenommen zu
werden), mit `encrypt`, `sign` und `scheme` pro Empfänger, und woher der Schlüssel kam: `origin`
(`wkd`, `keyserver`, `attached`, `autocrypt`, `manual`) und `originHost`, der Hostname des
Schlüsselservers bei `keyserver` (sonst null). `ContactKey/lookup` mit `{emails, lookup: true,
accountId, from}` sagt, was das Web-Schreibfenster gesagt bekommt: den Schlüssel jedes Empfängers —
über den Server nachgeschlagen, falls plMail keinen hat, in der WKD seiner Domain und danach auf den
öffentlichen Schlüsselservern, die Installation und Person erlauben — und den eigenen Schlüssel des
Absenders. Auch der `key` jedes Empfängers trägt `origin` und `originHost` (beide null beim eigenen
Schlüssel der Person, was `own: true` schon sagt); zeig an, woher ein Schlüssel kam, wie die Web-App,
denn ein Schlüssel von einem Schlüsselserver heißt nur, dass jemand dem Server die Adresse bestätigt
hat. Verschlüssele, wenn alle Empfänger einen Schlüssel haben, wie die Web-App.

Jeder Empfänger trägt außerdem `encrypt` — `auto`, `always` oder `never` —, auch die eigenen Adressen
der Person. Steht die Nachricht auf automatisch, heißt `never` bei irgendeinem Empfänger, dass sie
nicht verschlüsselt wird, und `always` verweigert, sie unverschlüsselt zu senden, weil jemand anderes
darauf keinen Schlüssel hat. Die Web-App setzt es in einem Feld, das das Schloss öffnet, mit
An / Aus / Auto für jeden Empfänger mit Schlüssel; mach es genauso mit `RecipientPolicy/set`
`{email, encrypt}`, das `{email, encrypt}` zurückgibt und `notFound` ist für eine Adresse, für die
plMail keinen Schlüssel hat (Mails dorthin sind ohnehin unverschlüsselt).

**Senden.** Bau die MIME-Nachricht selbst, verschlüssele sie an alle Empfänger **und den Absender**
(oder signiere sie), lade sie hoch und importiere sie mit `Email/import` und
`keywords: {"$draft": true}`. Für eine verschlüsselte Nachricht gib `fingerprints` mit — die
primären Fingerprints der Empfänger-Schlüssel (und deines eigenen), an die du verschlüsselt hast —
und `signer`; der Import wird mit `forbidden` abgelehnt, wenn das nicht für jeden Empfänger der
aktuelle Schlüssel ist. Dann sendet `EmailSubmission/set`: Der Server schreibt die äußeren Header aus
der Nachricht und legt deine Content-*-Header und den Body **Byte für Byte** auf die Leitung, damit
eine Signatur darüber hält. Dieselbe Prüfung läuft beim Versand noch einmal; änderst du die
Empfänger, wird nicht gesendet. Rückgängig und geplanter Versand funktionieren wie bei jeder
Submission.

**S/MIME.** `Keyring/get` liefert außerdem `smimeCertificates: [{id, userKeyId, fingerprint,
certificate, chain, privateKey, addresses, subject, issuer, notBefore, notAfter, status}]`: die
eigenen Zertifikate der Person (PEM) mit ihren privaten PKCS#8-Schlüsseln, jeweils direkt unter dem
User-Key `userKeyId` verpackt, mit `purposes.smimeKey`. `status` ist `active` oder `retired` (durch ein
neueres Zertifikat ersetzt; damit entschlüsseln, nie damit signieren oder verschlüsseln).
`ContactKey/lookup` antwortet für jeden Empfänger mit `smime: {fingerprint, certificate, verified,
notAfter}` oder null — dem aktuellen, nicht abgelaufenen Zertifikat des Kontakts oder dem eigenen für
die eigenen Adressen — und für den Absender mit `smime`, dem Fingerabdruck des Zertifikats für die
Absenderadresse. Die Web-App verschlüsselt mit OpenPGP, wenn jeder Empfänger einen `key` hat, sonst mit
S/MIME, wenn jeder Empfänger `smime` hat, der Absender eines hat und es kein Bcc gibt; mach es genauso.
Ein S/MIME-`Email/import` wird an seinem Content-Type erkannt (`application/pkcs7-mime;
smime-type=enveloped-data` oder `multipart/signed` mit `application/pkcs7-signature`): Gib in
`fingerprints` die SHA-256-Fingerabdrücke der Zertifikate an, an die du verschlüsselt hast, und in
`signer` den Fingerabdruck des Absender-Zertifikats — ein signierter oder verschlüsselter
S/MIME-Import wird mit `forbidden` abgelehnt, wenn das nicht das aktive, nicht abgelaufene Zertifikat
der Person für die Absenderadresse ist. Verschlüssele mit AES-256-CBC und RSA-Schlüsseltransport mit
PKCS#1 v1.5, Empfänger über Aussteller und Seriennummer, und signiere mit SHA-256 — so lesen es
Outlook und Thunderbird.

**S/MIME-verschlüsselte Mail lesen.** Eine Signatur in einer verschlüsselten Nachricht sieht der
Server nicht. Hast du eine entschlüsselt und ihre Signatur geprüft, frag also den Server, was sie
bedeutet: `ContactKey/smimeSigner {accountId, emailId, certificate, chain?}` mit dem Zertifikat des
Unterzeichners und dem Rest der Kette der Signatur (PEM). Die Antwort ist `{state, signer}`: `state`
ist `valid` (vom Trust Store bestätigt, oder das eigene Zertifikat der Person), `untrusted` (intakt,
aber niemand bürgt dafür), `key_changed` (unbestätigt und nicht das Zertifikat, das für den Absender
hinterlegt ist) oder `invalid` (es nennt den Absender nicht oder ist nicht lesbar), und `signer` ist
sein SHA-256-Fingerabdruck. Der Absender ist das From der Nachricht selbst, nie deine Angabe. Der
Server behält das Zertifikat außerdem für den Absender, außer es ist das eigene der Person oder
`invalid` — so bietet `ContactKey/lookup` es an und eine Antwort kann verschlüsselt werden. Zeig den
Zustand so, wie die Web-App es tut. Angenommen wird nur eine `smime_encrypted`-Email (sonst
`forbidden`); eine, die nicht im Konto ist, ist `notFound`.

**Web Key Directory.** `Keyring/get` liefert außerdem `wkd: [{email, state, published, fingerprint,
urls: {advanced, direct}}]` — die Adressen der Person auf den Domains, für die die Installation
Schlüssel veröffentlicht, und was ihr Web Key Directory für jede tut. `state` ist `published`,
`switched_off`, `no_key` oder `not_sign_in_address` (veröffentlicht wird immer nur die
Anmeldeadresse); `fingerprint` ist der Schlüssel, der ausgeliefert wird oder würde. Leer, wenn die
Installation keine Schlüssel veröffentlicht. Das Veröffentlichen schaltet die Web-App um
(Einstellungen → Verschlüsselung); eine JMAP-Methode dafür gibt es nicht.

**Verschlüsselte Betreffs (RFC 9788). Die Web-App legt `Subject`, `From`, `To` und `Cc` in die
verschlüsselte Entität, markiert mit `protected-headers="v1"`, und schickt außen `...` als Betreff.
Lies nach dem Entschlüsseln den inneren `Subject` und zeig ihn statt eines äußeren `...` (oder
`[...]`); fülle damit den Betreff einer Antwort. Beim Senden genauso: die inneren Header in deiner
Entität, `Subject: ...` auf der Nachricht, die du importierst.

**Konten, die entschlüsselte Mails behalten.** Ist `keepsDecryptedMail` true, arbeite
`DecryptedMail/pending` ab (`{accountId, limit}` → `ids`): Lade den Blob jeder Email, entschlüssele,
lade die **innere MIME-Nachricht als Ganzes** hoch und übergib sie mit `DecryptedMail/store`
(`{accountId, emails: {emailId: blobId}}` → `stored`, `notStored`). Der Server zerlegt und bereinigt
sie selbst; Suche, Pakete, Termine und Regeln funktionieren dann mit ihr.

**Geteilte Postfächer.** Ein geteiltes Postfach kann einen eigenen Schlüssel haben (Team-Funktionen).
Die Capability `urn:plmail:params:jmap:keys` des geteilten Kontos trägt `mailboxKey: {fingerprint,
held}`, oder `null`, wenn das Postfach keinen eigenen Schlüssel hat und Mail daran an den
Adressschlüssel der Eigentümerin verschlüsselt ist. `held: false` heißt, die Person wartet noch auf
den Schlüssel: Der Browser einer Administratorin übergibt eine Kopie. Zeig „Warte auf den Schlüssel“,
statt am Entschlüsseln zu scheitern. Eine Kopie öffnest du in drei Schritten:

1. **Empfangsschlüssel.** `Keyring/get` liefert `receivingKeys: [{id, userKeyId, fingerprint,
   publicKey, privateKey, token}]`. Öffne `token` mit dem Benutzerschlüssel `userKeyId`
   (`purposes.receivingKeyToken`). Es ist die Passphrase des gepanzerten `privateKey`.
2. **Kopie.** `mailboxKeys: [{id, accountId, fingerprint, publicKey, privateKey, status, expiresAt,
   receivingKeyId, wrapped, keepDecrypted}]` enthält einen Eintrag pro Postfach, für das die Person
   einen Schlüssel hält. `wrapped` ist eine OpenPGP-Nachricht, verschlüsselt an den Empfangsschlüssel
   `receivingKeyId`. Entschlüsselt ergibt sie das Token.
3. **Postfachschlüssel.** Das Token ist die Passphrase des `privateKey` der Kopie. Entschlüssle damit
   die Mail des geteilten Kontos.

Beim Schreiben aus dem geteilten Postfach gib dessen `accountId` an `ContactKey/lookup`. `sender`
nennt dann den Postfachschlüssel (`fingerprint`, und `mailbox` gesetzt auf die Konto-ID). Signiere mit
diesem Schlüssel und verschlüssle die gesendete Kopie an ihn, wie das Web. `DecryptedMail/pending`
und `DecryptedMail/store` funktionieren auf dem geteilten Konto für alle, die es lesen dürfen, wenn
`keepDecrypted` true ist. Der Schlüsselbund bleibt hier nur lesbar: Der Empfangsschlüssel entsteht,
und Kopien werden übergeben, in einem Browser. `mailboxKeyRequests` sind für den Browser der
Eigentümerin; eine App ignoriert sie.

**Nicht** entschlüsselten Text anderswohin schicken, unverschlüsselt auf der Platte zwischenspeichern
oder den Text einer verschlüsselten Nachricht in einer Benachrichtigung zeigen („Verschlüsselte
Nachricht“ ist alles, außer bei `decryptedOnServer`). Antwortet das App-Passwort mit 401, lösch die
Schlüssel mit.

### Blobs: hochladen und herunterladen

**Upload** — `POST {uploadUrl}` mit rohen Bytes und einem `Content-Type`:

```json
{ "accountId": "7", "blobId": "u-91", "type": "image/png", "size": 40213 }
```

Höchstens 50 MB (passend zu `maxSizeUpload`); größer ergibt `tooLarge` / 413. Der angegebene Typ
wird als Metadatum gespeichert und zurückgegeben, genau wie die Spezifikation es verlangt —
nichts wird geparst oder geglaubt. Uploads sind *vorgemerkt*: Ungenutzte räumt ein geplanter
`app:prune:blobs`-Job weg, lade also nahe an dem Zeitpunkt hoch, an dem du den Blob referenzierst.

**Download** — `GET {downloadUrl}` mit ausgefüllten `{accountId}`, `{blobId}`, `{name}`.

`blobId` hat einen Namensraum und ist opak: `m-<id>` (die RFC822-Quelle einer ganzen Nachricht),
`p-<id>` (ein Anhangs-Part), `u-<id>` (ein vorgemerkter Upload). Zerleg sie nicht — den
Namensraum gibt es gerade deshalb, weil die zugrunde liegenden Tabellen unabhängige
Autoincrement-IDs haben.

**Sicherheitsverhalten, um das du herum entwerfen musst:** Der Query-Parameter `accept` wird
**ignoriert** (ihn zu beachten ließe eine Aufruferin HTML als Bild umetikettieren).
`X-Content-Type-Options: nosniff` wird immer gesetzt, und **nur `image/*` wird inline
ausgeliefert** — alles andere kommt mit einer Attachment-Disposition zurück. Das wiegt hier
schwerer als in der Web-Oberfläche, weil ein JMAP-Client die URL womöglich direkt an eine Webview
weiterreicht. Bau keinen Betrachter, der inline gerendertes Beliebiges voraussetzt.

Das Segment `{name}` dient nur dem Dateinamen beim Download und wird nie für das Nachschlagen
geglaubt.

### Anhangsvorschau: `urn:plmail:params:jmap:attachmentpreview`

Das Web öffnet Word-, OpenDocument-, RTF-, Tabellen-, CSV-, Text- und Folien-Anhänge in einem
Betrachter und listet, was in einem Archiv steckt. Die Leser liegen auf dem Server, in einer Kopie;
deine App liest diese Dateien nicht selbst
([#1404](https://github.com/karatektus/pl_mail/issues/1404)). Frag, als was ein Anhang gezeigt
werden kann:

```json
["AttachmentPreview/get", { "accountId": "7", "blobIds": ["p-123", "p-124", "p-125"] }, "a"]
→ { "accountId": "7", "notFound": [], "list": [
    { "blobId": "p-123", "kind": "page", "format": "xlsx",
      "url": "https://mail.example.com/app-preview/…", "expires": "2027-01-02T10:30:00Z" },
    { "blobId": "p-124", "kind": "archive", "format": "zip", "archive": { … } },
    { "blobId": "p-125", "kind": "none", "format": null, "reason": "unsupported" } ] }
```

- **`page`**: öffne `url` in einer WebView. Es ist die Seite des Web-Betrachters ohne das Web
  drumherum: keine Titelleiste, kein Download-Knopf (zeichne deinen eigenen), keine Sitzung und kein
  Cookie. Häng beliebige von `theme=light|dark` (weggelassen: das eigene Theme der Person),
  `lang=<locale>` (weggelassen: ihre Sprache) und `textSize=<Prozent>` (50–200) als Query-Parameter
  an. Die URL gilt bis `expires`, für alles, was die Seite lädt (ihre Bilder, ihre Tabellenblätter),
  und hört früher auf, wenn die Person den Zugriff auf das Postfach verliert. Der Wert der
  Capability auf oberster Ebene sagt, wie lange das ist (`{ "grantLifetime": 1800 }`, Sekunden);
  frag jedes Mal neu, wenn der Betrachter aufgeht, statt URLs aufzuheben. Ein Dokument, das sich
  nicht lesen lässt, öffnet eine Seite, die das sagt, wie im Web.
- **`archive`**: die Liste als Daten, für deine eigene Liste: `files`, `size` (beide eine Untergrenze,
  wenn `complete` false ist), `truncated` (Einträge wurden weggelassen), `encrypted` und `entries`,
  jeder mit `path`, `name`, `depth`, `isFolder`, `size`, `modified` (UTCDate oder `null`) und
  `encrypted`, in der Reihenfolge, in der sie zu zeichnen sind, Ordner vor ihrem Inhalt. Nichts in
  einem Archiv lässt sich öffnen.
- **`none`**, mit `reason`: `unsupported` (kein Leser dafür: ein PDF, ein Bild oder Video, ein altes
  `.doc`; zeig, was du selbst zeigen kannst), `encrypted` (der Teil ist noch verschlüsselt),
  `tooLarge` oder `unreadable`. Biete stattdessen Herunterladen und Öffnen mit an.
- Bis zu 50 Blob-Ids pro Aufruf. Eine Id, die kein Anhang dieses Kontos ist, steht in `notFound`.

### Aktuell bleiben: Push

Drei Mechanismen, absteigend danach, was du bevorzugen solltest.

**1. `PushSubscription` — die richtige Antwort für Zustellung im Hintergrund.**

Zwei Transporte hinter einem Objekt. Ein Create mit `url` und `keys` ist eine
**Web-Push**-Subscription; ein Create mit `fcmToken` eine **Firebase**-Subscription. `fcmToken`
ist eine plMail-Erweiterung des Objekts aus RFC 8620; alles andere — `deviceClientId`, `types`,
`expires`, der Handshake — ist identisch.

```jsonc
// Web Push
["PushSubscription/set", { "create": { "s1": {
  "deviceClientId": "phone-42",
  "url": "https://ntfy.example.com/…",
  "keys": { "p256dh": "…", "auth": "…" },
  "types": ["Email", "Mailbox"]
}}}, "0"]

// Firebase — nur, wenn die Session "fcm": true sagt
["PushSubscription/set", { "create": { "s1": {
  "deviceClientId": "phone-42",
  "fcmToken": "cX9…:APA91b…",
  "types": ["Email", "Mailbox"]
}}}, "0"]
```

Die beiden Formen schließen einander aus. Ein Create mit `fcmToken` *und* `url` wird mit
`invalidProperties` abgelehnt und benennt den Konflikt, statt dass eines für dich ausgewählt wird.
`keys` ist mit `url` Pflicht und **mit `fcmToken` optional** — schick es mit, siehe
[Versiegelte Nutzlasten über FCM](#versiegelte-nutzlasten-über-fcm). Ein Create mit `fcmToken` auf einer Instanz, auf der FCM nicht konfiguriert oder
abgeschaltet ist, wird mit `forbidden` abgelehnt — prüf zuerst die Capability; das hier ist nur
das Auffangnetz.

`PushSubscription/get` meldet, welche Art du bekommen hast, als schreibgeschütztes `transport` mit
`"webpush"` oder `"fcm"`. Du brauchst das, weil `deviceClientId` je Gerät stabil ist und ein
erneutes Registrieren die Zeile *ersetzt*: Ein Telefon, das von einem UnifiedPush-Distributor auf
Firebase gewechselt ist, hat eine Subscription, nicht zwei. Weder `keys` noch `fcmToken` werden je
zurückgegeben — beides ist die Adresse eines Geräts, und sie zurückzuspiegeln hieße, dass jede
Person, die eine Antwort lesen kann, dorthin pushen könnte. `url` ist bei einer
FCM-Subscription `null`.

**Ein FCM-Token zu rotieren** ist ein `PushSubscription/set`-`update` mit `fcmToken` auf einer
bestehenden FCM-Subscription — die einzige Adress-Eigenschaft, die ein Update ändern darf, weil
Android Tokens nach eigenem Zeitplan neu ausstellt. Es spannt den Handshake neu: `verified` fällt
auf false zurück, und an das neue Token geht sofort eine frische `PushVerification`, die du genauso
behandelst wie die erste. `url` und `keys` bleiben nur beim Anlegen setzbar; wo eine verschlüsselte
Nutzlast hingeht, ändert man mit einem neuen Create.

**Es gibt einen verpflichtenden Verifikations-Handshake, und er ist der springende Punkt.** Beim
Anlegen schickt der Server sofort ein `PushVerification`-Objekt an die Adresse, die du angegeben
hast — per POST an den Endpunkt bei Web Push, als gewöhnliche FCM-Datennachricht bei Firebase, in
beiden Fällen dasselbe JSON. Du liest den Code daraus und schickst ihn per
`PushSubscription/set`-Update zurück. **Bis du das tust, empfängt die Subscription nichts.** Genau
das verhindert, dass der Endpunkt ein offenes Relay wird — ohne ihn könnte jede Person mit einem
Konto die Adresse einer Fremden registrieren. Plane diesen Roundtrip in deinem Einstieg ein.

**Jeder Versuch, dein Gerät zu erreichen, wird serverseitig protokolliert, und du kannst der
Nutzerin sagen, wo sie nachsieht.** Die Verifikation, auf die du wartest, und jede spätere
`StateChange` schreiben eine Zeile, die diese Nutzerin unter **Einstellungen →
Benachrichtigungen** sieht (pro Gerät: Transportweg, Bestätigungsstand und die letzte Zustellung
mit ihrem Ergebnis) und eine Administratorin unter **/admin/push**. „Die App hat sich registriert
und nie ihren Code bekommen" ist damit beantwortbar, ohne dass jemand ein Container-Log liest: Die
Zeile sagt, ob der Server es versucht hat und was der Transportweg geantwortet hat —
`UNREGISTERED`, ein 410 oder „übersprungen, diese Installation hat keine Schlüssel". Protokolliert
wird der `@type` der Nutzlast und sonst nichts von ihr, das Protokoll wird also nie zu einer
Aufzeichnung der Mail-Aktivität; bau nichts, das mehr voraussetzt.

**2. EventSource (SSE) — für eine Sitzung im Vordergrund, kurz.**

`GET {eventSourceUrl}`, `text/event-stream`. Sendet unmittelbar beim Verbinden ein
`state`-Ereignis (damit du ohne zusätzlichen Roundtrip weißt, wo du stehst), danach weitere
`state`-Ereignisse bei Änderungen, dazu `ping`-Ereignisse (standardmäßig 30 s, mindestens 5 s).

**Lies das, bevor du es verwendest:** Jede Verbindung **belegt für ihre gesamte Lebensdauer einen
PHP-Worker**. Unter FrankenPHP ist das eine harte Kapazitätsgrenze — N verbundene Clients heißt N
belegte Worker, und wenn alle vergeben sind, beantwortet der Server keine gewöhnlichen Anfragen
mehr. Auf einem heimischen NAS ist N klein. Folglich **schließt der Server jede Verbindung nach
300 Sekunden hart** und erwartet, dass du dich neu verbindest. Verbinde dich mit Backoff neu, und
**trenn die Verbindung, sobald deine App in den Hintergrund geht**. Zustellung im Hintergrund
gehört auf Web Push, nicht hierher.

`?closeafter=state` gibt dir einen StateChange und ein sofortiges Schließen — der billige Weg,
neu zu synchronisieren, ohne eine Verbindung zu halten.

**3. Polling** — der Rückfall. Halt es selten; das hier ist irgendjemandes Raspberry Pi.

**Was ein Push tatsächlich enthält:**

```json
{ "@type": "StateChange", "changed": { "7": { "Email": "9", "Mailbox": "3" } } }
```

Bewusst winzig. **JMAP pusht nie Mail-Inhalte, nur die Nachricht, dass sich ein State-Token
bewegt hat.** Danach rufst du `Email/changes` auf, um herauszufinden, was. Verfolgte Typen:
`Mailbox`, `Email`, `Thread`, `EmailSubmission`. `Identity` ist ausgenommen — es ändert sich nur,
wenn die Nutzerin ihre eigenen Adressen bearbeitet, was sie gerade in deiner App getan hat.

**Über FCM kommt dasselbe JSON als Datennachricht an**, nie als `notification`-Nutzlast — die
Systemleiste darf nichts zeichnen, bevor deine App es gesehen hat, denn nur du weißt, ob die
Nutzerin ohnehin gerade auf dieses Postfach schaut. Das Objekt von oben ist der String-Wert eines
einzelnen Datenschlüssels:

```json
{
  "message": {
    "token": "cX9…:APA91b…",
    "data": { "payload": "{\"@type\":\"StateChange\",\"changed\":{\"7\":{\"Email\":\"9\"}}}" },
    "android": { "priority": "HIGH", "ttl": "86400s", "collapse_key": "plmail-state-change" }
  }
}
```

`RemoteMessage.getData()["payload"]` ist also ein JSON-String, und dessen `@type` ist entweder
`StateChange` oder `PushVerification` — die beiden Typen, die keinen Inhalt tragen. Die Collapse-Keys sind je Typ getrennt —
`plmail-state-change` und `plmail-push-verification` —, damit ein Rückstau von StateChanges auf den
neuesten zusammenfällt, ohne je eine unzugestellte Verifikation zu verwerfen. Nachrichten leben
24 Stunden.

Ein Token, zu dem FCM `UNREGISTERED` oder `NOT_FOUND` meldet, **löscht die Subscription**, genau
wie ein 404/410 bei Web Push. Kontingent-Ablehnungen und Firebase-Ausfälle tun das nicht.

#### Versiegelte Nutzlasten über FCM

Ein StateChange und eine Verifikation sind Tokens und IDs und reisen als lesbares JSON in `payload`.
Alles, was **Inhalt** trägt — heute `CalendarAlert`, eine Erinnerung mit dem Titel des Termins, und
`UpdateAvailable` —, geht nie lesbar durch Firebase. Es wird für einen Schlüssel versiegelt, den
deine App registriert, oder es wird an dieses Gerät gar nicht geschickt.

Registrier den Schlüssel mit der Subscription, genau wie ein Browser es für Web Push tut
(RFC 8291): Erzeug auf dem Gerät ein P-256-Schlüsselpaar und ein 16-Byte-Geheimnis, behalt den
privaten Schlüssel dort und schick

```json
["PushSubscription/set", { "create": { "s1": {
  "deviceClientId": "phone-42",
  "fcmToken": "cX9…:APA91b…",
  "keys": { "p256dh": "<base64url, unkomprimierter 65-Byte-Punkt>", "auth": "<base64url, 16 Bytes>" },
  "types": ["Email", "Mailbox"]
}}}, "0"]
```

Eine bestehende FCM-Subscription bekommt Schlüssel, oder neue, per `update` mit `keys`. Das
wiederholt keinen Handshake. Prüf vorher `fcmEncryption` in der Session: Ein Server ohne das lehnt
die Eigenschaft ab.

Eine versiegelte Nachricht hat **keinen Schlüssel `payload`**. Sie hat stattdessen `encrypted`:

```json
{ "message": { "token": "…", "data": { "encrypted": "<base64url>" }, "android": { "priority": "HIGH", "ttl": "86400s" } } }
```

Der Wert ist, base64url-kodiert, Byte für Byte der Body, den ein Web-Push-POST mit
`Content-Encoding: aes128gcm` getragen hätte: der RFC-8188-Header (16 Byte Salt, 4 Byte
Record-Größe, 1 Byte Schlüssellänge, der 65-Byte-Public-Key des Servers), gefolgt von einem
verschlüsselten Record. Entschlüssel ihn, wie RFC 8291 §3.4 es beschreibt — ECDH zwischen deinem
privaten Schlüssel und dem Schlüssel im Header, HKDF mit deinem `auth`-Geheimnis —, nimm das
abschließende `0x02` weg, und du hast das JSON-Objekt, das du wie jede andere Nutzlast behandelst.
RFC 8291 Anhang A ist ein vollständiger Testvektor.

```json
{ "@type": "CalendarAlert", "title": "Dentist", "body": "in 15 minutes",
  "url": "/calendar/day/2026-10-16", "tag": "412/display-15m/2026-10-16T09:00:00Z" }
```

`tag` bezeichnet eine Erinnerung für ein Vorkommen: Nimm es, damit eine erneute Zustellung die
Benachrichtigung ersetzt, statt eine zweite hinzuzufügen. Eine versiegelte Nachricht trägt keinen
Collapse-Key, zwei Erinnerungen an zwei Termine ersetzen einander also nie.

**Ein Gerät, das keinen Schlüssel registriert hat, bekommt diese gar nicht.** Das Zustellprotokoll
vermerkt das Auslassen als `no-encryption-key`. Erinnerungen auf diesem Gerät hängen dann davon ab,
was die App lokal plant.

Jedes Token kommt aus demselben State-Manager, den auch die `/get`- und `/changes`-Methoden
verwenden; ein Push und ein anschließendes `/changes` können sich also nie widersprechen.

**Änderungen seitenweise:** `/changes` liefert höchstens **256** Zeilen je Aufruf und setzt
`hasMoreChanges`. Die Grenze ist für Mobilgeräte bewusst bescheiden — lauf in einer Schleife, bis
sie sich löst.

### Das Sync-Modell, von Anfang bis Ende

Zu verstehen, woher die Mail kommt, hilft dir, in deiner Oberfläche die richtigen Erwartungen zu
setzen:

| Kontoart | Einlesen | Sofortige Zustellung |
|---|---|---|
| IMAP | plMails eigener IMAP-Client, eine IDLE-Verbindung je Ordner, alle in einem beaufsichtigten Prozess | IMAP IDLE — funktioniert im LAN, keine öffentliche URL nötig |
| Gmail | Gmail REST + Batch API über OAuth2 | Google Cloud Pub/Sub watch → `/gmail/push` (verlangt öffentliches HTTPS und eine einmalige Einrichtung der Instanz) |
| Outlook / M365 | Microsoft Graph über OAuth2 (**nicht IMAP** — Exchange Online blockiert es unter den Security Defaults) | Graph-Subscriptions → `/webhook/graph` (verlangt öffentliches HTTPS) |

Ein geplanter Polling-Sync (alle 15 Minuten) sichert alle davon ab, wann immer kein Push
verfügbar ist. Also: **Deine App sollte allein aufgrund von Push nie behaupten, Mail sei „auf dem
neuesten Stand"**, und sollte ein manuelles Aktualisieren anbieten. Ebenso: Hämmere nicht auf
einen Sync-Endpunkt ein — der Server versucht es ohnehin schon.

Der Server holt die **gesamte** Historie eines Kontos — es gibt keine Aufbewahrungseinstellung,
die sich erweitern ließe. Was es gibt, ist ein **Nachladen**, das bei einem großen Postfach dauert:
Die neueste Mail kommt zuerst, der Rest folgt über spätere Läufe, alte Mail kann also
*vorübergehend* fehlen. Genau dafür meldet die Konto-Capability
`urn:plmail:params:jmap:sync` der Session `backfillPending`. Findet eine datierte Suche nichts und
ist dieses Flag gesetzt, lautet die ehrliche Meldung „ältere Mail trifft noch ein" — und nicht
„keine Ergebnisse", und niemals „erweitere das Sync-Fenster".

Konversationen werden derzeit über **RFC-Message-IDs** gebildet, nicht über Gmails eigene
`threadId`. Rechne mit gelegentlichen Abweichungen davon, was die Gmail-Weboberfläche
zusammenfasst.

---

## 4. Verhalten: was deine App tun muss

### Checkliste zur Funktionsgleichheit

Grob danach geordnet, wie sehr Nutzerinnen sie vermissen werden.

**Lesen**
- Vereinigter Posteingang über Konten hinweg (clientseitig zusammengeführt; siehe
  [§3](#die-session-finden)).
- Konversationen, die neueste ausgeklappt, ältere eingeklappt.
- Ungelesen / markiert / Anhang auf einen Blick.
- Volltextsuche mit der Operatorsyntax von oben.
- Anhänge und Inline-Bilder; die ursprüngliche (rohe) Nachricht auf Wunsch über den Blob
  `m-<id>`.

**Schreiben**
- Verfassen, antworten, allen antworten, weiterleiten. Formatierter Text.
- Autovervollständigung von Kontakten (serverseitig aus synchronisierter Mail geerntet, dazu jedes
  CardDAV-Adressbuch, das der Nutzer spiegelt; frag `Contact/autocomplete` unter
  `urn:plmail:params:jmap:contacts` — der Server reiht über das ganze Adressbuch und schlägt damit
  jeden lokalen Cache. Das Adressbuch des Betriebssystems bleibt eine sinnvolle *Ergänzung* für
  Menschen, denen der Nutzer noch nie geschrieben und die er in kein gespiegeltes Buch eingetragen
  hat).
- Senden aus jedem Konto **und jedem sendefähigen Alias** — zeig immer die Von-Auswahl.
- Automatisches Speichern von Entwürfen.
- Senden rückgängig machen (bei JMAP clientseitig; siehe oben).
- Terminiertes Senden, gesteuert vom Server statt von deinem eigenen Timer. Die Haltezeit steht im
  Envelope (`HOLDFOR` / `HOLDUNTIL`), und `EmailSubmission/get` meldet die Freigabezeit und
  `"pending"` zurück, solange die Nachricht gehalten wird — eine Liste „Terminiert" lässt sich
  also aus der Antwort des Servers selbst bauen. Hier stand früher das Gegenteil, weil eine
  gehaltene Submission mit `notFound` antwortete; siehe
  [Eine Submission zurücklesen](#eine-submission-zurücklesen).

**Ordnen**
- Verschieben nach — `Thread/set` `moveTo`, siehe [Verschieben](#verschieben-threadset-moveto).
- Label: anwenden, entfernen, anlegen, löschen. Verschachtelte Label gibt es im Datenmodell; die
  *Oberfläche* für verschachtelte Label steht noch auf der Server-Roadmap, flach mit Pfaden ist
  also in Ordnung.
- Archivieren = Posteingangs-Label entfernen. Papierkorb = `destroy`. Beides rückgängig zu machen.
- Zurückstellen — eine Konversation später zurückholen. Eine Eigenschaft **auf
  Konversationsebene** (`MessageThread.snoozedUntil`), offengelegt als `Thread/set`, einer
  plMail-Erweiterung, die sie, `isNew` und `moveTo` annimmt und sonst nichts. Sie läuft über
  denselben `ThreadSnoozeService` wie die Web-Oberfläche, ein aus einem Client gesetztes
  Zurückstellen bedeutet also dasselbe wie eines im Browser — genau darum geht es, und genau
  deshalb ist ein lokal geführtes Zurückstellen weiterhin die falsche Idee: Es widerspräche der
  Web-Oberfläche und ginge bei einer Neuinstallation kaputt. Dieser Abschnitt sagte früher, das
  Zurückstellen sei gar nicht offengelegt, und führte sich selbst als kanonischen Fall für
  „frag nach, bau nichts drumherum" an; jemand hat nachgefragt.
- Gelesen/ungelesen markieren, mit Stern versehen.

**Einstellungen**
- Erscheinungsbild — `Appearance/get` und `Appearance/set` liefern das gesamte Objekt, samt
  `fontFamily`, `fontScale`, `previewLines`, `unreadEmphasis`, `actionButtons`, `accountCorner`, `listAvatars`, `tabUnreadCount`,
  `darkReading`, den drei Dichten pro Oberfläche und den nur lesbaren `logoStyle`, `logoMotif` und `logoPaint`
  (siehe [§2](#2-aussehen-und-verhalten)). Bau das Token-System
  trotzdem; lies die Werte des Servers hinein, statt eigene Vorgaben zu erfinden. Die fünf
  Listen-Eigenschaften (`previewLines`, `unreadEmphasis`, `accountCorner`, `listAvatars`,
  `tabUnreadCount`) gehören seit #608 zur Web-Seite Einstellungen → Posteingang → Nachrichtenliste
  und werden hier für bestehende Clients unverändert ausgeliefert; die übrigen Zeilen-Optionen des
  Webs (Aufbau, Anhang-Chips, Platz der Labels und so weiter) sind nicht auf der Leitung.
  `previewLines` liest für die Inline-Vorschau des Webs 1, und die bereits gespeicherte Zahl zu
  schreiben lässt eine Inline-Vorschau in Ruhe.
- Kontoliste und -reihenfolge.
- Vorlagen — auflisten, bearbeiten und einfügen über `Template/*` und `TemplateFolder/*`; siehe
  [Vorlagen](#vorlagen). Füg über `Template/render` ein und frag vor dem Senden nach, solange eine
  Empfänger-Variable offen ist.
- Benachrichtigungseinstellungen.
- Die Verwaltung von App-Passwörtern gibt es heute nur im Web; verlinke dorthin, statt sie
  nachzubauen.

### Interaktionsregeln

- **Sei optimistisch, dann gleiche ab.** Änderungen an Stern, Gelesen-Status, Archiv und Label
  sollten in der Oberfläche sofort greifen und danach gegen den zurückgegebenen State abgeglichen
  werden. Der Server pflanzt ohnehin asynchron nach außen fort.
- **Jede destruktive Aktion ist rückgängig zu machen**, und das Rückgängig lebt für ein paar
  Sekunden in einem Toast am unteren Bildschirmrand. Papierkorb, Archivieren und Senden folgen in
  der Web-Oberfläche alle diesem Muster.
- **Eine Konversation zu lesen markiert sie als gelesen**, aber erst, nachdem sie tatsächlich
  angezeigt wurde — nicht beim Vorabladen.
- **Zurück heißt immer zurück.** Der mobile Wechsel Liste ⇄ Konversation ist ein echter
  Navigationsschritt.
- **Offline ist ein vollwertiger Zustand, kein Fehler.** Ein Heimserver ist öfter unerreichbar als
  einer in der Cloud. Zeig gecachte Mail, reihe Mutationen ein, sag klar, dass du offline bist,
  und versuch es erneut.
- **Polle nie aggressiv.** Keine Auffrischschleifen alle 5 Sekunden, kein offenes SSE im
  Hintergrund, kein erneutes Abfragen der ganzen Liste bei jedem Wechsel in den Vordergrund.

### Fehlerbehandlung

| Situation | Was du zeigst |
|---|---|
| 401 | „Dein App-Passwort wurde widerrufen oder ist ungültig" → erneute Anmeldung. Nicht stillschweigend wiederholen. |
| `unsupportedFilter` | Ein Fehler in deinem Query-Builder. Protokolliere ihn; zeig keine rohen JMAP-Fehler. |
| `tooLarge` beim Upload | Nenn die Grenze von 50 MB. |
| Server nicht erreichbar | „Dein Server ist nicht erreichbar" — mit dem Hostnamen. Die Leute hosten selbst; der Hostname ist für sie wirklich nützlich. |
| Leere Suchergebnisse | Hatte die Anfrage einen Datums- oder `before:`-Anteil und ist `backfillPending` gesetzt, sag, dass ältere Mail noch eintrifft. |
| Keine Konten verbunden | Verlinke tief in die Kontoeinrichtung der Web-Oberfläche; das Anlegen eines Kontos umfasst OAuth-Abläufe, die in einen Browser gehören. |

### Was du nicht tun solltest

- **Bau nicht gegen die HTML-/Turbo-Routen.** Sie werden sich ändern.
- **Verdrahte `apiUrl`, `uploadUrl`, `downloadUrl` oder `eventSourceUrl` nicht fest.** Lies sie
  jedes Mal aus dem Session-Objekt.
- **Zerleg `blobId` nicht.** Sie hat serverseitig einen Namensraum, und die Spezifikation
  verbietet es.
- **Nimm nicht ein einziges Konto an.** Niemals.
- **Halt keine SSE-Verbindung im Hintergrund.** Du legst damit jemandes Mailserver lahm.
- **Rendere Nachrichten-HTML nicht naiv auf dunklem Hintergrund** — wähl je Nachricht eine
  Strategie, und invertiere Bildmaterial zurück, wenn du invertierst (siehe
  [§2](#das-mail-sheet--wo-das-theme-endet-und-wie-es-endet)). Und rendere Blobs, die keine
  Bilder sind, nicht inline.
- **Erfinde keine Keywords** — alles jenseits von `$seen`, `$flagged`, `$draft`, `$answered` wird
  abgelehnt.
- **Implementiere kein endgültiges Löschen.** Es gibt es nicht, und es sollte es nicht geben.
- **Bau keine Umgehung für eine fehlende Serverfunktion, ohne vorher zu fragen.** Der Server wird
  aktiv weiterentwickelt, und ihn zu erweitern ist eine normale, verfügbare Option — siehe
  [§0](#0-lies-das-zuerst-der-server-wird-aktiv-weiterentwickelt). Eine Umgehung, die Serverlogik
  im Client dupliziert, ist schlimmer als eine einzeilige Anfrage.

---

## 5. Eine Entwicklungsumgebung aufsetzen

```bash
docker compose up --build
```

Vorher ist nichts auszufüllen — die Geheimnisse werden beim ersten Start erzeugt, und die eine
Einstellung ohne sinnvolle Voreinstellung (die Adresse, unter der plMail erreicht wird) wird im
Einrichtungsbildschirm abgefragt. Öffne die App, leg die erste Administratorin an, füge ein
Postfach hinzu.

Dann für deinen Client: **Einstellungen → App-Passwörter → eines anlegen**, und richte deinen
Client auf `https://localhost/.well-known/jmap`.

Nützlich während der Entwicklung:

```bash
docker compose exec php bin/console debug:router
```

```bash
docker compose exec php bin/console app:mail:sync
```

Ein Test-Stack mit eigenem Postgres (damit du nie echte Mail anfasst) steht über
`npm run test:env:up` bereit und wird unter `http://127.0.0.1:8001` ausgeliefert. Die vollständige
Referenz der Konsolenkommandos und die Testsuiten stehen in
[CONTRIBUTING.md](../CONTRIBUTING.md).

---

## 6. Kurzreferenz

**Endpunkte**

| Pfad | Methode | Zweck |
|---|---|---|
| `/.well-known/jmap`, `/jmap/session` | GET | Session finden |
| `/jmap/api` | POST | Alle Lese- und Schreibvorgänge |
| `/jmap/upload/{accountId}` | POST | Blob-Upload |
| `/jmap/download/{accountId}/{blobId}/{name}` | GET | Blob-Download |
| `/jmap/eventsource` | GET | SSE-Zustandsänderungen |

**Grenzwerte**

| Grenzwert | Wert |
|---|---|
| Uploadgröße | 50 MB |
| Gleichzeitige Uploads | 4 |
| Größe des Anfrageobjekts | 10 MB |
| Gleichzeitige Anfragen | 4 |
| Aufrufe je Anfrage | 32 |
| Objekte je `/get` | 500 |
| Objekte je `/set` | 500 |
| Limit von `Email/query` | 500 (harte Grenze) |
| Zeilen aus `/changes` | 256 je Aufruf |
| Lebensdauer einer SSE-Verbindung | 300 s |
| Schreibdrosselung für `lastUsedAt` beim App-Passwort | 300 s |

**Der Stack, zur Einordnung**

Symfony 8 / PHP 8.4 · PostgreSQL 18 · Doctrine ORM · Symfony Messenger (Doctrine-Transport) ·
Mercure (Live-Aktualisierungen der Web-Oberfläche) · FrankenPHP · AssetMapper + Tailwind v4 +
Hotwire Turbo/Stimulus · libsodium-verschlüsselte Anmeldedaten · AGPL-3.0 · `linux/amd64` und
`linux/arm64`.

**Punkte auf der Server-Roadmap, die Clients betreffen werden**

Die sind bereits geplant. Wenn dein Client einen davon früher braucht, sag es — Prioritäten sind
verhandelbar, und eine konkrete Client-Anforderung ist der beste Grund, etwas vorzuziehen.

- Den Umbau auf Label abschließen (Label als *das* Konzept für die Nutzerin; Mailbox vollständig
  zur IMAP-Sync-Infrastruktur herabgestuft).
- Konversationsbildung über Gmails eigene `threadId` statt über Message-IDs.
- Eingehender IMAP-Flag-Abgleich über den IDLE-Strom.
- Oberfläche für verschachtelte Label.
- Ein Endpunkt zur JWT-Ausgabe für eine eigene App.
