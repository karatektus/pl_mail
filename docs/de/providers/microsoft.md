<!-- translated-from: providers/microsoft.md sha1:289bb9ba6ed3b0a8e33dc2f752525fdca0210d90 -->

# Microsoft

Postfächer von Outlook.com, Hotmail und Microsoft 365 erreichen plMail über **Microsoft Graph** und
eine Anwendung, die du im Azure-Portal registrierst. Einen IMAP-Weg gibt es für sie nicht, und das
ist Absicht: Exchange Online stuft IMAP, POP und SMTP im Conditional Access als
Legacy-Authentifizierung ein, IMAP mit OAuth ist damit in jedem Tenant mit Security Defaults rundweg
blockiert — und das ist die Voreinstellung für neue Tenants. Graph ist der einzige Weg, der überall
funktioniert, und der einzige, in den Microsoft noch investiert.

Die Registrierung ist einmalig, für die gesamte Installation, und sie deckt Mail *und* Kalender ab.
Sobald sie existiert, fügen Nutzerinnen und Nutzer ihre Konten unter **Einstellungen →
E-Mail-Konten** hinzu, ohne weitere Administration — siehe [Konten und Aliase](../features/accounts.md)
und [Verbundene Kalender](../features/calendar-sync.md).

## Die Anwendung registrieren

1. Öffne [portal.azure.com](https://portal.azure.com) und geh zu **Microsoft Entra ID → App
   registrations → New registration** (App-Registrierungen → Neue Registrierung). Gib ihr einen
   Namen; dieser Name ist das, was Nutzerinnen und Nutzer auf dem Zustimmungsbildschirm und in der
   Liste der verbundenen Anwendungen ihres Microsoft-Kontos sehen.
2. **Wähl, wer sich anmelden darf.** Das ist die Entscheidung, die zur Tenant-Einstellung in plMail
   passen muss, und der Abschnitt weiter unten sagt genau, welcher Wert zu welchem gehört.
   *„Accounts in any organizational directory and personal Microsoft accounts"* (Konten in einem
   beliebigen Organisationsverzeichnis und persönliche Microsoft-Konten) passt zur Voreinstellung
   `common`.
3. Setz die Plattform der **Redirect URI** (Umleitungs-URI) auf **Web** und füg die Adresse ein, die
   plMail dir zeigt:

   ```
   https://your-domain/oauth/microsoft/callback
   ```

   Das ist die Route `/oauth/{provider}/callback` mit `microsoft` als Provider.
   **Admin → Integrationen → Mail-Anmeldung → Microsoft-Mail-Anmeldung** zeigt die exakte URI für
   deine Installation samt Kopierknopf, und die Einrichtung zeigt dieselbe. Füg sie ein, statt sie zu
   tippen: Microsoft vergleicht sie exakt, und sie lässt sich später nicht mehr ändern, ohne jede
   bereits dagegen autorisierte Verbindung zu zerbrechen.
4. Kopier nach dem Registrieren die **Application (client) ID** (Anwendungs-ID (Client)) von der
   Übersichtsseite.
5. Erstell unter **Certificates & secrets** (Zertifikate & Geheimnisse) ein Client-Secret und kopier
   sofort dessen **Value** (Wert) — nicht dessen ID. Azure zeigt den Wert einmal und nie wieder.
6. Füg unter **API permissions** (API-Berechtigungen) die unten aufgeführten delegierten
   Microsoft-Graph-Berechtigungen hinzu.

Client-ID und Secret gehören entweder unter **Admin → Integrationen → Mail-Anmeldung →
Microsoft-Mail-Anmeldung**, was sie in der Datenbank speichert, oder in `MICROSOFT_OAUTH_CLIENT_ID`
und `MICROSOFT_OAUTH_CLIENT_SECRET` in der Umgebung. Ein gespeicherter Wert gewinnt gegen die
Umgebung, und nur dann, wenn er wirklich gesetzt ist, eine bereits über die Umgebung konfigurierte
Installation läuft also unangetastet weiter. Siehe die
[Konfigurationsreferenz](../install/configuration.md).

## Die delegierten Berechtigungen, und wofür jede da ist

Alle diese sind **delegierte** Microsoft-Graph-Berechtigungen — plMail handelt als die angemeldete
Person und nie als die Anwendung. plMail fragt sie bei der Zustimmung als Satz an, und Microsoft
stimmt dem Satz als Ganzem zu; anders als bei Google gibt es keine Teilerteilung zu behandeln.

