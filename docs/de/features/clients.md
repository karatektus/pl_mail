<!-- translated-from: features/clients.md sha1:e8d5596151e50b34344598ec23f529adca4f1696 -->

# Andere Clients

plMail spricht JMAP, eine Mail-App eines Drittanbieters kann also darüber lesen und senden,
ohne den Zugangsdaten deines Anbieters nahezukommen. Es ist außerdem eine Progressive Web App,
der Browser, den du ohnehin benutzt, kann sich also wie ein installierter Client verhalten und
dich über neue Mail benachrichtigen, während der Tab geschlossen ist.

## Die plMail-App für Android

Die native App gibt es bei [Google Play](https://play.google.com/store/apps/details?id=de.pluetzner.plmail)
als kostenpflichtige App im Vorabzugriff. Dieselbe App gibt es kostenlos bei den
[GitHub-Releases](https://github.com/karatektus/pl_mail_android/releases/latest), dort auch als
Build ganz ohne Google-Code (Push über UnifiedPush statt Firebase). Der Kauf bei Google Play ist im
Moment der wichtigste Weg, wie sich dieses Projekt trägt.

Zum Verbinden öffnest du **Einstellungen → App-Passwörter → Gerät koppeln** und scannst den QR-Code
mit der App. Dasselbe Panel verlinkt beide Downloads.

## Einen JMAP-Client verbinden

Zwei Dinge: ein App-Passwort und eine URL.

1. **Einstellungen → App-Passwörter → Erzeugen**, benannt nach der App, die du verbindest. Das
   Geheimnis wird einmal angezeigt und sieht aus wie `plmail_` gefolgt von 64 Hex-Zeichen.
2. Gib der App deine **E-Mail-Adresse** als Benutzernamen und das **App-Passwort** als
   Passwort.
3. Fragt sie nach einem Server oder einer JMAP-URL, gib ihr die Session-Adresse, die die
   Einstellungsseite für dich ausdruckt:

   ```
   https://your-domain/jmap/session
   ```

Gib ihr die **Session**-Adresse, nicht `/jmap/api`. Der API-Endpunkt nimmt nur POST an, ein
Client, den man darauf gerichtet hat, scheitert also an seinem ersten Request auf eine Weise,
die nach einem kaputten Server aussieht. Alles andere — die API-URL, die Upload- und
Download-URLs, die Event-Source-URL — wird aus dem Session-Objekt ermittelt, und genau so soll
ein JMAP-Client sie finden.

`https://your-domain/.well-known/jmap` antwortet dasselbe, für Clients, die dort nachsehen.

Zugangsdaten gehen über `Authorization`, entweder als Bearer-Token oder als HTTP Basic. Bei
Basic wird der Benutzername tatsächlich gegen den Besitzer des Tokens geprüft — eine falsche
Adresse wird abgelehnt, statt stillschweigend als Besitzer des Tokens zu arbeiten.

Die JMAP-Firewall ist zustandslos und hält keine Sitzung, und die
Zwei-Faktor-Authentifizierung gilt dort nicht. Genau dafür gibt es App-Passwörter: Eine
Mail-App hat keine Möglichkeit, einen sechsstelligen Code vorzuzeigen. Der Zugang wird entzogen,
indem du das App-Passwort widerrufst, und nicht von der Seite Sicherheit aus.

Ein App-Passwort gilt **für dich als Benutzer**. Ein einziges Zugangsdatum zählt jedes
Mail-Konto auf, das du verbunden hast, passend zum JMAP-Session-Objekt — deshalb zeigt ein
Client sie alle auf einmal.

### Beschränken, was ein App-Passwort darf

Dieselbe Seite trägt drei Schalter — **read**, **send** und **löschen und verschieben** — und ein
Zugangsdatum bekommt nur, was angehakt wurde. Alle drei sind standardmäßig erlaubt, was einem
App-Passwort vor diesen Schaltern entsprach; nichts ändert sich also, solange du nichts
abwählst.

Ein Recht, das das Zugangsdatum nicht hat, wird **pro Methodenaufruf** abgelehnt, mit einem
JMAP-`forbidden` direkt in der Antwort statt einer HTTP-403 — ein Client, der eine 403 bekommt,
hält die Sitzung oft für tot und versucht es nicht mehr, was aus einem beschränkten Zugang ein
kaputtes Konto macht. `Email/set` trägt drei Befugnisse in einem Aufruf und wird deshalb pro
Vorgang entschieden: einen Entwurf anzulegen braucht **send**, Schlüsselwörter oder Ordner zu
ändern braucht **read**, und zu löschen braucht **löschen**; ein Aufruf, der mehr verlangt als
das Zugangsdatum hat, wird ganz abgelehnt.

Ein Zugangsdatum ohne alle drei kann gar nichts. Das ist Absicht: ein Wert, den der Server nicht
kennt, wird verworfen statt als Vollzugriff gelesen, sodass der Fehler immer in die sichere
Richtung geht.

## Ein Gerät koppeln

**Einstellungen → App-Passwörter → Gerät koppeln** zeigt einen QR-Code, den eine plMail-App
scannen kann. Die App tauscht ihn gegen ein eigenes App-Passwort, das dann unter dem Namen in
der Liste auftaucht, den das Gerät angegeben hat — wer vier Telefone hat, weiß also, welches er
widerrufen muss.

Der Code funktioniert **einmal**, läuft nach **zwei Minuten** ab und trägt selbst keine
Zugangsdaten. Er wird aus deiner Sitzung heraus ausgestellt; der Tausch nicht, denn ein Gerät,
das sich bereits authentifizieren könnte, müsste sich nicht koppeln.

Der Code sagt der App auch, wo der Server zu finden ist. Das ist die öffentliche Adresse aus
**Administration → Öffentliche Adresse**, damit ein zu Hause gekoppeltes Telefon auch unterwegs
weiter funktioniert; ist keine hinterlegt, gilt die Adresse, unter der dein Browser gerade ist.

## Was ein Client erwarten darf

`Mailbox`, `Email`, `Thread`, `EmailSubmission`, `Identity` und `PushSubscription` sind
umgesetzt, dazu Such-Schnipsel und eine Kalendererweiterung von plMail selbst. Die vollständige,
aktuelle Liste — einschließlich dessen, was bewusst fehlt, wie die Id-Räume funktionieren und
welche vier Objektzuordnungen für Überraschungen sorgen — steht in **[Client
development](../CLIENT_DEVELOPMENT.md)**, der Referenz auf Protokollebene und dem, was zu lesen
ist, bevor man irgendetwas gegen diesen Server schreibt. Arbeite dafür nicht mit dieser Seite,
sondern mit jener.

Zwei Hinweise, die eher hierher gehören als dorthin:

- Der Server wird aktiv weiterentwickelt, und der Eröffnungsabschnitt des Client-Leitfadens
  sagt, was das für deine App bedeutet. Lies ihn zuerst — einschließlich seiner stehenden
  Einladung, nach einer Methode zu fragen, statt um ihr Fehlen herumzukonstruieren.
- Kalender werden unter dem URN des IETF-Entwurfs angekündigt, `urn:ietf:params:jmap:calendars`,
  in der Form des Entwurfs. „JMAP for Calendars“ ist noch kein Standard; ändert sich der Entwurf,
  ändern sich plMails Server und Apps mit.

## Die Web-App

plMail liefert ein Web-App-Manifest mit, jeder Browser, der das Installieren unterstützt, kann
es also auf einen Startbildschirm oder ins Dock legen. Es öffnet eigenständig, im Posteingang.

Auf iPhone und iPad ist das nicht optional, wenn du Benachrichtigungen willst: Safari bietet sie
erst an, wenn die App zum Home-Bildschirm hinzugefügt wurde. Öffne plMail in Safari, tippe auf
Teilen, dann auf **Zum Home-Bildschirm**, und aktiviere die Benachrichtigungen von dort aus.

Der Service Worker cacht bewusst **nichts**. Ein Mail-Client, der veraltete Mail aus dem Cache
zeigt, ist schlimmer als einer, der sagt, er sei offline, und Cache-Invalidierung in einer App
mit Anmeldung ist ein guter Weg, die Mail eines Kontos in die Sitzung eines anderen zu tragen.

## Browser-Benachrichtigungen

**Einstellungen → Benachrichtigungen** schaltet sie für das Gerät ein, an dem du gerade sitzt.
Jedes Gerät zählt für sich — der Schalter meint **Dieses Gerät** und sagt das auch.

Die Zustände, die er meldet:

| Zustand | Bedeutet |
|---|---|
| **An — dieses Gerät wird über neue E-Mails benachrichtigt.** | Registriert und bestätigt |
| **Warten auf die Bestätigung dieses Geräts…** | Der Bestätigungs-Handshake ist noch nicht zurück |
| **Aus — dieses Gerät wird nicht benachrichtigt.** | Nicht registriert |
| **In deinen Browser-Einstellungen blockiert.** | Erlaube Benachrichtigungen für diese Seite und versuche es erneut |
| **Dieser Browser kann keine Benachrichtigungen empfangen.** | Auf iPhone und iPad plMail zuerst zum Home-Bildschirm hinzufügen |
| **Push ist auf diesem Server nicht konfiguriert.** | Keine VAPID-Schlüssel — siehe unten |

Die Registrierung ist ein echter Handshake und keine bloße Behauptung. plMail schickt einen
Bestätigungscode an den Endpunkt, den der Browser genannt hat, der Service Worker schickt den
Code zurück, und erst dann gilt das Gerät als belieferbar. Ob erste oder dritte Partei — die
Zusage ist dieselbe, die ein fremder Client bekommt: Der Endpunkt erreicht nachweislich das
Gerät dieses Benutzers.

Sich aus demselben Browser erneut anzumelden ersetzt dessen Registrierung, statt tote Endpunkte
anzuhäufen — Browser rotieren die Endpunkt-URL, und plMail schlüsselt nach einer Id, die der
Browser behält.

**Worüber es benachrichtigt.** Ein hier registriertes Gerät erfährt, wenn neue Post eintrifft, die
unter einen deiner Benachrichtigungs-Schalter fällt (siehe unten), und sonst von nichts: nicht vom
Lesen, Markieren, Archivieren oder Verschieben, nicht von Spam, nicht von einem Entwurf oder einer
Kopie von etwas, das du gesendet hast, und nicht von Post, die importiert wird oder in einem Postfach
ankommt, dessen Import noch läuft. Die Benachrichtigung sagt „New mail“ oder, wenn du das möchtest
(siehe unten), wer geschrieben hat und den Betreff. Eine Nachricht, deren Ankunftszeit plMail aus
ihren Headern nicht ermitteln kann, wird nicht gemeldet.

Als neu gilt Post erst, nachdem deine [Filter](filters.md) gelaufen sind. Eine Nachricht, die ein
Filter als gelesen markiert oder in den Papierkorb oder Spam verschiebt, wird nicht gemeldet, und
eine, die er archiviert, nur für ein angehaktes Label (siehe unten). Ebenso wenig Post, die beim
Abruf durch plMail schon gelesen war — etwa kurz vorher auf dem Handy geöffnet.

**Was benachrichtigt.** **Einstellungen → Benachrichtigungen → Welche Mail benachrichtigt →
Benachrichtigen bei** hat ein Kästchen für jeden Tab des Posteingangs und eines für jedes deiner
Labels. Bis du wählst, ist nur **Allgemein** angehakt, wie in Gmail und in der Android-App. Post
benachrichtigt, wenn sie in einem angehakten Tab landet oder ein angehaktes Label trägt — auch wenn
ein Filter sie aus dem Posteingang genommen hat; „unter Arbeit ablegen und archivieren“ erreicht
dich also, wenn Arbeit angehakt ist. Führst du deinen Posteingang als eine Liste (ohne Tabs), gibt
es statt der Tabs ein einziges Kästchen **Posteingang**. Ist nichts angehakt, benachrichtigt keine
Post.

Die Wahl gehört dir, nicht einem Gerät: Sie gilt für jeden Browser, den du registriert hast, und für
die Android-App, die sie bei plMail abruft. Ein Browser erfährt nur von angehakter Post, weil plMail
auf dem Server entscheidet; die App bekommt jede Änderung (sie braucht sie, um synchron zu bleiben)
und entscheidet mit denselben Kästchen auf dem Handy. Post, die der Assistent noch einsortiert, wird
gemeldet, sobald sie in ihrem Tab liegt — ein paar Sekunden später und nur einmal.

**Absender und Betreff anzeigen** (standardmäßig aus) schreibt in die Benachrichtigung eines Browsers,
wer geschrieben hat, und den Betreff statt „New mail“, und ein Klick öffnet diese Unterhaltung. Post,
die zusammen ankam, etwa drei Nachrichten aus einem Abgleich, ist eine Benachrichtigung: „3 neue
Nachrichten“ und von wem. Ein Klick auf eine plMail-Benachrichtigung nutzt den plMail-Tab, den du
offen hast, wie bei Gmail, und öffnet nur dann einen neuen, wenn keiner offen ist. Die Worte reisen
nie mit dem Push. Der Push-Dienst erfährt nur, dass sich
etwas geändert hat, und der Browser fragt plMail über deine eigene Sitzung danach, wenn der Push
ankommt; ein Browser, der plMail in dem Moment nicht erreicht, sagt deshalb „New mail“. Die Worte
sind dann auch auf dem gesperrten Bildschirm zu sehen. Wie die Kästchen oben gilt das für alle deine
Browser.

**Nur bei ungelesener Mail benachrichtigen** (standardmäßig aus) begegnet einem Push, der sich nicht
zurückrufen lässt: Sind die Benachrichtigungen in mehreren Browsern an, meldet jeder „New mail“, auch
wenn du die Nachricht eine Minute später auf dem Handy gelesen oder gelöscht hast. Ein Browser mit
dieser Option wartet nach dem Push zwanzig Sekunden und fragt, ob die Post, um die es ging, oder
etwas, das danach kam, noch ungelesen ist. Wenn nicht, zeigt er nichts an und nimmt eine
Benachrichtigung zurück, die er für frühere Post gezeigt hatte. Ungelesene Post von vor dem Push
zählt nicht, ebenso wenig ungelesene Post in einem Tab oder Label, das du nicht angehakt hast.

**Das Symbol im Browser-Tab.** Eine eigene Karte auf derselben Seite, weil es kein Push ist: **Zahl
anzeigen** (standardmäßig aus) setzt eine Zahl in die rechte untere Ecke des Symbols von plMail im
Browser-Tab, schwarz mit dünnem weißem Rand, damit auch ein angehefteter Tab zeigt, ob Post wartet.
Über 99 steht dort 99+, bei null verschwindet sie. Sie bleibt aktuell, während der Tab im
Hintergrund liegt, und braucht keinen Push: Sie funktioniert auch mit ausgeschalteten
Benachrichtigungen. Wie die Kästchen oben gilt sie für alle deine Browser. Ist sie an, bestimmen
drei Einstellungen, was sie zählt:

- **Was gezählt wird:** *Neu* (Standard) zählt die Unterhaltungen vom letzten Tag, die dir noch
  keine Liste gezeigt hat, also die, die die Seitenleiste mit einem Punkt markiert; ein Blick in den
  Posteingang nimmt sie weg. *Ungelesen* zählt jede Unterhaltung im Posteingang, die du nicht gelesen
  hast.
- **Welcher Posteingang** (bei mehr als einer Kontogruppe): alle Gruppen zusammen (Standard) oder der
  Posteingang einer Gruppe. Ein Konto in zwei Gruppen zählt einmal.
- **Welche Arbeitsbereiche** (bei mehr als einem [Arbeitsbereich](workspaces.md)): *Alle* (Standard)
  zählt jedes Konto, egal welcher Arbeitsbereich zu sehen ist. *Dieser* zählt nur die Konten des
  Arbeitsbereichs auf dem Bildschirm, wie der Tab-Titel.

Zwei andere Arten von Push gehen an dieselben Geräte und sind nicht betroffen: eine Erinnerung aus
den [Kalender-Erinnerungen](calendar-alerts.md) und der Hinweis, den ein Administrator bekommt, wenn
eine neuere plMail-Version verfügbar ist. Apps, die sich über JMAP registrieren
(`PushSubscription/set`), und ein Android-Telefon über Firebase sind ebenfalls anders: Sie erfahren
von jeder Änderung, weil sie nachfragen, was sich bewegt hat, und selbst entscheiden, was sie
anzeigen.

**Registrierte Geräte** listet unter dem Schalter jedes Gerät des Kontos auf, nicht nur dieses:
die Handy-App, das Tablet, den anderen Laptop. Jede Zeile sagt, welchen Transportweg das Gerät
benutzt (Web Push oder Firebase), ob der Bestätigungs-Handshake abgeschlossen ist, und was beim
letzten Mal passiert ist, als etwas dorthin geschickt wurde — zugestellt, fehlgeschlagen oder noch
nichts gesendet. Der letzte Teil ist der nützliche, wenn ein Telefon verstummt: „Wir haben es
versucht und die Adresse ist tot" und „es wurde nie etwas geschickt" sind entgegengesetzte
Probleme und waren von außen bisher nicht zu unterscheiden.

Ein Gerät, dessen Adresse dauerhaft tot ist, wird automatisch entfernt und verschwindet aus der
Liste; die Benachrichtigungen auf diesem Gerät wieder einzuschalten registriert es erneut.

Jede Zeile hat außerdem ein **Entfernen**, und das ist das einzige Mittel gegen das umgekehrte
Problem: eine Registrierung, die genau wie vorgesehen funktioniert und trotzdem nicht existieren
sollte. Der übliche Fall ist ein alter App-Stand, der noch unter einer Geräte-ID registriert ist,
die niemand mehr benutzt — ein Telefon bekommt dann jede Benachrichtigung doppelt. An dieser
Registrierung schlägt nichts fehl, also räumt sie auch nichts von selbst weg.

Entfernen hält die Zustellungen an dieses Gerät ab der nächsten Benachrichtigung an. Auf dem Gerät
selbst wird dadurch nichts deinstalliert und nichts abgeschaltet — eine App, die weiterhin
Benachrichtigungen möchte, registriert sich beim nächsten Start erneut und taucht wieder in der
Liste auf. Was das Entfernen *nicht* mitnimmt, ist die Vorgeschichte: Das Zustellprotokoll hängt an
der Geräte-ID und nicht an der Registrierung, die Zeilen zu einem entfernten Gerät bleiben also im
Protokoll unter `/admin/push`, bis sie nach Alter weggeräumt werden.

Was die
Zeile nie sagt, ist, *was* gepusht wurde — festgehalten wird nur, ob es eine Zustandsänderung der
Mail oder eine Bestätigung war, nie etwas über die Mail selbst.

Eine Benachrichtigung über Mail trägt **keinen Mailinhalt**. Sie ist ein
JMAP-`StateChange`-Objekt, das sagt, dass sich etwas bewegt hat, und nichts darüber, was — die
App holt sich die Einzelheiten, sobald sie geöffnet wird. Kalender-Erinnerungen sind die
Ausnahme: Sie tragen ihren eigenen Text, denn eine Erinnerung, für die man die App öffnen muss,
um zu erfahren, worum es geht, ist keine Erinnerung. Diese Nutzlast ist Ende zu Ende unter dem
eigenen Schlüssel des Abonnements verschlüsselt, der Push-Dienst sieht also Geheimtext.

Hat der Server keine VAPID-Schlüssel, funktioniert hier nichts, und die Seite sagt das. Sie zu
erzeugen ist ein Befehl:

```
docker compose exec php php bin/console app:push:generate-vapid-keys
```

## Wo du weiterliest

- [Client development](../CLIENT_DEVELOPMENT.md) — die Protokollreferenz: Methoden, Filter,
  Id-Räume, Push, und das Verhalten, das von einem Client erwartet wird.
- [JMAP](../internals/jmap.md) — was umgesetzt ist, was bewusst nicht, und warum.
- [Sicherheit](security.md) — App-Passwörter, Widerruf, und was die
  Zwei-Faktor-Authentifizierung nicht abdeckt.
- [Konfigurationsreferenz](../install/configuration.md) — `APP_PUBLIC_URL` und die
  VAPID-Schlüssel.

## Fallstricke

**Einen Client auf `/jmap/api` statt auf `/jmap/session` zu richten scheitert auf verwirrende
Weise.** Der API-Endpunkt nimmt nur POST an. Die Einstellungsseite druckt die zu verwendende
Adresse aus; kopiere sie von dort.

**Die Zwei-Faktor-Authentifizierung schützt `/jmap` nicht, und sie kann es nicht.** Ein
App-Passwort zu widerrufen ist der einzige Weg, einem Client den Zugang zu entziehen.

**Ein App-Passwort erreicht jedes Konto, das du verbunden hast.** Es gilt für dich und nicht
für ein Postfach, ein Widerruf trennt die App also von allen auf einmal — und es gibt keine
Möglichkeit, einem Client nur ein Konto zu geben.

**Das Geheimnis wird einmal angezeigt, und eine zweite Gelegenheit gibt es nicht.** Nicht aus
einer Ansicht, nicht aus der Datenbank. Widerrufe es und erzeuge ein neues.

**Benachrichtigungen brauchen den Service Worker registriert, bevor du dich anmeldest, nicht
danach.** Der Bestätigungscode kommt als Push-Nachricht an, es muss also etwas da sein, das ihn
empfängt — deshalb ist die Reihenfolge festgelegt, und deshalb kann ein Abonnement in „warten
auf Bestätigung“ hängen bleiben, wenn der Worker nie hochkam.

**Ein Gerät, das nie bestätigt, bleibt unbelieferbar.** Der Zustand ist darüber ehrlich, statt
Erfolg zu behaupten, aber von allein wird nichts wiederholt; die Benachrichtigungen aus- und
wieder einzuschalten stößt den Handshake erneut an. In der Geräteliste steht es als **Nicht
bestätigt** mit einer Zustellung daneben — die Bestätigung wurde geschickt und das Gerät hat nie
geantwortet.

**„Noch nichts gesendet" neben einem bestätigten Gerät ist normal.** Push feuert nur, wenn sich
tatsächlich etwas ändert, ein ruhiges Postfach erzeugt also gar keine Zustellungen. Als Problem zu
lesen ist es nur neben einem unbestätigten Gerät, wo es heißt, dass der Handshake nicht einmal
losgeschickt wurde.

**Push-Benachrichtigungen brauchen eine öffentliche HTTPS-Adresse.** Ohne sie kann der
Push-Dienst des Browsers diesen Server nicht erreichen, was der Schalter lokal auch sagen mag.
