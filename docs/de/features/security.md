<!-- translated-from: features/security.md sha1:ba4f583eededf20fe795bf0c1831aa495c6697cc -->

# Sicherheit

Dein Postfach ist das Konto, das am meisten Schutz verdient: Wer es erreicht, kann bei allem
anderen, was dir gehört, das Passwort zurücksetzen, denn dort landen die Links dafür. plMail
sagt das auf der Seite selbst, und das hier ist, was es anbietet.

Alles hier liegt unter **Einstellungen → Sicherheit**, außer den App-Passwörtern, die einen
eigenen Abschnitt haben.

## Zwei-Faktor-Authentifizierung

Freiwillig, pro Benutzer, TOTP — der sechsstellige Code, den jede Authenticator-App erzeugt.
Der Einrichtungsassistent bietet ihn als Schritt an; **Zwei-Faktor-Authentifizierung
einrichten** in den Einstellungen tut später dasselbe.

Die Einrichtung sind drei Schritte, und die Seite führt hindurch:

1. Installiere eine Authenticator-App, falls du noch keine hast. Google Authenticator, Aegis,
   1Password und Bitwarden gehen alle.
2. Scanne den QR-Code. **Geht das Scannen nicht? Schlüssel eingeben** gibt dir den Schlüssel
   zum Abtippen.
3. Gib den sechsstelligen Code ein, den die App gerade anzeigt, und drücke **Bestätigen**.

Das Geheimnis ist nicht aktiv, bevor ein daraus erzeugter Code geprüft wurde. Eine auf halbem
Weg abgebrochene Einrichtung hinterlässt ein Konto, das sich weiterhin mit seinem Passwort
öffnet, und keines, in das niemand mehr hineinkommt. Ein abgelehnter Code erzeugt auch kein
neues Geheimnis — der QR-Code, den du eben gescannt hast, bleibt gültig, ein zweiter Versuch
geht also gegen denselben Eintrag.

plMail toleriert fünfzehn Sekunden Uhrabweichung in beide Richtungen. Es läuft auf Heimservern
und NAS-Geräten, wo eine abgedriftete Uhr ein ganz gewöhnlicher Dienstag ist, und der Fehler,
den sie verursacht — „mein Code ist immer falsch“ —, ist von außen nahezu nicht zu
diagnostizieren.

Der Eintrag erscheint in deiner Authenticator-App unter **plMail**, beschriftet mit deiner
Adresse.

Das Codeformular hat sein eigenes Limit: fünf Versuche je fünfzehn Minuten, gebunden an das
Konto. Das ist bewusst enger als beim Passwortformular. Wenn das Codeformular erreichbar ist,
wurde das Passwort bereits angenommen; wer also ein gestohlenes Passwort hat, steht mit sechs
Ziffern vor dem Postfach, und eine Million ist gegen ein ungedrosseltes Formular keine große
Zahl.

## Wiederherstellungscodes

Die bestätigte Einrichtung erzeugt **acht** Wiederherstellungscodes, jeder aus vier durch
Bindestriche getrennten Hex-Gruppen, jeder einmal verwendbar. Sie werden genau einmal angezeigt
— gespeichert werden nur ihre Prüfsummen, es gibt also keine Ansicht, die sie erneut zeigen
könnte. Bewahre sie dort auf, wo du ohne dein Telefon herankommst: in einem Passwortmanager
oder auf Papier in einer Schublade.

Der Abschnitt Sicherheit zeigt, wie viele unbenutzt sind. **Neue Codes erzeugen** ersetzt den
ganzen Satz, alles, was du vorher notiert hattest, funktioniert dann nicht mehr.

Ein Wiederherstellungscode weist den Besitz genauso nach wie ein lebender Code, er genügt also,
um 2FA auszuschalten oder den Satz neu zu erzeugen. Er wird dabei verbraucht, ein
durchgesickerter lässt sich also nicht für eine zweite Handlung wiederverwenden.

