<!-- translated-from: features/accounts.md sha1:1df8d054482afe2d9ce05955b489c1c2e8794bb7 -->

# Konten und Aliase

Ein plMail-Konto ist ein Postfach, das du anderswo hast — auf einem IMAP-, POP3- oder JMAP-Server,
bei Gmail oder bei Outlook —, an dem plMail sich anmeldet und das es synchronisiert. Du kannst
so viele verbinden, wie du magst; sie synchronisieren unabhängig voneinander und lesen sich als
ein einziger Posteingang.

Alles auf dieser Seite liegt unter **Einstellungen → E-Mail-Konten**, sofern nicht anders
angegeben.

![Einstellungen](../screenshots/settings.png)

## Ein IMAP-Postfach hinzufügen

**Einstellungen → E-Mail-Konten → Konto hinzufügen**, auf dem Reiter **IMAP / SMTP**. Trage
Adresse und Passwort ein. Die Auswahl **Anbieter** trägt die Einstellungen einer langen Liste
gängiger Anbieter und wird gegen die Domain abgeglichen, die du getippt hast — für die meisten
Postfächer füllen sich Server, Port und Verschlüsselung also von selbst; einige Einträge tragen
zusätzlich einen Hinweis auf etwas, das der Anbieter verlangt, etwa dass IMAP erst in dessen
Weboberfläche eingeschaltet werden muss. Steht deiner nicht auf der Liste, nimm die IMAP- und
SMTP-Daten aus der Dokumentation deines Anbieters.

Ein leeres Formular startet eingehend mit Port 993 und SSL und ausgehend mit Port 587 und
STARTTLS, und das ist es, was nahezu jeder Anbieter erwartet.