| Berechtigung | Wofür sie da ist |
|---|---|
| `offline_access` | Liefert ein Refresh-Token. Ohne sie funktioniert die Verbindung bis zum Ablauf des ersten Access-Tokens und hört dann auf. |
| `openid`, `email`, `profile` | Identifizieren das angemeldete Konto, wonach plMail das Konto benennt. |
| `User.Read` | Liest `/me`. Es ist das Erste, was `app:graph:diagnose` prüft, denn eine funktionierende Identität bei ansonsten scheiterndem Rest lokalisiert das Problem beim Postfach statt bei den Zugangsdaten. |
| `Mail.ReadWrite` | Ordner, Nachrichten, Anhänge, Markierungen, Verschieben und Löschen — die Mail-Synchronisation selbst. |
| `Mail.Send` | Senden. In Graphs Modell vom Obigen getrennt, muss also getrennt hinzugefügt werden. |
| `MailboxSettings.ReadWrite` | Master-Kategorien, unter `/me/outlook/masterCategories`. Diese sind **nicht** von `Mail.ReadWrite` abgedeckt: Sie liegen unter der Outlook-Ressource für Benutzereinstellungen und liefern ohne diese Berechtigung `ErrorAccessDenied`. ReadWrite statt Read, weil plMail Kategoriedefinitionen anlegt, wenn ein Label gespiegelt wird. |
| `Calendars.ReadWrite` | Kalender auf demselben Konto, lesend und schreibend. |
| `Contacts.ReadWrite` | Outlook-Kontakte auf demselben Konto, lesend und schreibend: Jeder Kontaktordner ist ein Adressbuch. |
| `Tasks.ReadWrite` | Microsoft-To-Do-Listen auf demselben Konto, lesend und schreibend. Wird verlangt, wenn der Schalter **Aufgaben** des Kontos an ist. |
| `SMTP.Send` (Office 365 Exchange Online) | Optional. Senden über den SMTP-Server von Outlook statt über Graph, für ein Konto, bei dem **Über SMTP senden** eingeschaltet wird. Siehe [unten](#über-smtp-senden-statt-über-graph). |

Zwei davon lohnen ein genaueres Verständnis, bevor du dich entscheidest, eine wegzulassen.

**Ohne `MailboxSettings.ReadWrite` ist Mail vollkommen gesund und Kategorien sind es nicht.** Ordner,
Nachrichten, Anhänge und das Senden funktionieren alle; Kategorien hören in beiden Richtungen auf
sich abzugleichen, Labels ohne Ordner dahinter tauchen also nie in Outlook auf und Outlooks
Kategorien nie in plMail. `app:graph:diagnose` meldet genau das als Warnung statt als Fehler, weil es
ein realer und überlebensfähiger Zustand ist.

**Ohne `Calendars.ReadWrite` funktioniert Mail weiter, und die Kalender erscheinen einfach nicht.**
Das sind die gesamten Kosten, und das sagt auch der Admin-Bildschirm: *„Hier ist nichts einzurichten.
Ergänze die delegierte Berechtigung Calendars.ReadWrite in dieser App-Registrierung — die Kalender
kommen dann mit derselben Anmeldung wie die E-Mails."*

### Kalender hängen an derselben Anmeldung wie Mail

Es gibt keine getrennte Kalenderverbindung zu aktivieren, keine zweite Anwendung und keinen zweiten
Zustimmungsbildschirm. `Calendars.ReadWrite` wird auf derselben Berechtigung angefragt wie die
Mail-Berechtigungen, du setzt als Administrator also ein weiteres Häkchen in dieser App-Registrierung
und hast sonst nirgends etwas einzurichten. Lesend und schreibend statt nur lesend, weil ein in
plMail bearbeiteter Termin nach Outlook zurückgeschrieben wird, und das heißt Anlegen, Ändern und
Löschen auf Microsofts Seite.

Erscheinen für eine Person keine Kalender, sagt plMail unter **Einstellungen → Kalender**, welche der
möglichen Ursachen es ist: Die Berechtigung kann in der App-Registrierung fehlen, oder das Konto hat
schlicht keine Kalender.

### Kontakte hängen ebenfalls an derselben Anmeldung

`Contacts.ReadWrite` reist auf derselben Freigabe. Ein mit plMail verbundenes Microsoft-Konto bringt
seine Outlook-Kontakte mit: Jeder Kontaktordner erscheint als Adressbuch unter **Kontakte**,
Outlooks Kategorien werden zu Schlagwörtern, und eine Änderung in plMail wird zurückgeschrieben.
Siehe [Kontakte](../features/contacts.md).

Outlooks Kontakt hat feste Plätze, wo plMail Listen hat: drei E-Mail-Adressen, zwei geschäftliche und
zwei private Nummern und eine Mobilnummer, je eine private, geschäftliche und sonstige Anschrift,
einen Ehepartner (oder Partner), einen Vorgesetzten, eine Assistenz und die Namen der Kinder, eine
Website (die geschäftliche, wenn es eine gibt), drei Chat-Adressen und einen Geburtstag. plMail
füllt diese Plätze, die primären zuerst. Ein Eintrag darüber hinaus — eine vierte E-Mail-Adresse,
ein zweiter Partner — wird nicht gesendet und bleibt nur in plMail, bis sich der Kontakt das nächste
Mal in Outlook ändert; dann kommt Outlooks Fassung zurück. Für weitere Daten (einen Jahrestag), einen
phonetischen zweiten Vornamen und eigene Felder hat Outlook gar keinen Platz; sie bleiben in plMail.
Seine Chat-Adressen tragen keinen Dienst: Eine SIP-Adresse kommt als SIP zurück, jede andere als
„Andere“.

Fotos gehen in beide Richtungen, mit einer Ausnahme: Microsoft Graph kann das Foto eines
Outlook-Kontakts ersetzen, aber nicht entfernen, also bleibt ein in plMail entferntes Foto in
Outlook.

Ein Konto, das verbunden wurde, bevor plMail nach Kontakten gefragt hat, hält ein Token ohne die
Berechtigung. Mail und Kalender laufen weiter, und **Einstellungen → Zustand der Konten** zeigt einen Hinweis,
dessen Knopf dich noch einmal anmeldet und sie ergänzt.

### To Do hängt ebenfalls an derselben Anmeldung

`Tasks.ReadWrite` reist auf derselben Freigabe und wird verlangt, wenn der Schalter **Aufgaben** des Kontos an ist —
beim Verbinden oder später unter **Einstellungen → Konten**, das dann bei Microsoft danach fragt. Die To-Do-Listen eines
mit plMail verbundenen Microsoft-Kontos lassen sich dann neben der Mail abonnieren — siehe
[Aufgaben](../features/tasks.md#microsoft-to-do), wo auch steht, worin To Do sich unterscheidet. Ohne die
Berechtigung laufen Mail, Kalender und Kontakte weiter, und das Konto wird für Aufgaben einfach nicht angeboten;
eines, das verbunden wurde, bevor plMail danach gefragt hat, bekommt denselben Hinweis wie bei den Kontakten.

## Der Tenant-Wert

`MICROSOFT_OAUTH_TENANT` — oder das Feld **Tenant** unter **Admin → Integrationen → Mail-Anmeldung** —
entscheidet, welche Konten sich anmelden dürfen. Er muss zu den unterstützten Kontotypen passen, die
du beim Registrieren der Anwendung gewählt hast.

| Wert | Wer sich anmelden darf | Gehört zu |
|---|---|---|
| `common` | Geschäfts- oder Schulkonten **und** persönliche Microsoft-Konten | *Accounts in any organizational directory and personal Microsoft accounts* |
| `organizations` | Nur Geschäfts- oder Schulkonten | *Accounts in any organizational directory* |
| `consumers` | Nur persönliche Microsoft-Konten | *Personal Microsoft accounts only* |
| eine Tenant-GUID | Eine Organisation | *Accounts in this organizational directory only* |

Die Voreinstellung ist `common`. `organizations` ist eine Überlegung wert, wenn du keine
outlook.com-Adressen brauchst, denn es umgeht die Sonderfälle privater Konten vollständig —
persönliche Konten haben keine unveränderlichen IDs und eine eingeschränkte `$filter`-Unterstützung,
und beides zeigt sich als seltsames Verhalten statt als Fehler.

**Eine Abweichung scheitert bei der Zustimmung, nicht bei der Einrichtung.** `common` gegen eine auf
einen einzigen Tenant beschränkte App-Registrierung ergibt `AADSTS50194`, und das kommt als
fehlgeschlagene Anmeldung bei der betroffenen Person an, lange nachdem die Administration fertig ist
und weitergezogen. plMail übersetzt die häufigen Microsoft-Fehlercodes in Sätze, statt den rohen Code
zu zeigen — der für diesen Fall sagt, dass sich der Kontotyp mit der aktuellen Konfiguration nicht
anmelden kann, und benennt die zu prüfende Einstellung.

## Push, und was es braucht

Sofortige Zustellung funktioniert hier ohne weiteres Zutun, ohne zusätzliche Cloud-Ressourcen — die
einzige Voraussetzung ist, dass deine öffentliche Adresse HTTPS und aus dem Internet tatsächlich
erreichbar ist, damit Microsoft zurückrufen kann. Siehe
[Hinter einem Reverse Proxy](../install/reverse-proxy.md).

Graph weist die Echtheit eines Abonnements nach, indem es **ein `validationToken` an deine
Benachrichtigungs-URL POSTet und das rohe Token binnen zehn Sekunden als `text/plain` zurück
erwartet**, synchron, innerhalb des Anlegeaufrufs. Das hat eine angenehme Folge: Eine Installation,
die nicht wirklich erreichbar ist, scheitert bei der Registrierung, laut und harmlos, statt ein
Abonnement anzulegen, das dann still nie zustellt. Das Konto oder der Kalender bleibt beim Abrufen.

Benachrichtigungs-URLs werden aus deiner konfigurierten öffentlichen Adresse gebaut, nie aus der
eingehenden Anfrage. Reverse Proxies sind der Normalfall, und eine aus einer Anfrage abgeleitete URL
trägt nach der TLS-Terminierung einen internen Hostnamen oder `http://` — was Graph mit einem
Validierungsfehler ablehnt, der wirklich unangenehm zu diagnostizieren ist.

| | Mail | Kalender |
|---|---|---|
| Ressource | `/me/messages` | `me/calendars/{id}/events` |
| Änderungsarten | `created,updated,deleted` | `created,updated,deleted` |
| Endpunkt | `POST /webhook/graph/notify` | `POST /webhook/graph/calendar` |
| Lifecycle-Endpunkt | `POST /webhook/graph/lifecycle` | — |
| Echtheitsnachweis | `clientState` im Rumpf | `clientState` im Rumpf |
| Laufzeit | knapp unter drei Tagen | knapp unter drei Tagen |
| Erneuerung | `PATCH` auf den Ablauf | `PATCH` auf den Ablauf |
| Registriert | pro Konto, beim Einschalten der sofortigen Zustellung | pro Kalender, stündlicher Durchlauf |

Mail-Push wird pro Konto aktiv gewählt: **Einstellungen → E-Mail-Konten → Sofortige Zustellung**.
Scheitert die Registrierung, wird das Häkchen zurückgenommen, die Oberfläche behauptet also nie, Push
sei an, während nichts zugestellt wird. Die Erneuerung läuft nächtlich, mit einer Schwelle von zwölf
Stunden gegen eine Laufzeit von drei Tagen.

Kalender-Push gilt pro Kalender, denn Graph abonniert eine Ressource, und sechs gespiegelte Kalender
sind sechs Ressourcen mit sechs Geheimnissen und sechs Ablaufzeitpunkten. Nichts registriert einen
Kalenderkanal in dem Moment, in dem du einen Kalender zum Spiegeln anhakst — eine Registrierung wird
neben der Anfrage versucht und dann, falls sie nicht griff, vom stündlichen Durchlauf
`app:calendar:push` wiederholt. Das ist Absicht: Eine Registrierung scheitert aus Betriebsgründen,
die mit dem Klick nichts zu tun haben, und allein an den Abo-Ablauf gebunden bekämen diese Kalender
nie Push, bis jemand sie ab- und wieder anwählt.

Beide Benachrichtigungen sind inhaltsleer — sie sagen „hier hat sich etwas geändert" und nichts
darüber, was —, der Webhook tut also genau eine Sache, nämlich eine Synchronisation für die benannte
Ressource einzureihen, und jede Entscheidung bleibt in der Sync-Engine.

**Push trägt nie die Last.** Ein Kalender, der sich nicht registrieren konnte, wird alle fünfzehn
Minuten abgerufen, und ein Konto ohne Push wird nach demselben Zeitplan synchronisiert. Um die
Registrierung sofort anzustoßen:

```bash
docker compose exec php php bin/console app:calendar:push
```

## Über SMTP senden statt über Graph

plMail sendet Microsoft-Mail standardmäßig über `sendMail` von Graph. Jedes Microsoft-Konto kann
stattdessen über den SMTP-Server von Outlook senden: mit dem Schalter **Über SMTP senden** in der
Zeile des Kontos unter **Einstellungen → Konten** (das Server-Symbol). Den gibt es, weil Graph nicht
für jedes Postfach verlässlich ist. Seit Ende 2026 nimmt Microsoft jeden Versand über Graph von einem
privaten outlook.com-Konto an, legt ihn unter „Gesendete Elemente“ ab und stellt ihn nie zu, ohne
Unzustellbarkeitsnachricht, während Webmail und SMTP weiter zustellen
([#1045](https://github.com/karatektus/pl_mail/issues/1045)). Wenn Mail von einem Outlook-Konto unter
„Gesendet“ auftaucht, aber nie ankommt, schalte ihn ein. plMail weist darauf hin, wenn ein
Microsoft-Konto hinzugefügt wird, und schlägt eine Testmail vor.

- **Die Berechtigung.** Senden über SMTP braucht die delegierte Berechtigung `SMTP.Send`, und die ist
  keine Microsoft-Graph-Berechtigung: In der App-Registrierung steht sie unter **API-Berechtigungen →
  Berechtigung hinzufügen → Von meiner Organisation verwendete APIs → Office 365 Exchange Online**
  (oder such nach `SMTP.Send`). Füg sie hinzu, bevor jemand SMTP einschaltet.
- **Die Zustimmung.** plMail fragt beim Verbinden eines Kontos nicht danach. Wer den Schalter
  einschaltet, geht durch den Zustimmungsbildschirm von Microsoft nur für `SMTP.Send`, und der
  Schalter ist an, sobald Microsoft zugestimmt hat. Ein Konto, das schon zugestimmt hat, kommt sofort
  zurück. In einer Organisation, in der eine Administratorin oder ein Administrator Apps freigibt,
  muss diese Person die Berechtigung zuerst erteilen.
- **Was verwendet wird.** `smtp-mail.outlook.com`, Port 587 mit STARTTLS, angemeldet mit OAuth
  (XOAUTH2). Das Token kommt aus der bestehenden Anmeldung des Kontos; sonst ist nichts einzurichten.
  Outlook legt die Kopie unter „Gesendet“ selbst ab, wie bei Graph.
- **Geschäfts- und Schulkonten.** Organisationen schalten die SMTP-Anmeldung (SMTP AUTH) oft ab, pro
  Postfach oder für den ganzen Tenant. Lass solche Konten bei Graph, außer SMTP AUTH ist für das
  Postfach an.

Ausschalten sendet sofort wieder über Graph, ohne erneute Anmeldung.

## OneDrive ist eine eigene Registrierung

Dateien aus OneDrive anzuhängen und Anhänge dorthin zu speichern läuft über dieselbe API, braucht
aber Berechtigungen, die die Mail-Registrierung nicht mitbringt — `Files.ReadWrite` und
`offline_access` — sowie eine eigene Redirect-URI unter `/integrations/oauth/oneDrive/callback`. Der
Admin-Bildschirm bietet an, die Mail-Zugangsdaten dafür mitzubenutzen, was Client-ID und Secret
serverseitig hinüberkopiert; das Kopieren erteilt die zusätzliche Berechtigung **nicht**, die muss
also weiterhin in der App-Registrierung hinzugefügt werden. Die Einrichtungsschritte stehen unter
**Admin → Integrationen**, beim Eintrag zu OneDrive.

## Fallstricke

**Der Tenant-Wert und die unterstützten Kontotypen müssen zusammenpassen**, sonst scheitert die
Zustimmung mit `AADSTS50194` — bei der ersten Anmeldung der betroffenen Person, nicht bei der
Einrichtung. Das ist hier die mit Abstand häufigste Microsoft-Fehlkonfiguration.

**Kopier den Value des Secrets, nicht dessen ID.** Azure zeigt beide in derselben Tabelle, und nur
der Value ist brauchbar; er wird einmal angezeigt und lässt sich danach nicht mehr abrufen, nur
ersetzen.

**Eine Berechtigung hinzuzufügen wertet bestehende Tokens nicht auf.** Wer sich verbunden hat, bevor
du `Calendars.ReadWrite`, `Contacts.ReadWrite`, `Tasks.ReadWrite` oder `MailboxSettings.ReadWrite` ergänzt hast, hält
ein Token, das sie nicht trägt, und daran ändert kein Abwarten etwas. Das Konto muss sich neu
anmelden, damit eine frische Zustimmung ein neues Token ausstellt — der Knopf zum erneuten Verbinden
unter **Einstellungen → Zustand der Konten** tut das, ohne das Konto zu entfernen, und `app:graph:diagnose` sagt
es ausdrücklich, wenn es die Lücke findet.

**Eine Organisation, die Apps für ihre Benutzer freigibt, lehnt nach einem Update mit einer neuen
Berechtigung jede Anmeldung ab.** In einem Tenant, in dem Benutzer Apps nicht selbst zustimmen
dürfen, hat ein Administrator plMail einmal freigegeben, für die Berechtigungen, die es damals
verlangt hat. Eine plMail-Version, die eine weitere verlangt (`Contacts.ReadWrite`, seit es die
Kontaktsynchronisierung gibt), wird bei der Anmeldung abgelehnt, auch für Mail, mit `AADSTS65001`
oder `AADSTS90094`, bis der Administrator erneut zustimmt: **Microsoft Entra Admin Center →
Unternehmensanwendungen → plMail → Berechtigungen → Administratorzustimmung erteilen**. Tu das vor
dem Update oder bevor sich jemand neu verbindet. Bei `Tasks.ReadWrite` ist es anders: Es wird erst
verlangt, wenn der Schalter **Aufgaben** eines Kontos an ist, also ändert das Update, das To Do
gebracht hat, an keiner Anmeldung etwas. Stimm zu, bevor du in einem solchen Tenant für ein Konto
Aufgaben einschaltest; bis dahin wird die Anmeldung dieses Kontos genauso abgelehnt, auch für Mail. Die Fehlermeldung bei der Anmeldung sagt dem
Benutzer, dass er seinen Administrator fragen soll, **Admin → Integrationen → Microsoft-Mail-Anmeldung**
trägt dieselbe Warnung, und ebenso das Angebot zum erneuten Verbinden unter
**Einstellungen → Kontakte**. Private Microsoft-Konten und Tenants, in denen Benutzer Apps selbst
freigeben, sind nicht betroffen.

**Eine funktionierende Identität bei durchweg scheiternden Mail-Endpunkten ist kein Problem der
Zugangsdaten.** Meistens heißt es, dass für das Microsoft-Konto überhaupt kein Outlook-Postfach
angelegt wurde, was bei Konten vorkommt, die aus einer externen Adresse entstanden sind. Prüf es auf
outlook.live.com: Auf einer Einrichtungsaufforderung statt in einem Posteingang zu landen ist das
Anzeichen, und keine Konfiguration auf dieser Seite behebt es.

**Master-Kategorien sind von `Mail.ReadWrite` nicht abgedeckt.** Sie sind eine eigene Ressource und
brauchen `MailboxSettings.ReadWrite`. Das Symptom ist ein vollkommen gesundes Konto, dessen Labels
nie in Outlook ankommen.

**Ein abgelaufenes Graph-Abonnement lässt sich nicht wiederbeleben.** Microsoft verlängert keines,
das bereits abgelaufen ist; nur ein frisches Abonnement funktioniert, und genau das legt der
Erneuerungsdurchlauf an. Deshalb liegt die Erneuerungsschwelle bei zwölf Stunden gegen eine Laufzeit
von drei Tagen und nicht enger.

**Benachrichtigungs-URLs mit `http://` oder `localhost` werden abgelehnt**, und plMail prüft das
lokal, bevor es Graph aufruft, damit du eine Logzeile mit dem Namen der fehlenden Einstellung
bekommst statt wiederholter entfernter Validierungsfehler.

**Die Redirect-URI lässt sich nicht mehr ändern, nachdem Menschen sich verbunden haben.** Die
öffentliche Adresse vor der ersten Anmeldung richtig zu haben ist billiger, als hinterher alle
umzuziehen.
