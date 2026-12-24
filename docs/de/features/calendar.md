<!-- translated-from: features/calendar.md sha1:009c997d8c5fbf2b97a7cace8f4b167bb2f8461e -->

# Kalender

plMail führt den Kalender neben der Mail statt in einer eigenen Anwendung, weil das meiste, was
auf einem Kalender landet, ohnehin zuerst als E-Mail ankommt. Diese Seite beschreibt den Kalender
selbst: die vier Ansichten, die zwei Gestalten, die er auf dem Bildschirm annimmt, und alles, was
der Termin-Editor kann. Einladungen und Termine, die aus Nachrichten gelesen wurden, stehen in
[Einladungen und Termine aus E-Mails](calendar-invitations.md), Erinnerungen in
[Erinnerungen](calendar-alerts.md), das Spiegeln fremder Kalender in
[Verbundene Kalender](calendar-sync.md).

![Der Kalender](../screenshots/calendar.png)

## Die zwei Gestalten

Der Kalender ist eine Funktion, die auf zwei Arten gezeichnet wird, und welche davon du bekommst,
hängt davon ab, von wo aus du ihn geöffnet hast, und nicht an einer Einstellung.

**Ein Bereich in deinem Arbeitsbereich.** Der Kalender ist einer der Bereiche, die du neben der
Mail anordnest — neben der Liste, darüber oder darunter, oder allein in voller Breite (siehe
[Arbeitsbereiche](workspaces.md)). Füg ihn über das **⋯**-Menü eines beliebigen Bereichs hinzu
(**Rechts teilen** oder **Darunter teilen**, dann **Kalender**) oder im Bearbeitungsmodus. Zieh die
Lücke neben ihm, um seine Größe zu ändern; jedes Gerät merkt sich seine eigenen Größen. Ein neues
Konto startet mit dem Kalender neben der Mail.

Wählst du im Bereich **7 Tage** oder **Monat**, wird er so breit, dass sieben Spalten hineinpassen,
und nimmt sich den Platz von den Bereichen daneben; einen Kalender, den du breiter gezogen hast,
lässt er so breit, und zurück auf **Tag** wird er nicht wieder schmaler.

Unter 1024 Pixeln Breite wechseln sich die Bereiche eines Arbeitsbereichs ab: Die Reiter darüber
schalten zwischen Mailliste, Kalender und den übrigen um.

**Als eigene Seite.** `/calendar` ersetzt die Mail-Ansicht vollständig. Das ist es, was ein Telefon
bekommt, und was jeder bekommt, der direkt dorthin navigiert oder einem Link folgt.

## Die vier Ansichten

Tag, 7 Tage, Monat und Agenda. Eine Ansicht ist Teil der URL — `/calendar/week/2026-08-05` — und
nicht etwas, das sich der Browser merkt. Damit ist jede Ansicht jedes Datums als Lesezeichen
brauchbar, die Zurück-Schaltfläche des Browsers tut das Naheliegende, und der Zeitraum dahinter
bleibt eine einzige indizierte Abfrage.

| Ansicht | Was sie abdeckt |
|---|---|
| **Tag** | Den einen Tag. |
| **7 Tage** | Die sieben Tage ab heute — oder ab dem Tag, zu dem du gesprungen bist. Heute steht vorn, denn die Tage dieser Woche, die schon vorbei sind, sind das Unnützeste, wofür man Spalten ausgeben kann. In der Adresse steht weiterhin `week`. |
| **Monat** | Sechs Wochen, beginnend am Montag der Woche, in die der Erste fällt — die Tage, die aus den Nachbarmonaten hereinragen, werden also gezeigt, wie ein Monatsraster das immer tut. |
| **Agenda** | Eine fortlaufende Liste der nächsten 30 Tage, die die leere Zeit zwischen den Einträgen überspringt. |

Die Werkzeugleiste über dem Raster trägt **Zurück**, **Heute** und **Weiter**, das Datum oder den
Zeitraum, den du gerade ansiehst, den Ansichtsumschalter und eine Schaltfläche **Neuer Termin**.
Zurück und Weiter springen in der Monatsansicht um einen Monat, in der 7-Tage-Ansicht um sieben Tage
und überall sonst um einen Tag — die Agenda eingeschlossen, denn sie ist eine fortlaufende Liste und
keine Seite.

**Auf einem schmalen Bildschirm rückt die Werkzeugleiste zusammen, statt zu scrollen.** Unter etwa
590 Pixeln zeigt der Ansichtsumschalter Symbole, und das Datum nimmt eine kurze Form an: der Monat
ohne Jahr, solange es dieses Jahr ist (**Oktober**), eine Woche als **20.–26. Okt.**, ein Tag als
**20. Okt.** Auf den schmalsten Telefonen wird **Heute** zum heutigen Datum in einem kleinen Kästchen.