**Labels** fragt, wo die Labels liegen, die du der Mail dieses Kontos gibst: **Nur in plMail**,
die Voreinstellung, oder **Auch auf dem Server**, als IMAP-Schlüsselwörter, damit andere
Mailprogramme sie auch zeigen. Siehe [Labels als Schlüsselwörter](#labels-als-schlüsselwörter);
der Schalter liegt für später in den Ordnern des Kontos.

**Verbindung testen** prüft IMAP und SMTP getrennt und meldet beides. Das Speichern hängt nicht
daran, aber ein Konto, das sauber abgelegt wird und sich nicht anmelden kann, ist genau der
Fehler, den man lieber jetzt als bei der ersten Synchronisierung findet — deshalb läuft die
Prüfung beim Speichern noch einmal, und ihr Ergebnis bleibt am Konto vermerkt.

Die erste Synchronisierung startet sofort, und die vorhandene Mail des Kontos wird danach
hereingeholt, die neueste zuerst: das Jüngste aus dem Posteingang binnen etwa einer Minute, dann
der Rest des Posteingangs, dann Gesendet, Entwürfe und deine eigenen Ordner, das Archiv und
zuletzt Spam und Papierkorb. Mail, die währenddessen ankommt, wird davon nicht aufgehalten. Neben
dem Suchfeld steht **Import läuft**, solange ein Konto importiert — ein Klick darauf zeigt den
Stand je Konto und den Ordner, an dem es gerade ist; bewegt sich eine Weile nichts, steht dort
**Wartet darauf, weiterzumachen**, und ein Konto, das nicht erreichbar ist, erscheint unter
**Zustand der Konten**.

Danach hält plMail eine IMAP-IDLE-Verbindung zu
jedem Postfach und synchronisiert in dem Moment, in dem sich etwas ändert, mit einem geplanten
Durchlauf alle fünfzehn Minuten dahinter.

Siehe [IMAP und SMTP](../providers/imap-smtp.md) für die Einstellungen, über die sich die
Server uneinig sind.

### Ein Konto, das nur sendet oder nur empfängt

Die Überschriften **Eingehend** und **Ausgehend** tragen je einen Schalter, **E-Mail empfangen** und
**E-Mail senden**, beide an. Schaltest du einen aus, klappen seine Felder weg, und sein Server wird
nicht mehr gebraucht. Mindestens einer bleibt an.

- **E-Mail empfangen** aus ist für ein Konto, das nur sendet, etwa ein SMTP-Relay wie SMTP2go, das
  kein Postfach zum Lesen hat. plMail versucht nie, es zu synchronisieren, bietet es unter **Von**
  an und behält, was du darüber sendest, in plMail unter Gesendet, weil es keinen Serverordner für
  eine Kopie gibt.
- **E-Mail senden** aus ist für ein Konto, das nur empfängt. Es synchronisiert wie gewohnt und wird
  unter **Von** nicht angeboten.

Dieselben zwei Schalter stehen auch unter **Konto bearbeiten**, so kannst du jede Hälfte später mit
ihrem Server einschalten; siehe [E-Mail, Kalender und Kontakte](#e-mail-kalender-und-kontakte).

## Ein POP3-Postfach hinzufügen

Manche Anbieter bieten POP3 und SMTP an, aber gar kein IMAP. Für diese wählst du im selben
Formular unter **Protokoll für eingehende Mail** die Option **POP3**; der Port für eingehende Mail
startet dann bei 995, also POP3 über SSL. Wählst du einen Eintrag aus der Liste **Anbieter**,
trägt plMail dessen POP3-Server ein, wo es einen kennt; ein Anbieter ohne, etwa iCloud, stellt das
Formular wieder auf IMAP, und POP3 bleibt ausgegraut, bis du den Anbieter leerst oder einen anderen
wählst.

POP3 kennt ein Postfach und sonst nichts: keine Ordner, keine Markierungen und keinen Weg, dem
Server etwas anderes mitzuteilen als „lösch das“. Ein POP3-Konto ist in plMail deshalb ein
einziger Posteingang. Lesen, Markieren, Labels und Verschieben passieren hier und bleiben hier,
und der nächste Abruf macht nichts davon rückgängig. Mail, die du sendest, bekommt in plMail das
Label Gesendet; der Server hat keinen Ort für eine Kopie. IDLE gibt es auch nicht: Neue Mail
kommt mit dem Durchlauf alle fünfzehn Minuten oder sofort über den Abruf-Knopf.

Jede Nachricht wird an ihrer UIDL erkannt, dem Namen, den der Server ihr gibt, und deshalb nie
doppelt geladen. Der erste Abruf eines großen Postfachs holt pro Durchlauf einige hundert
Nachrichten, die neuesten zuerst.

**Nach dem Abruf** entscheidet, was mit der Kopie auf dem Server passiert. Voreingestellt ist
**Auf dem Server lassen**. Wählst du **Vom Server löschen**, wird eine Nachricht dort gelöscht,
sobald sie in plMail gespeichert ist, und erst dann. Eine Nachricht, die plMail nicht laden oder
speichern konnte, bleibt auf dem Server, egal was hier steht. Löschen schafft Platz bei deinem
Anbieter, aber dann gibt es nur noch die Kopie in plMail.

Ein bestehendes Konto kannst du in seinem Bearbeiten-Formular zwischen IMAP und POP3 umstellen.
Seine Mail bleibt: Der nächste Abruf erkennt, was plMail schon hat, und legt es nicht noch einmal
ab — an der Message-ID oder, bei der seltenen Nachricht ohne eine, an Absender, Betreff und Datum.
Wird ein Konto zu POP3, behalten die Ordner außer dem Posteingang ihre Mail und werden nicht mehr
synchronisiert.

## Ein JMAP-Konto hinzufügen

Ein Server, der JMAP spricht — Stalwart, Fastmail, Cyrus —, wird im selben Formular hinzugefügt:
Wähl unter **Protokoll für eingehende Mail** **JMAP** und gib den Hostnamen des Servers und ein
App-Passwort an, oder ein API-Token mit gesetztem Haken bei **Das Passwort ist ein API-Token**. Eine
Anmeldung bringt die Mail des Kontos, und wo der Server sie hat, auch seine Kalender und Kontakte;
gesendet wird über den Server, sofern er Submission anbietet — deshalb klappt das Formular unter
JMAP die SMTP-Felder weg, hinter **Mein Server versendet nicht über JMAP — SMTP verwenden**.
Fastmail steht mit seinem JMAP-Server in der Liste **Anbieter**. Änderungen auf dem Server kommen an,
sobald sie passieren. Ein bestehendes Konto lässt sich im Bearbeiten-Formular zwischen IMAP und
JMAP umstellen, und seine Mail bleibt erhalten.

Den Rest findest du unter [JMAP](../providers/jmap.md).

## Gmail oder Outlook hinzufügen

Beide laufen über OAuth, eine Administratorin oder ein Administrator muss also eine Anwendung
beim Anbieter registrieren, bevor der Knopf überhaupt etwas tut. Ist das erledigt, bietet
**Konto hinzufügen** auf dem Reiter **OAuth** die Punkte **Weiter mit Google** und **Weiter mit
Microsoft** an, und der gesamte Ablauf ist die Zustimmungsseite des Anbieters selbst — hier
wird überhaupt kein Passwort gespeichert.

Kreuz über den beiden Knöpfen an, wofür das Konto da ist: **E-Mail empfangen**, **E-Mail senden**,
**Kalender**, **Kontakte** und **Aufgaben**, vorgegeben sind alle. **Aufgaben** ist Microsoft To Do und fragt
Google deshalb nach nichts. Für das Senden fragt plMail Google oder
Microsoft um dieselbe Erlaubnis wie für das Empfangen. Die Zustimmungsseite fragt dann nur danach. Ein
Google-Konto, das du nur für seinen Kalender verbindest, wird nie um Zugriff auf seine E-Mails
gebeten und taucht in der Mail-Seitenleiste nicht auf. Die anderen kannst du später einschalten;
siehe [E-Mail, Kalender und Kontakte](#e-mail-kalender-und-kontakte).

**Erteile alles, wonach die Zustimmungsseite fragt.** Googles Seite listet die Berechtigungen als
einzelne Häkchen auf und lässt dich jedes davon ablehnen — und ein abgelehntes Häkchen lässt die
Anmeldung nicht scheitern. Das Konto wird verbunden, plMail sagt das auch, und der Teil, den du
zurückgehalten hast, funktioniert still und leise nicht: Kalender, die nie synchronisieren, oder
Mail, bei der Als-gelesen-markieren und Archivieren auf dem Bildschirm zu klappen scheinen, von
Google abgelehnt werden und beim nächsten Abgleich wieder verschwinden. Ein Microsoft-Tenant kann
dieselben Rechte per Richtlinie zurückhalten.

plMail vergleicht jetzt, was es bekommen hat, mit dem, wonach es gefragt hat, und zeigt bei einem
Unterschied eine Karte unter **Zustand der Konten** — mit einem Knopf, um das Konto neu zu verbinden und
den Rest zu erteilen. Wenn du ein Konto verbunden hast, bevor es das gab, erscheint die Karte beim
ersten Erneuern der Anmeldung oder sobald eine Änderung zum ersten Mal abgelehnt wird.

Microsoft-Konten laufen über Graph statt über IMAP. Das ist Absicht: Exchange Online behandelt
IMAP als Altlast-Authentifizierung und blockiert es in jedem Tenant, der die Security Defaults
aktiv hat.

Die Registrierung selbst — welche Konsole, welche Redirect-URI, welche Scopes — steht auf
[Google](../providers/google.md) und [Microsoft](../providers/microsoft.md). Wohin die
Zugangsdaten kommen, ist eine Wahl: Als Administrator kannst du sie unter **Administration →
Integrationen** bei **Mail-Anmeldung** eintragen oder sie als `GOOGLE_OAUTH_*` und
`MICROSOFT_OAUTH_*` in der Umgebung lassen, was eine ältere Installation ohnehin schon tut.
Siehe [Administration](admin.md).

Ein OAuth-Konto hat hier kein bearbeitbares Formular. Es gibt nichts zu bearbeiten — kein
Passwort, keinen Server —, es wird also über Verbinden und Trennen verwaltet und nicht über
eine Einstellungsseite.

## Die Kontenliste

Konten stehen in deiner eigenen Reihenfolge und lassen sich per Ziehen umsortieren. **Die
Reihenfolge ist kosmetisch.** Sie bestimmt, wo eine Zeile steht, und sonst nichts.

Aus welchem Konto eine neue Nachricht verfasst wird, ist eine eigene, gespeicherte Wahl: das
primäre Konto, in seiner Zeile mit **Primär** ausgezeichnet und über **Als primär festlegen** in
jeder anderen Zeile bestimmt. Früher war das dasselbe — die oberste Zeile war die primäre —,
sodass das Aufräumen der Liste stillschweigend die Absenderadresse änderte, ohne dass auf dem
Bildschirm etwas davon stand. Zwei Entscheidungen, zwei Bedienelemente.

Der farbige Punkt neben jedem Konto ist dessen **Kennfarbe**: derselbe Ton, den die Nachrichten
dieses Kontos in den gemeinsamen Listen tragen, damit sich zwei Konten dort auf einen Blick
unterscheiden lassen. Sie wird beim Hinzufügen vergeben — die erste von acht Farben, die noch nicht
in Gebrauch ist — und ändert sich danach nur, wenn du sie änderst. Die Liste umzusortieren färbt
nichts um, und sie ist **keine** Statusanzeige. Ob ein Konto tatsächlich funktioniert, beantwortet
[Zustand der Konten](health.md), die einzige Stelle, die den Anspruch erhebt, das zu beantworten.

Ändern kannst du sie mit dem Farbpunkt vor dem Namen des Kontos, der die Palette mit den acht Farben
öffnet. Dieses Bedienelement gibt es bei **jedem** Konto, auch bei Gmail- und Outlook-Konten — deshalb
ist es kein Feld in **Konto bearbeiten**: Dieses Formular ist für sie gesperrt. Eine gewählte Farbe
siehst du sofort als Vorschau am Knopf und am Punkt in der Seitenleiste; **Speichern** behält sie,
**Abbrechen**, Escape oder ein Klick daneben stellt die alte wieder her. Jede Liste, die du danach
öffnest, zeigt die neue Farbe an den Nachrichten des Kontos; eine Liste, die schon in einem anderen
Tab offen ist, wird beim Neuladen umgefärbt. Eine Farbe zu wählen, die ein anderes Konto schon
trägt, ist erlaubt — so lassen sich zwei Konten zu einem Paar machen.

Wenn du die acht schlecht auseinanderhalten kannst, ist das neunte Feld eine **eigene Farbe**: Wähle
sie mit dem Farbwähler oder tippe ihren Hex-Code (`#0072b2`, mit oder ohne `#`). Eine eigene Farbe
ist in jedem Theme derselbe Wert, während jede der acht einen hellen und einen dunklen Ton hat.
Deshalb zeigt das Menü ihren Kontrast zum Hintergrund deines aktuellen Themes und zu einem schlichten
hellen und dunklen (die Zeile „Aktuell“ entfällt, wenn dein Theme einer der beiden ist). Unter 3:1
sagt eine Zeile, dass die Farbe dort blass ist; speichern kannst du sie trotzdem. Wählst du wieder
eine der acht, gilt wieder die Palette.

Bei vielen Konten helfen die Farben irgendwann nicht mehr. **Kontopunkte** unter Einstellungen →
Allgemein → Layout & Bedienung → Seitenleiste nimmt die Punkte aus der Seitenleiste, und **Konto-Ecke**
unter Nachrichtenliste nimmt das Dreieck von den Nachrichtenzeilen; das sind zwei getrennte Schalter.
Die Farbfelder hier bleiben, denn mit ihnen wählst du eine Farbe.

Jede Zeile zeigt die Farbe des Kontos, seinen Namen mit seinen Markierungen (**Primär**,
**Verwaltet**, **Ausgeblendet**) und eine Zeile dazu, wie seine Mail gelesen wird und wo. Drei
Bedienelemente sitzen in der Zeile:

| Bedienelement | Wirkung |
|---|---|
| **Farbpunkt**, vor dem Namen | Öffnet die Palette und eine eigene Farbe; die gespeicherte Farbe gehört dem Konto von da an — bei jedem Konto |
| **E-Mail, Kalender und Kontakte** (Schalter-Symbol) | Schaltet Empfangen, Senden, Kalender und Kontakte für dieses Konto ein oder aus und entfernt synchronisierte E-Mails, solange Empfangen aus ist; grün, solange eines davon an ist; siehe [E-Mail, Kalender und Kontakte](#e-mail-kalender-und-kontakte) |
| **Ausblenden** / **Einblenden** (Augen-Symbol) | Räumt ein Postfach weg, ohne es zu entfernen — bei verwalteten Postfächern und bei jedem ausgeblendeten; siehe [Verwaltete und ausgeblendete Postfächer](#verwaltete-und-ausgeblendete-postfächer) |

Alles andere steht im Menü **⋯** am Ende der Zeile, soweit es für das Konto gilt:

| Eintrag | Wirkung |
|---|---|
| **Als primär festlegen** | Verfasst neue Nachrichten künftig aus diesem Konto — bei jedem Konto außer dem primären, sofern es sendet |
| **Spitzname…** | Öffnet einen Dialog für einen Namen, der statt der Adresse erscheint; leer zeigt wieder die Adresse; siehe [Spitzname](#spitzname) |
| **Auf neue Mail prüfen…** | Zeigt das aktuelle Intervall; öffnet einen Dialog für alle 1, 5, 15, 30 oder 60 Minuten — wie oft der geplante Abruf nachsieht |
| **Konto bearbeiten** | Servereinstellungen und Passwort — nur bei Konten mit Passwort, und bei einem verwalteten Postfach nur, wo deine Administration es erlaubt. Die Adresse wird angezeigt, lässt sich aber nicht ändern |
| **Ordner** | Die IMAP-Ordner des Kontos: jeden ein- oder ausschalten und deine eigenen anlegen, umbenennen oder löschen — nur bei IMAP-Konten; siehe [Ordner](#ordner) |
| **Neu verbinden** | Meldet sich erneut bei Google oder Microsoft an, um eine abgelehnte Berechtigung zu erteilen — nur bei verbundenen Konten |
| **Sofortige Zustellung** | Push an oder aus, abgehakt, solange an — bei Gmail- und Microsoft-Konten |
| **Outlook-Kategorien folgen** | Standardmäßig aus; an, setzt eine in Outlook gesetzte oder entfernte Kategorie das Label hier oder nimmt es ab — nur bei Microsoft-Konten; siehe [Labels als Outlook-Kategorien](#labels-als-outlook-kategorien) |
| **„Verschieben nach“ bietet Labels an** | Standardmäßig aus; an, listet **Verschieben nach** neben Posteingang, Spam und Papierkorb auch die Labels dieses Kontos, und dorthin verschieben setzt das Label und nimmt die Mail aus dem Posteingang, wie in Gmail — nur bei Gmail-Konten; siehe [Verschieben nach](mail.md#verschieben-nach) |
| **Konto entfernen** | Löscht das Konto und jede daraus synchronisierte Nachricht — nicht bei verwalteten Postfächern |

Die Kennzeichnung als primär geht nie verloren. Wird das Konto entfernt, das sie trug, geht sie an
ein anderes, und das allererste Konto ist primär, weil es nichts gibt, von dem es sie erben
könnte.

Ein Konto zu entfernen löscht dessen synchronisierte Mail aus plMails Datenbank und beim
Anbieter nichts. Außerdem wird versucht, jede Push-Registrierung abzubauen, die es hatte, damit
nichts zurückbleibt, das auf ein Konto zeigt, das es nicht mehr gibt.

Das Entfernen läuft im Hintergrund, weil ein großes Postfach länger zum Löschen braucht, als eine
Seitenanfrage dauern darf. Sobald du bestätigst, werden alle Dienste des Kontos ausgeschaltet: Es
synchronisiert und sendet nicht mehr, und die Kennzeichnung als primär geht nötigenfalls an ein
anderes Konto. Die Zeile bleibt in der Liste, ausgegraut und ohne Schaltflächen, und zeigt, wie
viele Nachrichten schon entfernt sind; derselbe Fortschritt steht unter **Hintergrundarbeit** in der
oberen Leiste. Die Zeile verschwindet, sobald das Konto entfernt ist. Schlägt das Entfernen fehl,
nennt die Anzeige den Grund, und das Konto erscheint wieder als normale Zeile, mit ausgeschalteten
Diensten und einem Teil seiner Mail schon entfernt; ein erneutes **Konto entfernen** macht dort
weiter.

Alles andere, was eine Registrierung wegnimmt, gibt sie dem Anbieter inzwischen genauso zurück —
einen Kalender löschen, einen abwählen, eine Verbindung trennen und das Zurücksetzen der Daten durch
eine Administratorin. Der Versuch ist ein Versuch nach bestem Vermögen: Ein Anbieter, der sich
weigert, der den Kanal längst hat ablaufen lassen oder der nicht erreichbar ist, wird übergangen,
statt das Entfernen aufzuhalten — denn ein Zurücksetzen, das nicht läuft, weil Google nicht
erreichbar ist, ist schlimmer als ein Kanal, der binnen einer Woche von selbst abläuft.

Lässt du im Bearbeitungsformular das Passwortfeld leer, bleibt das gespeicherte erhalten.

### Verwaltete und ausgeblendete Postfächer

Ein Postfach, das deine Administration für dich eingerichtet hat, ist in seiner Zeile als
**Verwaltet** markiert. Es war da, ohne dass du etwas einrichten musstest, und es bleibt: Es hat kein
**Konto entfernen**, und seine Servereinstellungen sind Sache deiner Administration, außer sie hat
dir erlaubt, sie zu ändern — dann ist **Konto bearbeiten** wie gewohnt da. Sein gespeichertes
Passwort sieht niemand. Spitzname, Farbe, Absendername, Signatur und Dienste sind deine wie bei
jedem Postfach, und es zählt nicht dazu, wie viele Postfächer du selbst hinzufügen darfst. Siehe
[Postfächer für eine Person](admin.md#postfächer-für-eine-person).

Statt es zu entfernen, kannst du es mit dem Augen-Symbol **ausblenden**. Ein ausgeblendetes Postfach
synchronisiert weiter, verschwindet aber aus allem, was du liest: aus der Seitenleiste, den
Nachrichtenlisten und ihren Zählern, der Suche, den Absendern beim Verfassen und den
Benachrichtigungen über neue Mail, im Web und in den Apps. Hier bleibt es, als **Ausgeblendet**
markiert, und dasselbe Symbol blendet es wieder ein.

Das Auge ist auch bei jedem ausgeblendeten Postfach da, so kann eines, das als verwaltetes
ausgeblendet wurde, immer zurückkommen. Hat deine Administration die Team-Funktionen aus, ist ein
verwaltetes Postfach ein gewöhnliches und lässt sich bearbeiten und entfernen.

### Das eigene Postfach teilen

**⋯ → Teilen** an einem Postfach, das du selbst hinzugefügt hast, teilt es mit jemandem auf diesem
plMail, zum Beispiel mit deinem Partner oder deiner Partnerin. Wähle die Person und was sie darf, mit
denselben Rechten, die die Administration vergibt:

| Einstellung | Werte |
|---|---|
| **Mail** | **Lesen** · **Organisieren** (auch markieren, verschieben, archivieren, löschen und labeln) |
| **Senden** | **Kein Senden** · **Nur Entwürfe** · **Im Auftrag** · **Senden als** |
| **Verwalten** | seine Filter, Labels und Aktivität; nie, mit wem es geteilt ist |

Nur du teilst es, und nur mit Personen, nicht mit Gruppen. Alle, mit denen du es teilst, finden es
unter **Geteilte Postfächer**, mit eigenem Namen, eigener Farbe und eigenem Posteingang dafür (siehe
[Geteilte Postfächer](mail.md#geteilte-postfächer)), und niemand kann es weiterteilen: **Verwalten**
öffnet diese Liste nicht. Du änderst oder entfernst jede Freigabe im selben Dialog, wann immer du
willst. Entfernst du das Postfach oder dein Konto, enden alle Freigaben.

Die Labels und Filter des Postfachs gehören ihm selbst, wie bei jedem Postfach, deshalb bewegt die
Freigabe keines davon (siehe [Labels in einem geteilten Postfach](mail.md#labels-in-einem-geteilten-postfach)).
Hat das Postfach einen Schlüssel, gibst du ihn selbst an die Personen weiter, mit denen du es teilst,
wenn du darum gebeten wirst; deine Administration hält keine Kopie.

Das funktioniert, ob die Team-Funktionen an sind oder nicht, und deine Administration sieht deine
Freigaben nicht. Sie kann **Eigene Postfächer teilen** für dich ausschalten: Dann fehlt **Teilen** an
Postfächern, die du noch nicht geteilt hast, und an den anderen kannst du die bestehenden Freigaben
weiter ändern und entfernen. Ein verwaltetes Postfach teilt deine Administration, nicht du.

### Spitzname

Ein Konto kann einen **Spitznamen** haben, etwa „Benachrichtigungen“, „Verein“ oder „Privat“, den plMail
überall dort statt der Adresse zeigt, wo es das Konto benennt: in der Seitenleiste, in den Kontenlisten
der Einstellungen, in der Ecke einer Nachrichtenzeile, in den Formularen für Filter und Labels und in
den Android- und iOS-Apps. Die Einstellungen zeigen die Adresse weiterhin darunter. Du vergibst ihn mit
dem Knopf **Umbenennen** in der Zeile des Kontos, bei jedem Konto, auch bei Gmail- und Outlook-Konten;
lässt du das Feld leer, erscheint wieder die Adresse. Ein Spitzname hat bis zu 40 Zeichen.

Er ist unabhängig vom Absendernamen, der ins Von-Feld kommt, und von der Adresse selbst. **Die Adresse
lässt sich nicht mehr ändern, sobald das Konto besteht.** Früher ging das unter **Konto bearbeiten**,
aber das Konto wurde weiter mit der Adresse angezeigt und versandte weiter mit ihr, mit der es
hinzugefügt worden war — eine Änderung benannte also nichts um. Um ein Konto anders zu nennen, gib ihm
einen Spitznamen; um eine andere Adresse zu nutzen, füge sie als weiteres Konto oder als
[Absendeadresse](#absendeadressen) hinzu.

### Bild

Ein Konto kann ein eigenes **Bild** haben, das im Kreis neben jeder Mail von seiner Adresse und von
seinen Aliasen steht, statt deines Profilbilds. Mit mehreren Konten erkennst du so auf einen Blick,
welches in einer Unterhaltung, an der mehrere beteiligt waren, eine Mail geschrieben oder bekommen
hat. Wähle **Bild…** im **⋯**-Menü des Kontos und such eine PNG-, JPEG-, GIF- oder WebP-Datei bis
4 MB aus; sie wird verkleinert und von dem befreit, was die Kamera hineingeschrieben hat, etwa wo ein
Foto aufgenommen wurde. **Bild entfernen** kehrt zu deinem Profilbild zurück. Alle auf diesem Server,
die Mail von dem Konto bekommen, sehen es, so wie sie dein Profilbild sehen, und die Apps zeigen es
auch.

### E-Mail, Kalender und Kontakte

Jedes Konto ist für bis zu vier Dinge da — E-Mails empfangen, E-Mails senden, seine Kalender und
seine Kontakte — und jedes davon schaltest du einzeln ein oder aus, über das Schalter-Symbol in der
Zeile des Kontos. Bei einem neuen Konto sind alle vier an, außer was du im Formular ausschaltest oder beim Verbinden
von Gmail oder Outlook abwählst.

Ausschalten heißt: plMail spricht mit dem Server darüber nicht mehr, in keine Richtung. Was schon da
ist, wird nie entfernt:

| Ausgeschaltet | Was aufhört | Was bleibt |
|---|---|---|
| **E-Mail empfangen** | Synchronisieren, Push und jede Änderung, die zum Server zurückgeht — gelesen, archivieren, verschieben, löschen, Ordner | Die schon synchronisierten E-Mails. Das Konto bleibt in der Seitenleiste, solange es welche hat, und seine eigenen Seiten zeigen sie; die gemeinsamen Posteingänge, die Zähler, die kontoübergreifende Suche und die Benachrichtigungen über neue E-Mails lassen es aus |
| **E-Mail senden** | Das Konto unter **Von** und alles, was darüber hinausgeht — gesendete E-Mails, fällig werdende geplante Sendungen, Lesebestätigungen | Entwürfe. Eine geplante Nachricht, die fällig wird, wird als nicht gesendet markiert, mit dem Grund |
| **Kalender** | Das Synchronisieren der Kalender des Kontos | Ihre Termine. Eine Änderung in der Zwischenzeit wartet und geht raus, sobald du den Kalender wieder einschaltest |
| **Kontakte** | Das Synchronisieren der Adressbücher des Kontos | Ihre Kontakte. Eine Änderung wartet genauso; ein ganz gelöschter Kontakt kommt mit der ersten Synchronisierung zurück |
| **Aufgaben** | Das Synchronisieren der Microsoft-To-Do-Listen des Kontos | Ihre Aufgaben. Eine Änderung wartet genauso |

**Aufgaben** gibt es nur bei einem Microsoft-Konto, denn es ist Microsoft To Do; siehe
[Aufgaben](tasks.md#microsoft-to-do). Bei einem Konto, das verbunden wurde, bevor plMail es kannte, ist es aus,
und Einschalten fragt zuerst bei Microsoft nach der Erlaubnis.

Änderungen an E-Mails, solange Empfangen aus ist, bleiben in plMail. Schaltest du es wieder ein,
liest die nächste Synchronisierung den Server neu, und wo sich beide unterscheiden, gewinnt der
Server.

Ein Konto mit ausgeschaltetem Senden kann nicht das sein, von dem neue E-Mails gesendet werden. War
es das Hauptkonto, geht das an das erste Konto, das sendet.

Ein Konto mit Passwort, dem für eine Hälfte nie ein Server gegeben wurde — kein
Posteingangsserver bei einem Relay, kein SMTP-Server bei einem Postfach ohne —, zeigt statt dieses
Schalters **Einrichten…**. Das öffnet das Kontoformular, in dem die Hälfte denselben Schalter hat;
schalte sie ein, trag den Server ein und speichere.

Bei einem Gmail- oder Outlook-Konto braucht es für etwas, wofür das Konto nicht verbunden wurde,
erst die Erlaubnis des Anbieters. Der Schalter zeigt dann **Erlauben…** und öffnet die
Zustimmungsseite des Anbieters; kommst du zurück, ist er an.

**Synchronisierte E-Mails aus plMail entfernen** erscheint unter den Schaltern, solange Empfangen aus
ist. Es löscht die E-Mails dieses Kontos aus der Datenbank von plMail — Unterhaltungen, Nachrichten,
Anhänge — und nichts auf dem Server, egal ob Empfangen an oder aus ist. Es läuft im Hintergrund. Ordner
und Labels bleiben. Schaltest du Empfangen danach wieder ein, lädt plMail das Postfach von vorn herunter.

## Einstellungen pro Konto

Die Bedienelemente unter jeder Kontozeile zeichnen sich jeweils für sich neu, statt die ganze
Liste neu zu laden.

### Sofortige Zustellung

**Sofortige Zustellung** schaltet ein Konto zwischen Push und geplantem Abrufen um. Sie
erscheint nur bei Gmail und Microsoft — ein einfaches IMAP-Postfach hat keine Push-Verwaltung,
und IDLE erzielt dort bereits dieselbe Wirkung.

Das Einschalten registriert auf der Stelle beim Anbieter. Scheitert die Registrierung, springt
der Schalter zurück, damit die Oberfläche nie behauptet, Push funktioniere, während nichts
zugestellt wird, und der Grund wird ausgeschrieben:

- **Gmail** — Google hat die Watch-Registrierung abgelehnt. Prüfe, ob `GMAIL_PUBSUB_TOPIC` ein
  vorhandenes Topic benennt und ob dieses Topic `gmail-api-push@system.gserviceaccount.com` die
  Rolle „Pub/Sub Publisher“ gewährt. Achte auf das `-push`:
  `gmail-api@system.gserviceaccount.com` ist keine Adresse, von der aus Google veröffentlicht — ein
  Topic, das genau dieser Adresse die Rolle gewährt, stellt also nie eine einzige Benachrichtigung
  zu.
- **Microsoft** — Microsoft konnte diesen Server nicht über HTTPS erreichen. Prüfe den Reverse
  Proxy und `APP_PUBLIC_URL`.

So oder so synchronisiert das Konto weiter nach Zeitplan. Push ist eine Optimierung, nie der
einzige Weg.

Das Abzeichen daneben liest sich **Push**, wenn die Registrierungen gesund sind, **Nach Zeitplan**,
wenn es aus ist, und eines von zwei Dingen, wenn es kaputt ist:

- **Push (abgelaufen)** — die Registrierung hat ihr eigenes Ablaufdatum überschritten und niemand hat
  sie erneuert. Die Erneuerung läuft täglich von selbst, das heißt also meist, dass der Dienst für
  geplante Aufgaben stehen geblieben ist.
- **Push (liefert nicht)** — die Registrierung lebt und ist nicht abgelaufen, und es ist Post
  angekommen, die sie nie angekündigt hat. Bei Gmail deutet das darauf hin, dass das
  Pub/Sub-Push-Abonnement fehlt oder woandershin zeigt, bei Microsoft auf ein abgelaufenes
  Abonnement.

**Push neu registrieren** ist der Knopf für beide, und [Zustand der Konten](health.md) erklärt,
welchen der beiden Fälle du vor dir hast, und zeigt die Daten, nach denen entschieden wurde.

Wo Push auf diesem Server überhaupt nicht zur Verfügung steht, sagt das Bedienelement das,
statt einen Schalter anzubieten, der nicht funktionieren kann.

### Labels beim Anbieter

Bei Gmail und Microsoft werden Labels, die du anlegst, umbenennst oder löschst, zum Anbieter
gespiegelt — gleich, ob die Änderung aus der Weboberfläche oder aus einem JMAP-Client kam. Einen
Schalter dafür gibt es nicht: Früher gab es einen, standardmäßig aus, und er brachte nur eine
Ordnung, die allein in plMail existierte und verschwand, sobald du Gmail geöffnet hast. Es wirkt
sich immer nur auf Änderungen ab dann aus; bereits vorhandene Labels werden nicht rückwirkend
übertragen.

Ein in Gmail gelöschtes Label bleibt in der Seitenleiste von plMail, aber leer: Gmail nimmt ein
gelöschtes Label von jeder Mail, und plMail tut dasselbe für dieses Konto. Lösche es auch hier, wenn
du es nicht mehr brauchst. Legst du in plMail Mail darunter ab, entsteht das Label in Gmail neu.

Bei einem reinen IMAP-Konto legt ein Label auf dem Server nie einen Ordner an, benennt keinen um,
löscht keinen und verschiebt nie Mail. Ordner legst du in der eigenen Ordnerliste des Kontos an,
benennst sie dort um und löschst sie dort — siehe [Ordner](#ordner). Wohin ein Label stattdessen
geht, steht im nächsten Abschnitt.

### Labels als Schlüsselwörter

IMAP hat eigene Markierungen: Schlüsselwörter, die ein Server neben `\Seen` und `\Flagged` an jeder
Nachricht speichert und die andere Mailprogramme zeigen — Thunderbird etwa als seine Schlagwörter.
**Labels als Schlüsselwörter** oben in der Ordnerliste eines IMAP-Kontos legt deine Labels dort ab.
Standardmäßig ist es aus, und dann bleibt ein Label an IMAP-Mail in plMail, wie bisher. Beim
Hinzufügen eines IMAP-Kontos wird dieselbe Frage gestellt.

Ist es an, schreibt ein Label, das du auf eine Konversation setzt, ein Schlüsselwort auf dem Server
an jede ihrer Nachrichten, und nimmst du es ab, verschwindet es dort. Ein Schlüsselwort, das in
einem anderen Mailprogramm gesetzt oder entfernt wird, setzt das Label hier oder nimmt es ab —
binnen Sekunden, wenn plMail den Ordner per IDLE beobachtet, sonst bei der nächsten
Synchronisierung; ein Schlüsselwort, das plMail noch nicht kennt, wird ein neues Label. Groß- und
Kleinschreibung zählt dabei nicht, wie bei IMAP: Ein Schlüsselwort `paperless`, das ein anderes
Programm setzt, setzt dein Label **Paperless**, statt ein zweites daneben anzulegen. Labels
verschieben weiterhin nie Mail, und ein Label, das auf dem Konto ein Ordner ist, bleibt ein Ordner.

Beim Einschalten fragt plMail jeden Ordner, ob der Server dort Schlüsselwörter speichert, und die
Liste sagt, was er geantwortet hat: **Dieser Server speichert Schlüsselwörter**, **Dieser Server
speichert keine Schlüsselwörter** (dann bleiben Labels auf diesem Konto in plMail) oder noch nicht
gefragt. Der Dialog jedes Labels sagt pro IMAP-Konto, wo es liegt: ein Ordner, ein Schlüsselwort
oder nur in plMail, und warum.

Der Name eines Labels wird, wenn es geht, unverändert zum Schlüsselwort — „Work“, „Invoices/2025“ —,
damit er zu dem passt, was andere Mailprogramme schreiben. Ein Name mit Leerzeichen oder anderen
Zeichen, die ein Schlüsselwort nicht enthalten kann, wird in der Kodierung geschrieben, die IMAP für
Ordnernamen verwendet („Follow up“ wird `Follow&ACA-up`), und plMail liest ihn als denselben Namen
zurück. Schlüsselwörter, die für Mailprogramme etwas bedeuten — `$Junk`, `$NotJunk`, `$Forwarded`,
`$MDNSent`, `$Phishing`, `$Important`, Thunderbirds `$label1`–`$label5` —, werden nie als Labels
gelesen.

Geschrieben werden nur Änderungen nach dem Einschalten; Labels, die schon an Mail hängen, werden
nicht in einem Rutsch übertragen. Andersherum liest das Einschalten die Schlüsselwörter, die die
Mail des Kontos schon trägt, einmal im Hintergrund: Mail, die schon vor dem Einschalten ein
Schlüsselwort hatte, bekommt ihr Label ebenfalls.

### Labels als Outlook-Kategorien

Bei einem Microsoft-Konto ist ein Label eine Outlook-Kategorie, es sei denn, es stammt von einem
Exchange-Ordner — dann ist es dieser Ordner. Setzt du ein Label auf eine Konversation, bekommt jede
ihrer Nachrichten in Exchange die Kategorie, und nimmst du es ab, verschwindet sie wieder; ein hier
angelegtes Label legt die Kategorie in Outlooks Kategorienliste an, in der Farbe des Labels. Labels
verschieben nie Mail, und ein Label, das ein Ordner ist, bleibt ein Ordner.

Was von Outlook zurückkommt, ist die andere Hälfte, und sie hängt an **Outlook-Kategorien folgen**,
dem Schlagwort-Symbol in der Zeile eines Microsoft-Kontos. Standardmäßig ist es aus, und dann
verhält sich plMail wie bisher: Kategorien werden gelesen, wenn eine Nachricht zum ersten Mal
ankommt, und eine Kategorie, die danach in Outlook gesetzt oder entfernt wird, ändert hier nichts.
Ist es an, setzt eine solche Änderung das Label in plMail bei der nächsten Synchronisierung oder
nimmt es ab, und eine Kategorie, die plMail noch nicht kennt, wird ein neues Label. Es zählen nur
Änderungen: plMail merkt sich, welche Kategorien Exchange zuletzt an jeder Nachricht hatte, und
ändert eine Nachricht hier nur, wo Exchanges Liste davon abweicht. Ein Label, das du in plMail
gesetzt hast und das Exchange nie hatte, bleibt deshalb stehen und wird nicht abgenommen.

Beim Einschalten geht plMail jeden Ordner dieses Kontos noch einmal durch, weil der Stand, bis zu dem
die Synchronisierung jedes Ordners gekommen war, ohne Kategorien begonnen wurde und sich nicht
erweitern lässt. Nichts wird doppelt geholt — Mail, die schon da ist, wird erkannt —, aber bei einem
großen Postfach dauert dieser erste Durchgang eine Weile. Ausschalten kostet nichts.

Der Dialog eines Labels sagt pro Microsoft-Konto, wo es liegt: ein Ordner oder eine
Outlook-Kategorie, und ob Outlooks Änderungen daran gefolgt wird.

**Eine Kategorie hat keine Identität außer ihrem Namen** — der Name ist das, was an jeder Nachricht
steht. Eine Umbenennung tut deshalb zweierlei: Die Kategorie in Outlooks Liste bekommt den neuen
Namen, und jede Nachricht in plMail, die den alten Namen trägt, wird erneut übertragen, damit sie den
neuen trägt. Diese zweite Hälfte ist dieselbe Frage, die auch Outlooks eigener Umbenennen-Dialog
stellt; hier lautet die Antwort ja, denn sonst gäbe es das Label zweimal im Postfach — einmal als
Kategorie und einmal als loser Text an der Mail, die es früher hatte. Ein Label auf tausenden
Nachrichten heißt damit tausende Aktualisierungen, die im Hintergrund laufen. Microsoft beschreibt
den Namen einer Kategorie als nach dem Anlegen unveränderlich; lehnt Exchange die Umbenennung ab,
legt plMail die Kategorie unter dem neuen Namen an und löscht die alte, was zum selben Ergebnis
führt.

Ein Label zu löschen löscht die Kategorie aus Outlooks Liste. Exchange lässt den Namen als einfachen
Text an jeder Nachricht stehen, den Outlook ohne Farbe zeigt, bis sich die Labels dieser Nachricht in
plMail das nächste Mal ändern.

Labels, die tatsächlich auf einem echten Exchange-Ordner beruhen — die, die von einem stammen —,
werden stattdessen als Ordner umbenannt, und es muss nichts neu etikettiert werden.

### Ordner

**Ordner** öffnet die Ordner des Kontos so, wie der Server sie hat:
derselbe Baum, genauso verschachtelt, wie auch immer er aussieht. Ein Ordner ist ein Ort — jede
Nachricht liegt in genau einem Ordner ihres Kontos —, und in dieser Liste verwaltest du Ordner. Sie
erscheint nur bei IMAP-Konten: Ein Gmail- oder Microsoft-Konto synchronisiert über die API seines
Anbieters und hat hier keine Ordnerliste. Ein Ordner, den der Server nicht mehr auflistet, wird
nicht angezeigt.

Denselben Dialog erreichst du am Konto im Bereich KONTEN der Seitenleiste. Die Zeile eines
IMAP-Kontos hat einen ⋯-Knopf, dessen Menü **Neuer Ordner …** anbietet, das das Formular für dieses
Konto öffnet, und **Ordner …**, das die Liste öffnet. Klappst du das Konto auf, enden seine Ordner
mit **+ Neuer Ordner**; fährst du dort mit der Maus über einen deiner eigenen Ordner, erscheint ein
Stift, der seine Umbenennung öffnet. Im Bereich
LABELS trägt ein Label, das ein Ordner auf einem IMAP-Konto ist, statt eines Punkts einen Ordner in
seiner Farbe, und sein Tooltip nennt das Konto — so unterscheidest du Ordner und reine Labels.

#### Synchronisieren

Jeder Ordner hat einen Schalter, und jeder Ordner beginnt eingeschaltet. Schaltest du einen aus,
ruft plMail ihn nicht mehr ab: Die bereits gespeicherte Mail bleibt, wo sie ist, und schaltest du
den Ordner wieder ein, geht es dort weiter, wo es aufgehört hat. Der Posteingang hat keinen
Schalter, denn ein Client, der seinen Posteingang nicht mehr abruft, ist kein Client — um ein Konto
ganz anzuhalten, deaktiviere es.

Zwei Arten von Ordnern beginnen ausgeschaltet: **Markiert** (Starred) und **Alle Nachrichten** (All
Mail), wenn das Konto auch einen Archiv-Ordner hat — Proton Mail Bridge hat beide. Sie sind die
Sicht des Servers auf Mail, die er in deinen anderen Ordnern aufbewahrt, und sie abzurufen zeigte
jede Nachricht doppelt. Die Kopien von Mail, die anderswo liegt und die plMail vorher aus ihnen
gespeichert hat, werden über die nächsten Synchronisierungen entfernt; Mail, die nur sie enthalten,
bleibt. Bei Gmail über IMAP bleibt All Mail eingeschaltet, denn archivierte Mail liegt dort und
nirgends sonst. Schaltest du einen wieder ein, holt plMail die entfernten
Kopien erneut ab.

Ihre Labels verschwinden zur selben Zeit aus der Seitenleiste, denn was sie bei ausgeschaltetem
Ordner enthalten, ist nur diese übrig gebliebene Mail und nicht alles. An ihrer Stelle schaltet
plMail sein eigenes **Alle E-Mails** ein (siehe [Mail](mail.md)), das jede Unterhaltung aus
jedem Ordner zeigt. Beide Labels bleiben unter **Einstellungen → Labels**, wo du sie wieder
einblenden kannst.

Verschachtelte Ordner sind unter ihrem übergeordneten Ordner eingerückt. Ein Ordner, der nur andere
zusammenfasst und selbst keine Post enthält — etwa `[Gmail]` bei Gmail —, steht ausgegraut in der
Liste, sein Schalter aus und gesperrt: Der Server lässt ihn nicht öffnen, also gibt es nichts
abzurufen.

Die Liste nennt einen Ordner so, wie der Server ihn nennt. Der Posteingang und die anderen
Systemordner heißen wie in der Seitenleiste („Entwürfe“, „Papierkorb“), damit derselbe Ordner nicht
zwei Namen trägt.

#### Neuer Ordner

**Neuer Ordner** fragt nach einem Namen und danach, wohin der Ordner kommt: **Oberste Ebene** oder in
einen beliebigen Ordner, den der Server aufgelistet hat. Vorgewählt ist der Ort, den du auf diesem
Konto zuletzt gewählt hast, hier oder bei **Zum Ordner machen**; ein Server, dessen eigene Ordner
unter dem Posteingang liegen, ist damit einmal beantwortet. plMail legt den Ordner auf dem Server an,
damit er in jedem Mailprogramm erscheint, das dieses Konto liest, abonniert ihn und zeigt ihn in der
Seitenleiste wie die anderen Ordner des Kontos. Dort steht ein Ordner in dem Ordner, in dem er auf
dem Server liegt, auch im Posteingang, und einen Ordner mit Unterordnern kannst du für sich
zuklappen.

Du tippst einen Namen, nie einen Pfad. Wo die oberste Ebene liegt und welches Zeichen einen Ordner
von den Ordnern darin trennt, bestimmt der Server, und plMail fragt ihn: Bei den meisten Servern ist
die oberste Ebene ganz oben, und bei Servern, die alles unter dem Posteingang ablegen
(`INBOX.Name`), kommt ein Ordner der obersten Ebene ebenfalls dorthin, wo deine anderen
Mailprogramme ihn erwarten. Namen in jeder Schrift funktionieren, „Bücher“ oder „Café“. Liegt auf
dem Server schon ein Ordner dieses Namens, ist das kein Fehler: plMail nimmt ihn als angelegt.

Ein Name wird abgelehnt, bevor der Server gefragt wird, wenn er dort kein Ordner sein kann:

- er enthält das Trennzeichen des Servers — `/` bei den meisten Servern, `.` bei manchen. Ein
  Ordner „v1.2“ würde auf einem `.`-Server stillschweigend zu einem Ordner „2“ in einem Ordner „v1“;
- er enthält `*` oder `%`, die andere Mailprogramme nicht zuverlässig auflisten können, oder einen
  Zeilenumbruch;
- er heißt auf der obersten Ebene „INBOX“, was jeder Server für den Posteingang reserviert.

Klappt es, schließt sich der Dialog, die übliche Meldung unten am Bildschirm sagt es, und der Ordner
steht sofort in der Seitenleiste. Einen Namen, den der Server selbst ablehnt — einen, den er nicht
erlaubt, einen Ordner, den es beim Umbenennen schon gibt, ein Kontingent —, zeigt plMail mit den
Worten des Servers, und nichts ändert sich.

#### Umbenennen und löschen

Deine eigenen Ordner haben neben ihrem Schalter einen Stift (**Ordner … umbenennen**) und einen
Papierkorb (**Ordner … löschen**).

**Umbenennen** gibt dem Ordner einen neuen Namen an seinem Platz. Der Server benennt die Ordner darin mit
um, und plMail zieht sofort nach: Seine Mail bleibt, wo sie war, und sein Label in der Seitenleiste
behält alles, was darunter abgelegt ist, unter dem neuen Namen. Ein Label, das ein Ordner auf einem
deiner anderen Konten mitbenutzt, wird von hier aus nicht umbenannt, denn es ist auch der Name jenes
Ordners; der umbenannte Ordner bekommt stattdessen ein Label mit seinem neuen Namen. Manche Server
geben einem umbenannten Ordner eine neue Identität, deshalb synchronisiert plMail das Konto gleich
danach.

**Löschen** entfernt einen Ordner vom Server, und nur einen leeren: keine Mail darin, weder in plMail
noch auf dem Server, und keine Ordner darin. Alles andere wird mit Begründung abgelehnt — verschiebe
die Mail oder die Ordner zuerst. Einen Ordner zu löschen löscht nie Mail. Sein Label verschwindet
mit ihm, wenn sonst nichts mehr an dem Label hängt.

Posteingang, **Gesendet**, **Entwürfe**, **Papierkorb**, **Spam** und **Archiv** haben keinen der
beiden Knöpfe. plMail benennt sie nie um und löscht sie nie: Deine anderen Mailprogramme und plMails
eigenes Senden, Archivieren und die Spam-Behandlung finden sie über ihren Namen oder über die Rolle,
die der Server ihnen gibt, und in einen umbenannten Gesendet-Ordner legt niemand mehr etwas ab.

Ein Ordner, den du in einem anderen Mailprogramm anlegst, umbenennst oder löschst, erscheint hier
nach der nächsten Synchronisierung. Ein anderswo umbenannter Ordner behält seine Mail und, sofern
kein anderes Konto es mitbenutzt, sein Label, unter dem neuen Namen.

## Absendeadressen

**Einstellungen → Aliase** listet die Adressen auf, unter denen jedes Konto sendet und
empfängt. **Vom Anbieter aktualisieren** fragt das Konto, was es kennt; **Hinzufügen** nimmt
eine, die du selbst tippst.

Jede Adresse ist **Primär**, aktiv oder deaktiviert. Die primäre ist der Standardabsender für
dieses Konto und lässt sich weder deaktivieren noch entfernen — mach zuerst eine andere zur
primären, was sie herabstuft. Deaktivierte Adressen bleiben auf der Liste und werden im
Schreibfenster nicht mehr angeboten.

Die **From**-Auswahl im Schreibfenster listet Konten und Aliase gemeinsam auf, sodass das Senden
unter einer Aliasadresse eine Wahl ist und nicht zwei.

Eine **Antwort** öffnet sich mit der Adresse, an die die Mail gerichtet war. Was für einen Alias
ankam, wird von diesem Alias beantwortet, ohne dass du ihn auswählst; eine Mail, die keine Adresse
des Kontos nennt — eine Liste, ein Bcc, von dem der Server keine Spur gelassen hat — wird von der
primären beantwortet. Antwortest du auf eine Mail, die du selbst geschickt hast, bleibt die
Adresse, von der du sie geschickt hast. Die Auswahl ist weiterhin da, um das zu ändern.

**Antworten von** unter jedem Konto ändert das: **Die Standardadresse** öffnet jede Antwort mit der
primären Adresse des Kontos, wie Gmails „Immer von Standardadresse antworten“. Das ist für eine
Adresse, die dein Anbieter noch führt, von der du aber nicht mehr sendest — etwa eine reine
Weiterleitungsadresse —, und die du trotzdem in der From-Auswahl behalten willst, für die seltene
Mail, die du absichtlich von ihr schickst. Antwortest du auf eine Mail, die du selbst geschickt
hast, bleibt es bei der Adresse, von der du sie geschickt hast, denn die hast du selbst gewählt.

### Der Name, unter dem eine Adresse sendet

Unter jeder Adresse steht ein Feld für den **Absendernamen**: das, was die Empfängerin neben der
Adresse sieht. Bleibt es leer, sendet die Adresse unter dem Namen des Kontos, und genau den zeigt
das Feld ausgegraut. Eine Familienadresse in einem privaten Konto kann „Herr und Frau Schmidt“
heißen, während das Konto „Jan Schmidt“ bleibt. Die From-Auswahl zeigt denselben Namen, mit dem die
Mail hinausgeht.

Eine Adresse kann unter **mehreren Namen** senden. Gib unter dem Absendernamen einen weiteren in
**Weiterer Name…** ein und drück **Name hinzufügen**: Die From-Auswahl listet die Adresse dann einmal pro
Name, und die Mail geht unter dem hinaus, den du gewählt hast — heute „A“, morgen „Arnaud“, ohne
etwas umzubenennen. Ein Entwurf merkt sich den Namen, unter dem er geschrieben wurde. Die Namen
teilen sich Signatur, Standard-Bcc und Lesebestätigung der Adresse, denn die gehören zur Adresse.
Ändere einen Namen in seinem Feld und speichere ihn, oder entferne ihn mit dem Kreuz; bis zu zehn
pro Adresse. Apps sehen jeden Namen als eigene Identität, sodass auch ihre Absenderauswahl sie
listet.

### Catch-all-Domains

Wenn dein Anbieter **jede** Adresse einer Domain in dieses Postfach zustellt, trag die Domain unter
**Catch-all-Domains** ein. plMail behandelt dann jede Adresse dieser Domain beim Antworten als
deine: Eine Antwort auf eine Mail an `irgendwas@example.com` geht von `irgendwas@example.com` aus,
mit dem Namen und der Signatur des Kontos, und in deinem eigenen „Allen antworten“ stehst du nicht
selbst. Eine Termineinladung an eine solche Adresse ist deine, und deine Antwort geht von ihr aus
zurück. Du musst vorher keinen Alias anlegen, und an eingehender Mail ändert sich nichts.

**Nicht jede Adresse der Domain gilt als du.** Ein Catch-all fängt auf, was kein eigenes Postfach
hat, und auf einer Familien- oder Firmendomain haben andere eines: `anna@example.com` liegt auf
deiner Catch-all-Domain und ist jemand anderes. Eine Adresse zählt deshalb nur bei einer Mail als
deine, mit der sie dich erreicht hat — die Adresse, an die dein Server sie laut seinem Vermerk
zugestellt hat, oder, wenn der Server keinen hinterlassen hat, die Adressen dieser Domain in An und
Cc. Anna bleibt in deinem „Allen antworten“, ihre Mail wird an sie beantwortet und nicht als sie,
und eine Einladung, die sie nennt, wird dir nicht angeboten. Nennt eine Mail euch beide und trägt
keinen Zustellvermerk, kann plMail nicht unterscheiden, welche deine war, und behandelt beide als
dich.

Auch eine **neue Nachricht** kann von einer solchen Adresse ausgehen: Ganz unten in der
From-Auswahl nimmt **Andere Adresse für …** den Teil vor dem `@` entgegen, mit der Domain daneben
(eine Liste, wenn das Konto mehrere hat), und **Verwenden** macht sie zum Absender. Sie unterschreibt mit
der Signatur des Kontos und sendet unter seinem Namen, wie eine Antwort von einer solchen Adresse,
und ein Entwurf behält sie, wenn du ihn wieder öffnest.

Zwei Dinge tut es nicht. Es gilt für genau eine Domain — `example.com` deckt `mail.example.com`
nicht ab. Und für Gmail- und Outlook-Konten wird es nicht angeboten, denn die
senden nur über Adressen, die der Anbieter selbst kennt, und schreiben jede andere um oder lehnen
sie ab. plMail prüft nicht, ob die Domain wirklich ein Catch-all ist oder ob dein Anbieter dich von
dort senden lässt: Das ist eine Sache zwischen dir und dem Anbieter, und ein falscher Eintrag zeigt
sich bei der ersten Antwort als abgelehnter oder umgeschriebener Absender.

Einen Vorbehalt nennt plMail auf der Seite selbst: **Outlook versendet unabhängig von deiner
Wahl hier immer über den primären Alias des Kontos.** Das ist Microsofts Verhalten, geändert
wird es in deinen Microsoft-Kontoeinstellungen und nicht hier.

### Gmail holt Mail für ein anderes Konto ab (Gmailify)

Gmail kann die Mail eines anderen Postfachs in deinen Gmail-Posteingang holen. Ist dieses andere
Postfach auch hier verbunden, kommt jede Nachricht zweimal bei plMail an: einmal über Gmail und
einmal über die eigene Synchronisierung des anderen Kontos. plMail kann das der Mail nicht ansehen,
also sagst du es: Wähle das Gmail-Konto unter **Empfängt Gmail auch Mail an …?** aus, und
zwar beim anderen Konto, wenn du es hinzufügst oder bearbeitest, oder auf dieser Seite. Es steht auf
**Nein**, solange du es nicht änderst, und erscheint erst, wenn ein Gmail-Konto verbunden ist.

Ist ein Gmail-Konto ausgewählt, legt plMail solche Mail unter dem anderen Konto ab und führt die
beiden Kopien zu einer zusammen, sodass eine Nachricht nur einmal in der Liste steht. Die
zusammengeführte Nachricht gehört weiter dem anderen Konto: Ihr IMAP-Ordner entscheidet, ob sie im
Posteingang, im Papierkorb oder in einem anderen Ordner liegt, egal was Gmail mit seiner eigenen
Kopie gemacht hat. Labels, die du ihr in Gmail gibst, erscheinen hier, und wenn du sie hier
archivierst, markierst oder labelst, geht das auch an Gmail.

Auf **Nein** zeigt jedes Konto alles, was in seinem eigenen Postfach liegt. Mail, die in beiden
liegt, erscheint zweimal.

**Ein Konto mit derselben Adresse wie dein Gmail-Konto.** Eine Adresse kann ein Postfach sein oder
nur der Name, mit dem du dich anmeldest. Bei so einem Konto lautet die Frage **Empfängt … auch Mail
an …?**

- Das Konto zeigt dieselbe Mail, die du in Gmail siehst, zum Beispiel weil sein Server
  `imap.gmail.com` ist. Es ist das Gmail-Postfach ein zweites Mal: Wähle das Gmail-Konto aus.
- Das Konto hat eigene Mail oder gar keine, wie iCloud, wenn deine Apple-ID deine Gmail-Adresse
  ist. Es ist ein anderes Postfach: Lass es auf **Nein**. Sonst würde deine Gmail-Mail darunter
  abgelegt.

**Mail, die schon doppelt da ist,** bleibt doppelt, wenn du ein Gmail-Konto auswählst, bis du auf
dieser Seite **Jetzt zusammenführen** drückst. Das läuft im Hintergrund und erscheint bei den
anderen Hintergrundaufgaben. Jede Nachricht, die beide Konten zeigen, bleibt beim anderen Konto und
verschwindet in plMail aus dem Gmail-Konto; bei Gmail wird nichts gelöscht. In beiden bleiben:
angepinnte und zurückgestellte Mail, Mail, die du verschickt hast, Mail, die eines der beiden Konten
dem anderen geschrieben hat, und Mail, die unter ihren Empfängern auch die Gmail-Adresse nennt.

**Gmails Mail liegt unter dem falschen Konto.** Steht das andere Konto auf **Nein**, sagt diese
Seite, wie viele seiner Nachrichten nur aus Gmail kamen, und **Zu Gmail verschieben** gibt sie im
Hintergrund dem Gmail-Konto zurück. Pins, Zurückstellungen und Tabs bleiben erhalten, und bei Gmail
ändert sich nichts. Mail, die das Konto selbst abgerufen hat, bleibt unberührt.

**Stellst du es wieder auf Nein,** gilt das für Mail, die danach ankommt. Außerdem folgen die eigenen
Kopien des anderen Kontos Gmail nicht mehr: Sie verlieren die Labels, die Gmail ihnen gegeben hat,
und was du an ihnen änderst, geht nicht mehr an Gmail. Die Mail selbst bleibt, wo ihr IMAP-Ordner
sie hat. Das läuft im Hintergrund und kann ein paar Minuten dauern. Mail, die Gmail unter dem anderen
Konto abgelegt hat und die dessen Server nie hatte, bleibt, wie sie ist, und folgt weiter Gmail,
denn nur dort gibt es sie.

Eine Nachricht, die per Bcc an die andere Adresse ging, nennt niemanden, sieht deshalb wie eigene
Mail des Gmail-Kontos aus und liegt in beiden Konten. Mailinglisten und Newsletter kommen oft so an.
Beende das Abholen in Gmail (Einstellungen → Konten → E-Mails von anderen Konten abrufen), dann hören
auch diese Doppelten auf.

**Update auf v0.5.0.** Vorher hat plMail aus den Adressen geraten, und ein Schalter am Gmail-Konto
hat das ausgeschaltet. Konten, deren Mail dein Gmail-Konto schon abgelegt hat, stellt das Update auf
dieses Gmail-Konto, außer dessen Schalter war aus. Holen mehrere Gmail-Konten für ein Konto ab oder
zwei füreinander, bleibt eine Verknüpfung: die mit mehr Mail. Neue Mail der anderen erscheint
doppelt, ebenso die eines Gmail-Kontos, das noch nichts abgeholt hatte. Eines mit derselben Adresse wie das Gmail-Konto
und ohne Mail auf dem eigenen Server bleibt auf **Nein**. Das Update verschiebt keine Mail: Was
vorher unter dem falschen Konto abgelegt wurde, bleibt dort, bis du **Zu Gmail verschieben** drückst.

**Mail, die Gmail vor v0.3.9 verschoben hat.** Frühere Versionen haben die Kopie des anderen
Kontos dorthin verschoben, wohin Gmail seine eigene verschoben hat. Mail, die in Gmail gelöscht
oder archiviert wurde, stand in plMail im Papierkorb oder im Archiv, obwohl der IMAP-Server sie
noch im Posteingang hatte. Um diese Mail dorthin zurückzulegen, wo ihr IMAP-Ordner sie hat, führt
ein Administrator aus:

```bash
php bin/console app:backfill gmailify-placement
```

Führe es aus, wenn die Worker ruhig sind. Eine Verschiebung, die du in plMail machst, ändert erst
die Labels und einen Moment später den IMAP-Ordner, und eine Nachricht, die genau dazwischen
erwischt wird, ginge kurz in ihren alten Ordner zurück. Mail, die frühere Versionen entfernt
haben, weil Gmail sie aus seinem Papierkorb geleert hatte, holt das nicht zurück. Die
IMAP-Synchronisierung holt nur Mail, die neuer ist als das, was sie schon hat.

### Was jede Adresse standardmäßig tut

Zwei Einstellungen hängen an der Aliasliste statt am Konto, denn sie sind Eigenschaften der
Adresse, die andere zu sehen bekommen, und nicht des Postfachs, in dem sie wohnt.

**Standards fürs Verfassen**, unter **Einstellungen → Lesen & Schreiben → Verfassen**, trägt drei
Einstellungen je Konto und listet unter **Adressen, die abweichen** die Adressen, die sie anders
setzen. Die erste ist, was diese Adresse tut, wenn ein Absender darüber informiert
werden will, dass seine Mail gelesen wurde. Die Vorgabe ist **Nie senden**, und es lohnt sich, das
zu verstehen, bevor man daran dreht — siehe den Abschnitt *Lesebestätigungen* unter [Mail](mail.md).
Die zweite ist **Immer Bcc an**, die Adressen, an die jede Mail von diesem Konto in Kopie geht —
siehe [Immer Bcc an](mail.md#immer-bcc-an). Die dritte ist **Antwort an**, wohin Antworten auf die
Mail dieses Kontos gehen — siehe [Antwort an](mail.md#antwort-an).

**Einstellungen → Signaturen** ist ein eigener Abschnitt. Das Konto hat eine Signatur, und jede
seiner Adressen kann sie entweder erben, ersetzen oder bewusst ohne Signatur senden. Die drei
Zustände und was das Schreibfenster daraus macht, stehen unter [Verfassen](mail.md#signatur).

## Wo du weiterliest

- [IMAP und SMTP](../providers/imap-smtp.md), [Google](../providers/google.md),
  [Microsoft](../providers/microsoft.md) — die genaue Einrichtung auf Anbieterseite.
- [Zustand der Konten](health.md) — was kaputt ist und welche Reparaturen deine Mail behalten.
- [Mail-Ingest](../internals/mail-ingest.md) — was ein Synchronisierungslauf tatsächlich tut.
- [Konfigurationsreferenz](../install/configuration.md) — `APP_PUBLIC_URL`, die OAuth-Variablen
  und die für Pub/Sub.
- [Fehlersuche](../install/troubleshooting.md) — wenn keine Mail mehr ankommt.

## Fallstricke

**Die Liste umzusortieren ändert nicht mehr, aus welchem Konto du sendest.** Früher war das so,
und eine von einer älteren Version aktualisierte Installation behält das Konto, das im Moment der
Aktualisierung an erster Stelle stand. Geht das Schreibfenster von der falschen Adresse aus, hilft
**Als primär festlegen** beim richtigen Konto — es nach oben zu ziehen tut es nicht.

**Eine tote Anmeldung heißt nicht, dass das Konto neu hinzugefügt werden muss.** Das kaputte Konto
zu löschen und neu anzulegen ist der Reflex, und er kostet dich jede daraus synchronisierte
Nachricht. **Einstellungen → Zustand der Konten** bietet ein erneutes Verbinden, das das Postfach
behält; siehe [Zustand der Konten](health.md).

**Ein großes Postfach braucht seine Zeit, bis es vollständig da ist.** plMail synchronisiert
alles, was das Konto hält; es gibt keine Einstellung, die das begrenzt. Die neueste Mail kommt
zuerst, der Rest folgt über die nächsten Läufe — ein eben hinzugefügtes Konto ist also lange
brauchbar, bevor es vollständig ist.

**Die Verbindung eines bestehenden Kontos zu testen braucht ein Passwort im Feld.** Ein leeres
Passwort bedeutet im Bearbeitungsformular „behalte das gespeicherte“, und der Test kann das
erst auflösen, wenn ihn die Konto-Id erreicht hat — sonst sagt er das, statt mit nichts zu
testen.

**Ein Konto zu entfernen löscht dessen synchronisierte Mail aus plMail.** Beim Anbieter wird
nichts entfernt, und das Konto erneut hinzuzufügen synchronisiert es von vorn.

**Auf Googles Zustimmungsseite lässt sich der Kalenderzugriff abwählen, während Mail erlaubt
wird.** Das Konto verbindet sich, Mail funktioniert, und es erscheinen keine Kalender. Die
Lösung ist, erneut zu verbinden und das Häkchen gesetzt zu lassen.

**Ein fehlgeschlagener Push ist kein Fehlerzustand.** Eine selbst gehostete Installation hat
womöglich überhaupt keine öffentlich erreichbare HTTPS-Adresse. Eine gescheiterte Registrierung
heißt „bleib beim Abrufen“, und der Durchlauf alle fünfzehn Minuten bleibt davon unberührt.

**Bei manchen Servern kommt ein in einem anderen Mailprogramm umbenannter Ordner als neuer Ordner
zurück.** plMail erkennt eine Umbenennung an der UIDVALIDITY des Ordners, die eine Umbenennung
behält. Stalwart 0.11 beantwortet STATUS mit einer anderen Zahl als der, die es beim Öffnen des
Ordners nennt; ein dort in einem anderen Programm umbenannter Ordner kommt deshalb als neuer Ordner
an, seine Mail wird erneut abgerufen, und der alte wird entfernt, sobald er drei Synchronisierungen
und einen Tag lang gefehlt hat. Eine Umbenennung in plMail betrifft das nicht.

**Welche Ordner Systemordner sind, entscheidet der Server, und nicht jeder Server sagt es.** Ein
Ordner, den der Server als Gesendet, Papierkorb, Spam, Entwürfe oder Archiv kennzeichnet, oder einer
mit einem bekannten Namen wie „Sent Items“ oder „Gesendet“, ist vor Umbenennen und Löschen
geschützt. Ein Ordner, dessen Namen plMail nicht kennt und den der Server nicht kennzeichnet —
Stalwarts „Junk Mail“ —, gilt als dein eigener.

**Ein Label umzubenennen oder zu löschen ändert keine Schlüsselwörter, die schon auf dem Server
liegen.** Die Mail eines umbenannten Labels behält das alte Schlüsselwort, und das Schlüsselwort
eines gelöschten Labels bleibt, wo es ist, in plMail wie in anderen Mailprogrammen. Setzt du das
umbenannte Label erneut, wird das neue Schlüsselwort geschrieben; das alte kannst du in einem anderen
Mailprogramm entfernen, was hier auch das alte Label abnimmt.

**Welche Schlüsselwörter andere Mailprogramme zeigen, entscheiden sie selbst.** Thunderbird zeigt
ein Schlüsselwort erst als Schlagwort, wenn es dort ein Schlagwort dieses Namens gibt; bis dahin
hängt es an der Nachricht, ist aber nicht zu sehen.

**Mail, die plMail nie synchronisiert hat, behält den alten Namen einer Outlook-Kategorie.** Eine
Umbenennung etikettiert die Nachrichten neu, die plMail hat; alles, was Exchange hat und plMail
nicht, trägt den alten Namen als einfachen Text, den Outlook ohne Farbe zeigt.

**Outlook-Kategorien folgen liest nur Änderungen.** Mail, die beim Eintreffen hier schon eine
Kategorie in Outlook hatte, hat dieses Label; eine Kategorie, die in Outlook vor dem Einschalten an
Mail gesetzt wurde, die schon hier war, wird danach nicht nachgeholt. Setz das Label in plMail, oder
nimm die Kategorie in Outlook ab und setz sie wieder.

**Eine Nachricht, die du in einem anderen Mailprogramm in einen ausgeschalteten Ordner verschiebst,
sieht für plMail aus wie eine, die das Konto verlassen hat.** Die Prüfung, die anderswo gelöschte
Mail aus plMail verschwinden lässt, schaut nur in die eingeschalteten Ordner; eine Nachricht, die
anderswo in einen Ordner abgelegt wird, den plMail nicht abruft, verschwindet deshalb hier, obwohl
sie auf dem Server noch existiert. Das ist genau, was der Schalter verspricht, und es geht nichts
verloren: Schalte den Ordner ein, und plMail ruft die Nachricht wieder ab. Verschiebst du in plMail
selbst, ist es anders — plMail weiß, wohin es die Nachricht gelegt hat, und behält seine Kopie.