## Ausschalten

**Ausschalten** verlangt einen aktuellen Code oder einen unbenutzten Wiederherstellungscode.
Wer an einer unversperrten Sitzung sitzt, soll den zweiten Faktor nicht vom Konto reißen
können, ohne den zweiten Faktor zu haben.

Das Ausschalten löscht deine Wiederherstellungscodes und beendet das Vertrauen in jedes
gemerkte Gerät.

## Gemerkte Geräte

Das Codeformular bietet **Auf diesem Gerät nicht mehr fragen** an. Ein Häkchen dort überspringt
die Abfrage auf diesem Gerät für **30 Tage**, jeweils bei Benutzung erneuert.

Jedes gemerkte Gerät steht in den Einstellungen mit einer Bezeichnung, die plMail aus dem
Browser ableitet — „Firefox unter macOS“ —, dazu wann es zuletzt benutzt wurde, von welcher
Adresse aus, und wann das Vertrauen abläuft. **Widerrufen** wirft eines heraus; **Alle gemerkten
Geräte widerrufen** wirft alle heraus, dieses eingeschlossen.

Ein Widerruf greift beim **allernächsten Request** dieses Geräts und nicht dann, wenn ein
Cookie zufällig abläuft. Das ist der Grund, warum die Erlaubnis eine Datenbankzeile ist und
kein signiertes Cookie: Der übliche Ansatz packt die ganze Erlaubnis in ein JWT, das zustandslos
und schnell ist und sich **nicht** zurücknehmen lässt — ein gestohlenes Cookie bleibt seine
volle Lebensdauer gültig, und der einzige Widerruf, den es gibt, ist, sämtliche Geräte des
Benutzers auf einmal zu entwerten. Hier ist das Cookie ein undurchsichtiges 32-Byte-Geheimnis,
gespeichert wird nur ein SHA-256 davon, und ein Gerät zu widerrufen ist eine Zeile.

Das Gerät zu widerrufen, an dem du gerade sitzt, löscht auch dessen Cookie, damit der Browser
aufhört, ein Geheimnis vorzuzeigen, das nie wieder anerkannt wird.

Eine **neue** Einrichtung zu bestätigen widerruft ebenfalls jedes gemerkte Gerät, und zwar mit
der Begründung, dass ein unter dem alten Geheimnis vertrautes Gerät die Abfrage sonst weiterhin
überspringen würde.

## Anmelden

Das Anmeldeformular drosselt bei fünf Versuchen je fünfzehn Minuten und Adresse, mit einer
lockereren Absicherung je Herkunftsadresse für jemanden, der ein Passwort über viele Konten
streut — lockerer, damit ein Haushalt hinter einer NAT-Adresse sich nicht selbst aussperrt. Eine
dritte Grenze zählt je Konto, egal von welcher Adresse: zwanzig Fehlversuche in fünfzehn Minuten,
damit auch das Raten von vielen Adressen zugleich aufhört. Die kann auch jemand anderes für dich
aufbrauchen, deshalb liegt sie weit über dem, was du beim Vertippen je erreichst.

**Angemeldet bleiben** stellt ein Cookie mit 60 Tagen Lebensdauer aus. Worauf es verweist, liegt
auf dem Server, ein Eintrag pro Gerät: Abmelden beendet den dieses Geräts, und eine
Passwortänderung beendet jeden, der je ausgestellt wurde. Es geht **nicht** am zweiten Faktor
vorbei: Eine gemerkte Sitzung wird trotzdem nach einem Code gefragt.

Es gibt keine Sitzungsliste und keinen Knopf „überall abmelden“. Was plMail zurücknehmen kann,
ist ein gemerktes Gerät, ein App-Passwort oder — durch eine Passwortänderung — jedes
Angemeldet-bleiben-Cookie auf einmal.