Die volle Seite öffnet mit der Ansicht **7 Tage**. Der Kalenderbereich öffnet mit **Agenda** — er
ist meist nur ein Teil einer Zeile, und ein Monatsraster in einem schmalen Bereich besteht
überwiegend aus leeren Zellen. Die Fläche bietet trotzdem alle vier Ansichten an, als Symbole statt als Wörter, denn
die Fassung, die den Umschalter ganz weggelassen hatte, ließ die Fläche nichts als ihre Agenda
zeigen.

**In der Monatsansicht steht bei einem Eintrag der Titel zuerst**, auf bis zu zwei Zeilen, und
darunter, wann er ist und wo: **Quartalsplanung Q4**, dann **10:00–11:00 · Raum Elbe**. In einem
schmaleren Tag fallen das Ende und der Ort weg, und der Titel bekommt eine dritte Zeile in kleinerer
Schrift; lange Wörter werden in der Sprache getrennt, auf die plMail eingestellt ist. Eine Einladung,
die du noch nicht beantwortet hast, hat einen gestrichelten Balken, damit die offenen Einladungen
der Woche auf einen Blick zu sehen sind.

Eine Zelle zeichnet so viele Einträge ihres Tages, wie hineinpassen, und blendet
den letzten dort aus, wo der Platz endet — statt sie zu zählen. Früher stand dort **N weitere**, und
diese Zahl konnte nicht stimmen: Die Höhe einer Zelle ist die des Fensters geteilt durch sechs, und
ein Eintrag ist ein oder zwei Zeilen hoch, je nachdem, ob er eine Uhrzeit hat. Die Zahl war immer
eine Vermutung über eine Box, die niemand gemessen hatte. **Das Datum ist ein Link** — es öffnet
diesen Tag, und dort stehen die übrigen.

**Bleibt der Zeiger auf einem Tag stehen, klappt dieser ganze Tag heraus.** Die Zelle wird zu einer
kleinen Fläche, breit genug für die vollen Titel und lang genug für jeden Eintrag. Dabei verrutscht
nichts: Sie wächst nach rechts und nach unten, genau von dort, wo die Liste ohnehin stand, und der
Eintrag, den du angesehen hast, liegt weiterhin unter dem Zeiger. Auf einem Touchscreen, der keinen
Zeiger hat, der stehen bleiben könnte, **öffnet der erste Tipp auf einen Tag diesen Tag** und tut
sonst nichts; die Einträge darin öffnen sich beim nächsten Tipp.

**Wo eine Zelle zu schmal für Wörter ist, verzichtet sie darauf, und der Tag steht stattdessen
unter dem Monat.** Sieben Spalten eines Telefons sind je etwa fünfzig Pixel breit, und in dieser
Breite wird weder ein Titel noch eine Uhrzeit fertig. Dort wird ein Eintrag deshalb als Balken in der
Farbe seines Kalenders gezeichnet — wie viele, und aus welchen Kalendern, auf einen Blick —, und das
Raster wird kleiner, um darunter Platz für die Liste eines Tages zu machen, ausgeschrieben, wie die
Agenda schreibt. Sie beginnt mit heute; **ein Tipp auf einen beliebigen Tag, die Balken
eingeschlossen, listet stattdessen diesen Tag**. Die Liste hat ihr eigenes **+**, das einen neuen
Termin an diesem Tag öffnet, und **Neuer Termin** in der Werkzeugleiste legt ihn ebenfalls dort an.

Die Agenda fasst ihre Einträge unter einer Überschrift je Tag zusammen, die oben stehen bleibt,
solange die Termine dieses Tages auf dem Schirm sind. Beginn und Ende — oder **Ganztägig** — stehen
in einer eigenen Spalte links, damit die Titel in der Liste untereinander fluchten, statt dort
anzufangen, wo die Zeit gerade aufgehört hat.

### Das Zeitraster

Die Ansichten Tag und 7 Tage werden als Zeitraster gezeichnet: die Stunden links untereinander, und
jeder Termin dort, wo er tatsächlich beginnt, und so lang, wie er tatsächlich dauert. Termine, die
sich überschneiden, werden in Spuren gelegt, sodass drei gleichzeitige Dinge drei schmalere Blöcke
nebeneinander sind — und die Zahl der Spuren bleibt über eine ununterbrochene Kette von
Überschneidungen hinweg gleich, statt sich von Block zu Block zu ändern.

**Der Kalenderbereich zeichnet dasselbe Raster wie die Seite.** Früher behielt er stattdessen
eine ältere Spaltenliste, mit der Begründung, sieben platzierte Spalten bräuchten ungefähr eine
Bildschirmbreite — für einen schmalen Bereich richtig, und trotzdem nicht mehr der richtige Schluss,
denn seine Breite gehört dir: Zieh die Lücke daneben, so weit du magst, oder stell ihn über sein
**⋯**-Menü auf volle Breite. Eine Fläche, die lautlos einen *anderen* Kalender zeichnete,
war die schlechtere Antwort, denn wer sie eigens verbreiterte, um die Zeitachse zu sehen, bekam
trotzdem die Liste.

**Eine schmale Woche schiebt sich zur Seite, statt sich zu quetschen.** Sieben Spalten teilten sich
früher die Breite, die eben da war, sodass auf einem Telefon oder in einer schmalen Fläche jede davon
ungefähr fünfzig Pixel bekam und ein Block seine Farbe zeigte und sonst kaum etwas. Eine Spalte hat
jetzt eine Untergrenze: Unterhalb der Breite, in die sieben davon passen, schiebt sich das Raster
unter einer feststehenden Stundenleiste seitwärts, Tag für Tag, und vier Tage sind lesbar, wo vorher
keiner es war. **Tag** ist weiterhin einen Klick entfernt in der Werkzeugleiste und weiterhin eine
einzige Spalte in voller Breite — jetzt eine Wahl und nicht mehr der einzige Weg, eine schmale Woche
zu lesen.

**Ein Block schreibt seine Uhrzeit in eine Zeile und seinen Titel darunter**, mit der Farbe des
Kalenders als Balken an der linken Kante — eine schmale Spalte zeigt so einen ganzen Titel, wo
vorher vier Zeichen davon standen. Wo ein Titel trotzdem nicht fertig wird — das Ganztagsband über
dem Raster ist naturgemäß eine Zeile hoch —, wird er so breit, wie er zu sagen hatte, sobald du
darauf zeigst; über seine Nachbarn hinweg, und wieder zu, sobald du weiterziehst.

Monat und Agenda haben in keiner der beiden Gestalten eine Zeitachse. Eine Monatszelle ist ein paar
Quadratzentimeter groß und hat keinen Platz zu sagen, wo im Tag etwas liegt; und der ganze Wert einer
Agenda besteht darin, die leere Zeit zu überspringen — also genau das, was eine Rasterachse zeichnen
würde.

**Die rote Linie der aktuellen Zeit läuft mit der Uhr mit**, einmal pro Minute, und wenn sich das
Datum ändert, zeichnet sich die Ansicht neu — die Linie, die Tönung auf heute und der Kreis um das
heutige Datum im Monat wandern zum neuen Tag —, sodass ein Kalender, der neben der Mail offen bleibt,
stimmt.