**Dein Passwort verlässt den Browser nicht.** Bevor etwas gesendet wird, streckt das
Anmeldeformular es (PBKDF2-SHA256, 600 000 Runden) und schickt nur das Ergebnis; der Server prüft
das und sieht das Passwort selbst nie. Daran hängt die Ende-zu-Ende-Verschlüsselung: Deine
Schlüssel werden mit demselben Passwort entsperrt — ein Server, der es nie sieht, kann sie auch
nicht entsperren. Dafür wird JavaScript gebraucht, und das Anmeldeformular sagt es, wenn es
fehlt. Auf einer Installation, die über reines `http://` erreicht wird, schaltet der Browser seine
eigene Kryptografie ab; das Strecken dauert dann ein bis zwei Sekunden statt eines Augenblicks.

Bei der ersten Anmeldung nach diesem Update schickt das Formular dein Passwort ein letztes Mal mit,
damit der gespeicherte Hash umgestellt werden kann. Diese Anmeldung beendet einmalig deine anderen
Sitzungen — siehe *Fallstricke*.

**Anmelden ist nicht Entsperren.** Nur eine Anmeldung über dieses Formular entsperrt deine
Verschlüsselungsschlüssel gleich mit. Eine Sitzung, die **Angemeldet bleiben** oder Single Sign-on
geöffnet hat, fragt bei der Anmeldung nichts; das Erste, was die Schlüssel braucht, fragt einmal nach
deinem Passwort — oder, bei einem Konto, das sich nur über Single Sign-on anmeldet, nach deiner
Verschlüsselungs-Passphrase. Siehe [Verschlüsselung](encryption.md#du-entsperrst-einmal).

**Passwort vergessen?** steht im Anmeldeformular, wenn die Administration Systemmail eingerichtet
hat. Gib deine Adresse ein, und gibt es dazu ein Konto, kommt vom Absender der Installation ein Link,
um ein neues Passwort zu wählen. Die Seite antwortet gleich, was immer du eingibst, man kann damit
also nicht herausfinden, wer hier ein Konto hat, und sie schickt höchstens drei Links pro Stunde an
eine Adresse. Ein Link gilt einmal, eine Stunde lang. Wählst du darüber ein Passwort, wirst du auf
jedem Gerät abgemeldet, das dich angemeldet hielt; dein zweiter Faktor wird bei der nächsten
Anmeldung weiter abgefragt. Ohne Systemmail gibt es keinen Link im Formular: Frag deine
Administration, die dir einen senden oder für dich kopieren kann.

### Ein Passwort, das jemand anderes gewählt hat

Wenn eine Administratorin dein Konto mit einem Passwort anlegt oder dir mit `app:user:password`
eines setzt, kennt sie es. Deshalb gilt es nur einmal: Direkt nach der Anmeldung wirst du gebeten, ein eigenes
zu wählen, und plMail zeigt bis dahin nichts anderes. Deine Mail-Programme und die Handy-App
synchronisieren in der Zeit weiter — App-Passwörter sind eigene Zugangsdaten.

## Dein Passwort ändern

**Einstellungen → Sicherheit → Passwort**. Gefragt wird nach deinem aktuellen Passwort, dann
zweimal nach dem neuen, und das neue braucht mindestens zwölf Zeichen — dieselbe Untergrenze, die
das Anlege-Formular einer Administratorin anwendet, weil es dieselbe Frage ist. Keines der beiden
Passwörter wird gesendet: Der Browser prüft die Länge und dass beide Felder übereinstimmen, streckt
beide und schickt die Ergebnisse.

Nach dem aktuellen Passwort zu fragen ist keine Formsache. Angemeldet zu sein ist kein Beweis, dass
du selbst an der Tastatur sitzt: Ein offener Bildschirm ist der ganze Angriff, und ohne diese Prüfung
könnte jemand im Vorbeigehen das Konto übernehmen, statt es nur zu lesen. Aus demselben Grund fragt
das Abschalten der Zwei-Faktor-Authentifizierung nach einem Code, obwohl du längst angemeldet bist.

Eine Passwortänderung beendet überall jedes **Angemeldet bleiben**-Cookie, das je für dich
ausgestellt wurde, denn jedes ist an das Passwort gebunden, unter dem es ausgestellt wurde. Der
Browser, an dem du gerade sitzt, behält seine Sitzung. Damit ist eine Passwortänderung das, was
plMail einem „überall abmelden“ am nächsten kommt, und der richtige Zug, wenn ein Gerät
abhandenkommt.

**Niemand sonst kann es für dich wählen.** Das Benutzerformular einer Administratorin hat für ein
bestehendes Konto absichtlich kein Passwortfeld — siehe [Administration](admin.md#benutzer). Hast
du das Passwort vergessen, nimm **Passwort vergessen?** oder bitte die Administration um einen Link
zum Zurücksetzen, und wähle das neue selbst. Geht beides nicht, führt jemand mit einer Shell auf dem
Host `app:user:password` aus.

## App-Passwörter

Eine Mail-App eines Drittanbieters kann keinen sechsstelligen Code vorzeigen, also bekommt sie
eigene Zugangsdaten. **Einstellungen → App-Passwörter → Erzeugen** erstellt eines, benannt nach
dem, was du gerade verbindest — der Platzhalter schlägt *iPhone — Sterna* vor.

Das Geheimnis sieht aus wie `plmail_` gefolgt von 64 Hex-Zeichen und wird **einmal** angezeigt,
in der Antwort, die es erzeugt hat. Gespeichert wird nur eine SHA-256-Prüfsumme, dazu die
ersten sechs Zeichen, damit die Liste zeigen kann, welches welches ist. Wenn du es verpasst,
widerrufe es und erzeuge ein neues; es gibt nichts wiederherzustellen.

Jedes App-Passwort gilt für dich als Benutzer, nicht für ein Konto: Ein einziges Zugangsdatum
erreicht jedes Mail-Konto, das du verbunden hast. **Widerrufen** erledigt eines für sich, und
jede App, die es verwendet, wird sofort abgemeldet. Die Liste zeigt außerdem, wann jedes
zuletzt benutzt wurde, höchstens alle fünf Minuten aktualisiert — ein grobes Signal „kürzlich
aktiv“ und kein Prüfprotokoll.

**Gerät koppeln** im selben Abschnitt ist die Abkürzung: Es zeigt einen QR-Code, den eine
plMail-App scannt und gegen ein eigenes App-Passwort tauscht. Der Code funktioniert einmal,
läuft in zwei Minuten ab und enthält selbst keine Zugangsdaten.

**Mit dem Browser anmelden** auf dem ersten Bildschirm der plMail-App macht dasselbe ohne zweiten
Bildschirm: Die App öffnet die Anmeldung dieses Servers in einem Browser-Tab, du meldest dich an wie
hier — mit zweitem Faktor oder Single Sign-on — und bestätigst das Gerät. Die App bekommt dann ihr
eigenes App-Passwort, so wie ein QR-Code es ihr gegeben hätte.

Wie du mit einem App-Passwort einen Client verbindest, steht unter [Andere
Clients](clients.md).

## Ausgesperrt

Das Telefon und die Wiederherstellungscodes zu verlieren ist behebbar, denn plMail läuft auf
Hardware, die dir gehört:

```
docker compose exec php php bin/console app:user:2fa-disable you@example.com
```

Das ist Administratorinnen und Administratoren bewusst **nicht** über die Weboberfläche
zugänglich. Wer aus einem Browser heraus den zweiten Faktor einer fremden Person entfernen
könnte, wäre ein zweiter Weg in jedes Postfach dieser Installation, erreichbar mit nichts als
einer gestohlenen Admin-Sitzung.

## Wo du weiterliest

- [Andere Clients](clients.md) — wofür ein App-Passwort da ist.
- [Sicherheitsmodell](../internals/security-model.md) — Verschlüsselung im Ruhezustand, die
  Geheimnisdatei, Token, und was ein öffentlicher Link erreicht.
- [Administration](admin.md) — was eine Administratorin oder ein Administrator einem fremden
  Konto antun kann und was nicht.
- [Fehlersuche](../install/troubleshooting.md) — wenn etwas dich nicht hereinlässt.

## Fallstricke

**Die erste Anmeldung nach dem Update meldet deine anderen Browser einmal ab.** Die Umstellung
ändert den gespeicherten Hash, und jede Sitzung und jedes **Angemeldet bleiben**-Cookie hängt an
diesem Hash. Melde dich auf jedem neu an; ein zweites Mal passiert das nicht.

**Ein Passwortmanager speichert das Passwort, nicht das, was gesendet wird.** Die Felder behalten,
was du getippt hast, und nur das gestreckte Ergebnis wird gesendet — für deinen Passwortmanager
ändert sich also nichts. Bietet einer doch einmal an, eine lange Folge aus Buchstaben und Ziffern zu
speichern, lehne ab: Das ist der gestreckte Wert, und mit ihm kommst du nicht hinein.

**Die Zwei-Faktor-Authentifizierung deckt `/jmap` nicht ab.** Sie kann es nicht: App-Passwörter
gibt es gerade deshalb, weil ein IMAP- oder JMAP-Client keine Möglichkeit hat, einen Code
vorzuzeigen. Einem Client den Zugang zu entziehen ist die Sache der App-Passwort-Liste und
nicht dieser Seite.

**2FA aus- und wieder einzuschalten stellt kein Vertrauen wieder her.** Sowohl das Ausschalten
als auch das Bestätigen einer neuen Einrichtung widerrufen jedes gemerkte Gerät, jede Maschine
wird also erneut nach einem Code gefragt — und genau das ist der Sinn, denn ein unter dem alten
Geheimnis vertrautes Gerät würde die Abfrage sonst unter dem neuen überspringen.

**Ein Wiederherstellungscode ist verbraucht, gleich ob die Handlung so gelingt, wie du es
meintest.** Er wird verbraucht, sobald er angenommen ist, ein vertippter Folgeschritt kostet
dich also einen Code.

**Neue Wiederherstellungscodes zu erzeugen entwertet den alten Satz sofort.** Hattest du ihn
aufgeschrieben, wirf das Papier in derselben Bewegung weg.

**Ein App-Passwort lässt sich kein zweites Mal anzeigen.** Nicht durch die Administration,
nicht aus der Datenbank, durch keine Ansicht. Die Abhilfe ist widerrufen und ein neues
erzeugen.

**Ein Kopplungscode lässt sich von einem abgelaufenen oder verbrauchten nicht unterscheiden.**
Alle drei antworten gleich, denn sie zu unterscheiden würde bestätigen, welche Codes einmal
echt gewesen sind.

**Die Administration kann dein Passwort oder deinen zweiten Faktor nicht aus dem Panel heraus
zurücksetzen.** Beides sind Konsolenoperationen, und das ist eine Entwurfsentscheidung und
keine fehlende Funktion. Dein eigenes Passwort zu ändern ist dagegen eine Browser-Operation und
steht immer nur dir offen.

**Eine Passwortänderung meldet deine anderen Browser ab, deine Mail-Programme aber nicht.**
App-Passwörter sind eigene Zugangsdaten und überleben sie — widerrufe sie unter **Einstellungen →
App-Passwörter**, wenn du das gemeint hast.

**Die Administration kann dein Konto abschalten, und das ist nicht dasselbe wie es zu entfernen.**
Dir bleibt alles; du kannst dich nur nicht anmelden, und das Anmeldeformular sagt dir das, sobald du
das richtige Passwort getippt hast. Wieder einschalten kann es nur die Administration — siehe
[Administration](admin.md#ein-konto-abschalten).