**Das Raster wird auf deiner Uhr gezeichnet.** Die Stunden an der Seite, die Stelle, an der die
Linie der aktuellen Zeit sitzt, und die Zeit, die für einen neuen Termin vorgeschlagen wird, wenn du
auf leeren Raum doppelklickst, folgen alle der Zeitzone aus **Einstellungen → Allgemein → Sprache & Region**. Das ist
dieselbe Zone, gegen die jeder andere Zeitstempel in der App gelesen wird, und die der Uhr oben,
also sind sich beide immer einig. Jeder Termin steht zu dem Zeitpunkt da, zu dem er bei dir
tatsächlich stattfindet: Ein Termin um 15:00 in einem Tokioter Kalender liegt, in Berlin gelesen,
auf der Linie von 07:00. Änderst du deine Zeitzone, zieht der Kalender mit. Bis plMail 0.4.0 folgte
das Raster stattdessen der eigenen Zone deines Standardkalenders, und die war eine Kopie deiner Zone
vom Tag, an dem der Kalender angelegt wurde — nach einem Wechsel der Zeitzone waren sich Kalender und
Uhr deshalb uneinig ([#343](https://github.com/karatektus/pl_mail/issues/343)).

Drei Dinge über das Raster sind es wert, gewusst zu werden:

- **Das Ganztagsband ist immer da**, auch in einer Woche, in der nichts steht, damit das Raster beim
  Blättern nicht um eine Zeile springt. Es ist bewusst kein Ablageziel: einen zeitgebundenen Termin
  hineinzuziehen hieße „mach das ganztägig“, und das ist eine Änderung der Art und nicht der Zeit —
  und Arten werden im Editor geändert.
- **Es öffnet auf den Arbeitstag gescrollt** statt auf Mitternacht, was ein Scrollen kostet, um die
  Nacht zu erreichen, statt eines Scrollens, um alles zu erreichen.
- **Ein Doppelklick auf leere Fläche legt dort einen Termin an**, beginnend zur Viertelstunde unter
  dem Zeiger. Ein *einfacher* Klick tut das bewusst nicht, und genau deshalb ist es ein Doppelklick:
  Ein einfacher Klick auf den Hintergrund müsste bei jedem Loslassen vom Ende eines Ziehens
  unterschieden werden, und wenn das schiefgeht, öffnet sich jedes Mal ein Dialog, wenn du eine
  Besprechung verschoben hast. Jede Tagesüberschrift trägt weiterhin ihre eigene Schaltfläche **+**,
  die dasselbe für die Tastatur ist — einen Doppelklick hat eine Tastatur nicht.

Eine Sieben-Tage-Woche wird unterhalb von etwa 640 Pixeln eng — jede Spalte landet bei ungefähr
fünfzig Pixeln, und ein Block sagt seine Farbe und sonst wenig. Die Wege, die ein Telefon tatsächlich
in den Kalender nimmt, führen daran vorbei: die Fläche, die aus der Mail heraus öffnet, behält die
Agenda, und die Tagesansicht ist in der Werkzeugleiste einen Tipper entfernt und eine einzige Spalte
über die volle Breite.

## Einen Termin anlegen und bearbeiten

**Neuer Termin** in der Werkzeugleiste, das **+** an einer Tagesüberschrift und ein Klick auf einen
vorhandenen Termin öffnen alle denselben Editor. Er ist ein Dialog über der Seite, auf der du gerade
warst — der Kalenderseite oder einer Mail-Ansicht mit dem Kalenderbereich daneben — und
Speichern bringt dich dorthin zurück, statt dich in den Kalender zu ziehen. Auf einem Telefon füllt er
den ganzen Bildschirm, wie das Fenster zum Verfassen.

Ein **+** an einem Tag öffnet den Editor an diesem Tag zur nächsten vollen Stunde. Ein Tag, der schon
vorbei ist, behält sein Datum: Ein Termin, den du nachträglich einträgst, landet an dem Tag, an dem er
war, nicht an heute.

Die Felder sind **Titel**, **Beginn**, **Ende**, **Ganztägig**, **Kalender**, **Wiederholung**,
**Ort**, **Beschreibung** und **Erinnerungen**, dazu **Ändern**, sobald sich der Termin wiederholt.
Ein Termin, der mit leerem Titel gespeichert wird, heißt *Termin ohne Titel*, statt abgelehnt zu
werden. Ein Ende vor dem Beginn wird abgelehnt: *Diese Zeiten gehen nicht — das Ende muss nach dem
Beginn liegen.*

### Die eigene Farbe eines Termins

Ein Termin wird in der Farbe seines Kalenders gezeichnet, außer er hat eine eigene. Der Punkt am
Anfang des Felds **Titel** ist diese Farbe: Ein Klick darauf zeigt **Kalenderfarbe**, die Farben,
die du am meisten verwendest, unter **Oft verwendet** und zwanzig weitere unter **Alle Farben**. Die
Suche oben findet eine Farbe über ihren Namen, und ein eingetipptes `#ff8800` bietet stattdessen die
nächstgelegene benannte Farbe an, weil das Kalenderformat nur Namen speichern kann. **Oft verwendet**
wird aus deinen eigenen Terminen gezählt, auch aus denen, die du am Telefon eingefärbt hast.

Die Farbe gehört dem Termin, deshalb sehen Telefone und andere Kalender-Apps, die Terminfarben
anzeigen (DAVx5 unter Android, Nextcloud), über CalDAV dieselbe, und eine dort gesetzte Farbe
erscheint hier. Eine Farbe, die plMail nicht zeichnen kann, etwa ein Hex-Wert aus einer anderen App,
bleibt unverändert erhalten, und gezeichnet wird die Farbe des Kalenders. In einem Editor, der auf
einem einzelnen Vorkommen eines sich wiederholenden Termins geöffnet wurde, gilt die Farbe trotzdem
für die ganze Serie.

**Löschen** steht neben **Speichern** im selben Formular. Bei einem Termin, den plMail aus einer
Nachricht gelesen hat, gibt es zusätzlich **Kein Termin**, was etwas anderes ist als Löschen — siehe
[Einladungen und Termine aus E-Mails](calendar-invitations.md). **.ics herunterladen** nimmt den
Termin als Kalenderdatei mit.

### Sich wiederholende Termine

**Wiederholung** bietet *Wiederholt sich nicht*, *Täglich*, *Wöchentlich*, *Monatlich* und
*Jährlich* an. Kunstvollere Regeln — jeden zweiten Dienstag, nur werktags — schreibt plMail nicht,
aber es trägt sie getreu mit, wenn sie von irgendwo kommen, wo man sie schreiben kann: aus einer
Einladung, aus einer importierten `.ics` oder aus einem verbundenen Kalender. Wird ein solcher Termin
im Editor gespeichert, ohne dass das Auswahlfeld angefasst wurde, plättet das die Regel nicht.

Ein Serientermin wird einmal gespeichert, als Regel, und die einzelnen Termininstanzen werden daraus
gezogen. Sie werden in ein begrenztes Fenster um heute herum geschrieben — ein Jahr zurück und zwei
Jahre voraus — mit einer harten Obergrenze von 1000 Termininstanzen je Termin, damit eine Regel, die
„jede Sekunde, für immer“ sagt, endlich statt tödlich ist. Die Ausrechnung geschieht in der Zeitzone
des Termins, ein Standup um 09:00 Berliner Zeit liegt also im November wie im Juli um 09:00 Berliner
Zeit.

### Diese Termininstanz, oder alle

Wenn du den Editor aus einer Termininstanz eines Serientermins heraus öffnest, wird er *auf dieser
Termininstanz* geöffnet: Die gezeigten Zeiten sind die, die diese Instanz tatsächlich hat,
einschließlich jeder Verschiebung, die sie schon hinter sich hat. **Ändern** bietet dann zwei
Antworten an.

**Diesen Termin** ändert nur die geöffnete Termininstanz. Der Serie und jeder anderen Instanz
geschieht nichts — die Änderung wird als Korrektur gegen die Serie abgelegt, geschlüsselt danach, wo
die Regel diese Instanz ursprünglich hingelegt hat, sodass ein zweites Bearbeiten derselben Instanz
die Korrektur aktualisiert, statt eine zweite danebenzustellen.

**Alle Termine** ändert die Serie. Das ist die Antwort, die überrascht, deshalb lohnt es sich zu
sagen, was sie mit den Zeiten tut: Weil der Editor die Zeiten *dieser Termininstanz* zeigte, werden
die Felder als die Änderung gelesen, die du an dieser Instanz vorgenommen hast, und dieselbe
Verschiebung und dieselbe neue Dauer werden auf die Serie angewendet. Eine wöchentliche Besprechung
aus ihrer fünften Instanz heraus umzubenennen, benennt also die Serie um und lässt sie dort
beginnen, wo sie immer begann; diese fünfte Instanz um eine halbe Stunde nach hinten zu schieben und
**Alle Termine** zu wählen, schiebt jede Instanz um eine halbe Stunde nach hinten. Die Alternative —
die Felder als die neuen absoluten Zeiten der Serie zu lesen — zöge die ganze Serie auf den Tag, den
du zufällig gerade ansiehst.

Aus der Art, wie eine Änderung an einer einzelnen Instanz gespeichert wird, folgen zwei Grenzen:

- **Erinnerungen gehören zum ganzen Termin.** Der Editor sagt das an genau der Stelle, an der du
  sonst erwarten würdest, dass die Auswahl für den Geltungsbereich greift: Ein Speichern mit
  *Diesen Termin* schreibt die Zeiten und den Titel für diese Termininstanz und lässt die
  Erinnerungen genau so, wie sie an der Serie waren.
- **Eine einzelne Termininstanz lässt sich nicht in einen Kalender legen, in dem sie nicht steht.**
  Einen neuen Kalender unter *Diesen Termin* anzuhaken, wird ganz abgelehnt, mit *Ein einzelner
  Termin lässt sich nicht allein in einen Kalender legen. Wähle „Alle Termine“, um diesen Termin in
  einen weiteren Kalender zu legen.* Es gibt keine Zeile, die eine einzelne Termininstanz anlegen
  könnte, das Erfüllen des Wunsches hieße also, aus den Zeiten dieser einen Instanz eine Serie zu
  erfinden.

Löschen funktioniert genauso. **Alle Termine** entfernt die Serie; **Diesen Termin** nimmt eine
Termininstanz heraus und lässt die Serie und jede andere Instanz unberührt.

## An einer Online-Besprechung teilnehmen

Ein Termin mit einem Videoanruf zeigt in seinen Details eine Karte **Online-Besprechung** mit einem
**Beitreten**-Knopf für den Dienst, den er nutzt (Teams, Zoom, Google Meet, Webex, GoTo Meeting,
Jitsi oder Nextcloud Talk). Derselbe Knopf steht am Ende der Zeile des Termins unter *Demnächst*, für
die Minuten vor einem Anruf.

Einladungen aus Teams, Google Kalender, Zoom, Webex und GoTo Meeting hängen einen Textblock an die
Beschreibung: den Link, eine Besprechungs-ID und einen Kenncode, Einwahlnummern und Hilfelinks.
plMail nimmt diesen Block aus der Beschreibung und zeigt seinen Inhalt stattdessen auf der Karte: die
**Besprechungs-ID** und den **Kenncode** mit je einem Kopierknopf, bis zu vier Telefonnummern (ein
Tipp darauf wählt sich auf dem Telefon direkt in den Anruf ein, samt Konferenz-ID) und die Hilfelinks
des Dienstes. Was der Organisator über den Block geschrieben hat, bleibt die Beschreibung. Der Block
selbst steht weiterhin Wort für Wort unter **Ganzer Einladungstext**, damit eine Zeile, die plMail
nicht verstanden hat, nie verloren geht. Er wird an seiner Form und am Namen des Dienstes erkannt,
nicht an seinem Wortlaut, deshalb funktioniert eine Einladung in jeder Sprache.

Am Termin selbst ändert das nichts: Die Beschreibung wird genau so gespeichert und synchronisiert,
wie sie ankam, und nur anders angezeigt. Aus Google Kalender synchronisierte Termine tragen ihren
Meet-Link und ihre Telefonnummern in eigenen Feldern, die plMail ebenfalls liest; ein Termin, der vor
dieser Version synchronisiert wurde, bekommt sie, sobald Google das nächste Mal eine Änderung an ihm
meldet.

## Ziehen und in der Länge ändern

Auf dem Zeitraster lässt sich ein Terminblock auf eine andere Zeit oder einen anderen Tag ziehen und
an seiner Unterkante in der Länge ändern. Änderungen rasten auf fünfzehn Minuten ein. Während des
Ziehens wird nichts geschrieben — die Vorschau wird im Browser gezeichnet und wieder verworfen, und
die Änderung wird beim Loslassen als ganz gewöhnliches Formular abgeschickt, sodass das Raster, das
du danach ansiehst, das vom Server gezeichnete ist. Eine fehlgeschlagene Anfrage kann keinen Block
dort stehen lassen, wo die Datenbank ihm widerspricht.

Die Tastatur leistet dasselbe: Setz den Fokus auf einen Block, halte dann **Alt** und verschieb ihn
mit den Pfeiltasten, **Alt+Umschalt** ändert seine Dauer, **Enter** speichert und **Escape** nimmt es
zurück. Jede Änderung wird angesagt, ein Screenreader hört also, wohin der Block gewandert ist.

Ein Serientermin stellt vor dem Abschicken in einem Dialog dieselbe Frage nach dieser einen Instanz
oder allen, die ein Ziehen sonst stillschweigend beantworten würde. Ein Termin in einem Kalender, der
keine Änderungen annimmt, lässt sich gar nicht erst ziehen und sagt das auch.

## Ein Termin in mehreren Kalendern

Der Bereich **Kalender** im Editor ist ein Ankreuzfeld je Kalender, in den ein Termin kommen kann,
angehakt überall dort, wo diese Besprechung schon steht. Die Liste führt nicht nur die auf, in denen
die Besprechung steht, sagt also zweierlei auf einmal:

- **Hak einen Kalender an, in dem er nicht steht**, und beim Speichern wird dort eine Kopie
  angelegt.
- **Nimm den Haken bei einem weg, in dem er steht**, und diese Kopie bleibt unangetastet — sie wird
  nicht gelöscht. Der Editor schreibt es aus: *„nimm den Haken weg, um diese Kopie unverändert zu
  lassen — sie unterscheidet sich dann von den anderen und erscheint als eigener Eintrag.“*

Das Zweite ist die Falle, und der Grund dahinter ist es wert, verstanden zu werden. Jede Kopie einer
Besprechung trägt dieselbe UID, weil eine UID die Besprechung bezeichnet und nicht die Zeile: Genau
das lässt eine Aktualisierung der Organisation, eine erneut importierte `.ics` und die eigene Kopie
eines Anbieters jede Kopie der Besprechung finden. Der Kalender fasst Kopien nur so lange zu einem
einzigen Eintrag zusammen, *wie sie sich einig sind* über die fünf Dinge, die man daran sehen kann:
Beginn, Ende, Titel, Ganztägigkeit und ob abgesagt wurde. Lässt du eine Kopie zur alten Zeit zurück,
ist sie sich nicht mehr einig, löst sich also heraus und wird als eigener Eintrag an ihrem eigenen
Tag gezeichnet. Das ist Absicht: Ein zusammengefasster Eintrag, der stillschweigend einen Sieger
kürte, versteckte eine echte Uneinigkeit hinter einem aufgeräumteren Bildschirm.

Ein zusammengefasster Eintrag zeigt die Farben aller Kalender, die er abdeckt, und sagt *In Arbeit,
Privat* in seiner Kurzinfo. Ein Klick darauf öffnet einen Editor, in dem diese Kalender bereits
angehakt sind.

Ein Kalender, der keine Änderungen annimmt — die Spiegelung eines veröffentlichten Feeds oder ein
geteilter Kalender, den du nur lesen darfst — steht in der Liste, wenn die Besprechung darin ist,
und sonst, sobald **Ausgeblendete Kalender anzeigen** angehakt ist. Er ist mit *Dieser Kalender
nimmt keine Änderungen an* gekennzeichnet und lässt sich nicht anhaken. Alle Haken wegzunehmen, wird
abgelehnt: *Nichts ausgewählt, also nichts geändert. Wähle mindestens einen Kalender.*

**Löschen liest dieselben Haken.** Die Kopien in angehakten Kalendern gehen, und der Rest bleibt
genau, wo er ist, die schreibgeschützten eingeschlossen. Ein angehakter Kalender, in dem die
Besprechung nie stand, hat nichts zu löschen und wird schlicht übersprungen.

Ein zusammengefasster Termin, der gezogen wird, hat keine Ankreuzfelder anzubieten und bedeutet
deshalb das, was der Editor voreingestellt meint: Jede beschreibbare Kopie zieht mit.

## Kalender verwalten

Unter **Einstellungen → Kalender** werden Kalender angelegt, umbenannt, umgefärbt, mit einer Zeitzone
versehen, aus den Ansichten ausgeblendet und zu dem ernannt, in dem neue Termine landen. Die Zeitzone
eines Kalenders ist die, in der ein neuer Termin darin angelegt wird; wo Termine angezeigt werden,
ändert sie nicht, das ist immer deine eigene Uhr. Sie steht zuerst auf **plMail folgen**, also auf
deiner eigenen Zeitzone, wie sie gerade ist, und die Liste schreibt bei so einem Kalender *Folgt
plMail*. Wähl stattdessen eine Zone für einen Kalender, der woanders hingehört, etwa einen für ein
Büro in einem anderen Land: Ein Zeitfenster, auf das du doppelklickst, öffnet sich dann zum selben
Zeitpunkt, geschrieben in dieser Zone. Ein Kalender, den du von Google oder einem CalDAV-Server
abonnierst, behält die Zone, die das entfernte Konto für ihn führt.

plMail legt zwei Arten von Kalender für dich an: einen Standardkalender je Benutzer und einen je
E-Mail-Konto, in den die Termine einsortiert werden, die in der Mail dieses Kontos gefunden wurden.
Keiner von beiden lässt sich löschen — ein Löschen hieße nur, dass er wieder angelegt wird, und die
Termine wären inzwischen weg. Kalender, die du selbst angelegt hast, und Spiegelungen entfernter
Kalender lassen sich löschen; das Löschen nimmt jeden Termin darin mit.

Einen Kalender auszublenden, blendet ihn überall aus: Die Ansichten und die Liste *Demnächst* lesen
nur sichtbare Kalender, und auch der **Editor** lässt ihn aus seiner Liste weg. **Ausgeblendete
Kalender anzeigen** unter dieser Liste holt die ausgeblendeten dazu, mit einem durchgestrichenen
Auge, zusammen mit den schreibgeschützten, die sich nicht ankreuzen lassen. Das ändert nur die Liste,
die du gerade siehst: Der Kalender bleibt ausgeblendet, und der nächste Termin öffnet sich wieder mit
der kurzen Liste. Ein Kalender, in dem die Besprechung schon steht, wird immer aufgeführt, ob
ausgeblendet oder nicht; der Editor verschweigt also nie, wo sie steht. Ein Speichern, das irgendwo
landet, wo du es nicht sehen kannst, sagt das und nennt den Kalender.

### Nur synchronisierte Kalender

Sollen alle Termine auf deinem Server oder bei deinem Anbieter liegen, schalte unten unter
**Einstellungen → Kalender** **Nur in synchronisierte Kalender speichern** ein. Neue Termine kommen
dann nur in Kalender, die synchronisiert werden: plMails eigene Kalender fehlen im Editor und in der
Kalenderauswahl für Importe und Buchungsseiten, und auch was von anderswo kommt (in E-Mails gefundene
Termine, die Apps, ein CalDAV-Client), wird dort abgelehnt. Ohne dein Zutun ist es aus.

- Du brauchst zuerst einen synchronisierten Kalender, der Änderungen annimmt. Gibt es keinen, sagt
  der Abschnitt, was du verbinden kannst.
- Wird dein Standardkalender nicht synchronisiert, wirst du gefragt, welcher synchronisierte an seine
  Stelle tritt. plMail sucht keinen für dich aus.
- Eine Buchungsseite, die Termine in einen lokalen Kalender legt, muss zuerst auf einen
  synchronisierten umgestellt werden.
- Termine in lokalen Kalendern bleiben dort. Du kannst sie weiter öffnen, ändern, löschen und
  exportieren, und der Abschnitt sagt, wie viele es sind.

Wird der synchronisierte Standardkalender später getrennt, springt kein lokaler ein. Der Abschnitt
und der Editor bitten dich, einen anderen zu wählen oder zu verbinden; bis dahin werden in E-Mails
gefundene Termine nicht eingetragen. Der Kalender eines geteilten Postfachs folgt der Einstellung
seines Eigentümers.

## Kalender geteilter Postfächer

Die Kalender eines geteilten Postfachs werden mit ihm geteilt: der Kalender, den plMail für das
Postfach angelegt hat, und jeder andere, den sein Eigentümer an diesem Konto führt. Sie folgen
deinem Zugriff auf das Postfach (siehe [Geteilte Postfächer](mail.md#geteilte-postfächer)):

| Zugriff | Was du tun kannst |
|---|---|
| Mail: **Lesen** | Seine Termine in jeder Ansicht sehen, nur lesend: ein Schloss an jedem, kein Ziehen, kein **Bearbeiten**. |
| Mail: **Organisieren** | Außerdem Termine darauf anlegen, bearbeiten, verschieben und löschen. |

Sie stehen getrennt von deinen eigenen unter **Aus geteilten Postfächern** in
**Einstellungen → Kalender**, jeweils mit dem Namen des Postfachs und einem Schloss, wo du nur
schauen darfst. Einen davon dort ein- oder auszublenden gilt nur für dich: Für den Eigentümer und
alle anderen ändert sich nichts. Umbenennen, Umfärben und Löschen, Freigabelinks und Buchungsseiten
bleiben beim Eigentümer.

**Demnächst** lässt sie weg, bis du es anders willst, damit ein voller Team-Kalender deine eigenen
Termine nicht verdeckt. Um einen hereinzulassen, drück in **Einstellungen → Kalender** den Knopf mit
dem Kalender-Häkchen daneben; noch einmal gedrückt nimmt ihn wieder heraus. Wie das Ein- und
Ausblenden gilt das nur für dich, und ein ausgeblendeter Kalender bleibt auch aus Demnächst draußen.
Seine Einträge dort tragen den Namen des Postfachs und ein Schloss, wo du nur schauen darfst.

Ein Termin, den du auf den Kalender eines geteilten Postfachs legst, gehört wie jeder andere darauf
dem Postfach. Er wird also dort synchronisiert, wo das Postfach synchronisiert wird, und bleibt,
wenn dein Zugriff endet. Er kommt nur auf diesen Kalender: Der Editor lehnt es ab, ihn zusätzlich
auf einen deiner eigenen Kalender zu legen, weil sich die beiden Kopien nicht gleich halten ließen.
Eine Besprechung, die auf dem Kalender des Postfachs und auf deinem eigenen steht, erscheint als
zwei Einträge.

Über CalDAV sieht dein Telefon sie auch, in deinem eigenen Kalender-Home neben deinen Kalendern.
Mit **Lesen** sind sie dort schreibgeschützt, und eine Änderung vom Telefon wird abgelehnt.

Schaltest du die Team-Funktionen aus, verschwinden sie mit dem Postfach. Ihre Termine bleiben
unberührt.

## Fallstricke

**Den Haken bei einem Kalender wegzunehmen, entfernt den Termin nicht daraus.** Es heißt „lass diese
Kopie in Ruhe“. Die Kopie bleibt, wo sie ist, ist sich mit den geänderten nicht mehr einig und
erscheint von da an als eigener Eintrag. Um eine Besprechung aus einem Kalender zu nehmen, hak diesen
Kalender an und drück **Löschen** — das Löschen wirkt auf genau die angehakten.

**Ein Termin, der auf einem ausgeblendeten Kalender gespeichert wird, taucht in keiner Ansicht
auf.** Der Editor bietet ausgeblendete Kalender an, sobald **Ausgeblendete Kalender anzeigen**
angehakt ist; die Tages-, Wochen-, Monats- und Agendaansicht tun es nie. Das Speichern gelingt also,
der Eintrag existiert, und die Besprechung ist nirgends zu finden, bis der Kalender unter
**Einstellungen → Kalender** wieder sichtbar gemacht wird. plMail bestätigt jedes Speichern und nennt
den Kalender, wenn es einer ist, den du nicht sehen kannst, aber diese Bestätigung ist das Einzige,
was es dir sagen wird.

**Eine Kopie eines Termins aus der Mail ist immer noch ein Termin aus der Mail.** Eine Besprechung
auf einen zweiten Kalender zu legen, schneidet keine der beiden Kopien von der Buchung ab, aus der
sie gelesen wurde: Eine spätere Nachricht, die die Besprechung verlegt, verschiebt beide. Wann eine
Änderung, die du selbst machst, das *sehr wohl* beendet, steht unter
[Einladungen und Termine aus der Mail](calendar-invitations.md).

**„Alle Termine“ wendet deine Änderung als Verschiebung an, nicht als absolute Zeit.** Öffnest du die
fünfte Termininstanz einer wöchentlichen Besprechung, änderst den Beginn auf Donnerstag 14:00 und
wählst **Alle Termine**, wandert die gesamte Serie um diese Differenz. Wenn du nur diese eine Woche
meintest, wähl **Diesen Termin**.

**Eine Kopie, die in einem zweiten Kalender angelegt wird, beginnt als die schlichte Serie.** Sie
bekommt keine Teilnehmenden — eine Teilnehmerliste zu einem Anbieter zu schieben, ist die Art, wie
der Anbieter beschließt, die Einladung erneut an alle darin zu senden — und keine der Verschiebungen
einzelner Termininstanzen, die das Original bereits angesammelt hatte. Diese Instanzen bleiben, wo
sie im Original sind, und werden als eigene Einträge gezeichnet, bis du sie in beiden Kopien
verschiebst.

**Der Editor öffnet nie innerhalb der Fläche.** Er wird stattdessen am oberen Rand der Seite
gezeichnet, weil sowohl die Kalender- als auch die Mail-Fläche einen Hintergrundfilter tragen, der
alles beschneidet, was innerhalb von ihnen positioniert wird. Das ist unsichtbar, solange es
funktioniert, und vollständig kaputt, sobald nicht.

**Erinnerungen fallen nicht unter die Auswahl des Geltungsbereichs.** Eine Erinnerung, die bei
ausgewähltem *Diesen Termin* gesetzt wird, gilt für die ganze Serie, und es gibt keine Möglichkeit,
einer einzelnen Termininstanz eine eigene Erinnerung zu geben.

**Eine Termininstanz jenseits des ausgeschriebenen Fensters gibt es noch nicht.** Termininstanzen
werden ein Jahr zurück und zwei Jahre voraus ab dem letzten Speichern des Termins geschrieben. Einem
Serientermin, der lange nicht angefasst wurde, können am fernen Ende deshalb die gezeichneten
Instanzen ausgehen; ein erneutes Speichern schreibt sie von heute an neu.

---

**Verwandt:** [Einladungen und Termine aus E-Mails](calendar-invitations.md) ·
[Erinnerungen](calendar-alerts.md) · [Verbundene Kalender](calendar-sync.md) ·
[Teilen und Buchen](calendar-sharing.md)

**Wie es funktioniert:** [Das Kalendermodell](../internals/calendar-model.md) —
das JSCalendar-Objekt hinter einem Termin, wie Termininstanzen ausgeschrieben werden und wie
Abweichungen gespeichert sind.
