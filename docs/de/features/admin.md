<!-- translated-from: features/admin.md sha1:745c913d2c4118dd1e9b8299b864f1516627ca70 -->

# Administration

Als Administrator angemeldet, öffnet **Administration** im Benutzermenü ein Panel, das sagt,
was die Instanz gerade tut und wo sie eingestellt wird. Seine Abschnitte stehen in einem Baum aus
drei Gruppen: **Verwaltung**, **Team** und **Entwicklerwerkzeuge**.

![Das Admin-Dashboard](../screenshots/admin.png)

Nichts hier liest die Mail irgendeiner Person. Administrator zu sein gewährt das Panel, die
Benutzerliste und die Anbieterkonfiguration und sonst nichts — keine Route in diesem Bereich
fasst ein Konto oder eine Nachricht an.

## Zurechtfinden

**Verwaltung** ist das, womit eine Instanz betrieben wird: **Benutzer**, **Adresse**,
[**Systemmail**](#systemmail), **Integrationen**, **SSO**, **Push**, **KI**, **Absenderbilder**,
**Standardaussehen**, **Sicherung**, **Aktualisierungen** und **System**. Die Gruppe ist immer da.

**Team** und **Entwicklerwerkzeuge** haben jeweils einen Schalter in ihrer Überschrift.

- **Team-Funktionen** entscheidet, ob die Instanz als Team arbeitet. Aus – so beginnt jede
  Instanz – ist plMail, was es immer war: Leute, die jeweils ihre eigene Mail haben. An zeigt
  unter dieser Überschrift [**Gruppen**](#gruppen), [**Richtlinien**](#richtlinien),
  [**Postfächer**](#postfächer) und [**Organisations-Anmeldungen**](#organisations-anmeldungen). **Benutzer** bietet denselben Schalter unten auf
  der Seite an. Beim Ausschalten fragt plMail nach, weil das jede Freigabe, jede Gruppe und jede
  Richtlinie auf einmal pausiert. Pausiert heißt nicht gelöscht: Solange der Schalter aus ist,
  erreicht niemand ein Postfach, das nicht das eigene ist, und wieder eingeschaltet ist alles da,
  was vorher da war.
- **Entwicklerwerkzeuge zeigen** listet **Leistung**, **Datenbank**, **Nachträge**,
  **Protokolle**, **Gemeldete Mails** und **Zurücksetzen** – die Seiten, die du öffnest, wenn du
  einem Fehler nachgehst, nicht um die Instanz zu betreiben. Aus nimmt sie nur aus dem Baum: Jede
  öffnet weiter unter ihrer Adresse (`/admin?section=logs`), und der Baum zeigt die, die du
  geöffnet hast. Eine neue Instanz beginnt mit ausgeblendeten Werkzeugen; eine auf v0.6.0
  aktualisierte behält sie, weil sie sie vorher schon hatte.

Das Feld über dem Baum filtert ihn, nach Namen und nach den Wörtern, unter denen eine Seite auch
bekannt ist – `oidc` findet **SSO**, `Neustart` findet **System**. **⌘K** (Strg K) findet dieselben
Seiten von überall in plMail, nach deinen eigenen Einstellungen, und findet auch beide Schalter:
`team` führt zur Überschrift mit dem Schalter.

## Der Versions-Chip

Der Kopf des Panels trägt den Build: das Release, aus dem er gebaut wurde, und daneben den
kurzen Commit. Er sitzt im Kopf und nicht in einem Panel, weil die Frage, die er beantwortet —
*ist das der Build, für den ich ihn halte?* —, gestellt wird, während man auf etwas anderes
schaut.

Er wird beim Bauen eingebacken und nicht zur Laufzeit ausgelesen; ein Container hat kein `.git`,
das man fragen könnte. Ein Checkout, der nie aus einem Tag gebaut wurde, fällt auf `git
describe` zurück, und wo niemand die Antwort kennt, fehlt der Chip ganz, statt neben jeder Seite
„development“ zu lesen.

Zwei Images können sich beide `main` nennen, und darum steht der Commit neben dem Namen und
nicht an seiner Stelle.

Ein Klick auf den Chip kopiert beides, Namen und Commit mit einem Leerzeichen dazwischen
(`milestone-v0.4.0 0805208`), bereit für einen Fehlerbericht oder einen Deploy-Befehl; sein
Zwischenablage-Symbol wird dabei zu einem Haken. Das geht auch auf dem Handy und auf einer
Instanz, die nur über HTTP erreichbar ist.

## System

Lebende Panels, alle zehn Sekunden aktualisiert. Jedes lässt sich einklappen, und eine
eingeklappte Karte zeigt in ihrem Kopf eine einzeilige Zusammenfassung — *3 in Ordnung*, *2
laufend · 41 wartend* — kurz genug, um sie im Vorbeigehen zu lesen, und genau genug, um das
Aufklappen wert zu sein. Welche Karten du eingeklappt hast, merkt sich der Server, die Seite
zeigt also nie kurz alle Panels offen, bevor sie sie zusammenfaltet.

| Karte | Was sie zeigt |
|---|---|
| **Prozesse** | Jeder langlaufende Prozess, der ein Lebenszeichen gemeldet hat, mit Typ, Instanz, PID und letztem Schlag |
| **Wartung** | Die Verben — Neustarts, einmalige Aufgaben, Aufräumen |
| **Gmail-Webhooks** | Je Gmail-Konto: Watch-Zustand, Ablauf, History-Id, letzter Push und der Zustellweg |
| **Zustand der OAuth-Token** | Erfasste Erneuerungen und Token, die dem Ablauf nahe sind |
| **Messenger-Warteschlangen** | Was ein Worker gerade hält, über dem Rückstau |
| **Fehlgeschlagene Nachrichten** | Der Failure-Transport, mit Wiederholen und Löschen |
| **Konten** | Je Konto: Konversationen, Nachrichten, letzte Aktivität |
| **Tabellengrößen** | Die größten Tabellen der Datenbank |

### Das Warteschlangen-Panel

Das, was zu lesen ist, wenn keine Mail mehr ankommt. **Läuft gerade** benennt die Nachrichten,
die ein Worker in diesem Augenblick hält — den Handler, seine Nutzdaten und wie lange er sie
schon hält —, über einer durchsuchbaren Liste alles übrigen Wartenden. Eine hängende
Warteschlange sieht deshalb anders aus als eine leere, und genau diese Unterscheidung ist die,
auf die es ankommt.

Der Rückstau lädt fünfundzwanzig auf einmal und holt beim Scrollen nach, und der Filter läuft
über die ganze Warteschlange und nicht über die Seite auf dem Bildschirm. Er hat einen eigenen
Endpunkt, eine Suche zeichnet also nicht bei jedem Tastendruck alle anderen Panels neu.

### Wartung

**Worker neu starten** bittet jeden langlaufenden Prozess, sich zu beenden; Composes
Neustartregel bringt sie zurück, und laufende Arbeit wird vorher fertig. Der Grund, warum es
das gibt: Ein Worker hält Doctrines Metadaten über seine gesamte Lebensdauer im Cache, kann
also nach einer Migration weiter Spalten abfragen, die es nicht mehr gibt, bis ihn etwas neu
startet.

**Jetzt neu starten** ist die andere Hälfte — der Container, der die Seite ausliefert, auf der
du stehst. Der Worker-Neustart erreicht ihn nicht, denn dessen Mechanismus ist ein Zeitstempel,
den eine Worker-Schleife wieder prüft, und der Web-Prozess hat keine solche Schleife. Der
übliche Grund, ihn zu wollen, ist ein erneuertes Geheimnis, das ein bereits gestarteter Kernel
nicht mehr nachlesen kann. Er kostet etwa zwei Sekunden Ausfall, und die Seite kommt von selbst
zurück.

**Wartungsaufgabe jetzt ausführen** bietet vier Knöpfe: **Mail synchronisieren**, **Push-Abos
erneuern**, **Monitoring-Daten aufräumen** und **Blobs aufräumen**. Jeder wird für einen Worker
eingereiht, statt im Request ausgeführt zu werden. Diese vier und keine anderen, denn es sind
die, die der Scheduler ohnehin unbeaufsichtigt ausführt, und genau das beweist, dass sie sich
gefahrlos als Knopf anbieten lassen.

**Alte Heartbeats entfernen** räumt Zeilen weg, die Prozesse hinterlassen haben, die ohne
sauberes Herunterfahren gestorben sind — die, die sonst für immer rot in der Karte Prozesse
sitzen würden.

Die Karte für fehlgeschlagene Nachrichten ergänzt **Alle wiederholen** und **Alle verwerfen**,
beide mit Rückfrage.

Keine davon antwortet mit einer Meldung. Jede leitet zurück, und die eigene Aktualisierung des
Panels zeigt das Ergebnis: Die Warteschlange wird tiefer, fehlgeschlagene Zeilen verschwinden,
Lebenszeichen kommen zurück. Die Ausnahme ist der Worker-Neustart, der keine sichtbare Wirkung
hat — deshalb zeichnet das Panel ein Band, das sagt, vor wie langer Zeit er angefordert wurde:
Ein Neustart räumt Heartbeat-Zeilen weg, statt sie rot werden zu lassen, und verschwindende
Zeilen sind hier zu erwarten und kein Ausfall.

## Leistung

Wie lange etwas dauert — im Unterschied dazu, ob es läuft; dafür ist **System** da. Hier
aktualisiert sich nichts von selbst: Es ist eine Aufzeichnung, die du Zeile für Zeile liest.
**Zeitraum** wechselt zwischen der letzten Stunde, 24 Stunden und 7 Tagen.

**Wie spät Mail ankommt.** Pro Konto die Zeit zwischen dem Moment, in dem der Anbieter eine
Nachricht angenommen hat, und dem, in dem plMail sie gespeichert hat. Sekunden heißt: Der Anbieter
meldet plMail neue Mail, sobald sie eintrifft — IMAP IDLE, Gmail-Push, eine Graph-Subscription. Eine
übliche Verzögerung von fünf Minuten oder mehr wird hervorgehoben: Dieses Konto lebt von der
Abfrage im Viertelstundentakt, was „funktioniert" — und genau deshalb würde es dir keine andere
Seite sagen. Mail aus einem Import zählt nicht mit, ebenso wenig Mail, die aus plMail selbst
verschickt wurde.

Die drei Verzögerungswerte gelten für Mail, die im Posteingang gelandet ist, denn nur die meldet ein
Anbieter. Spam und Mail, die ein Filter woanders abgelegt hat, wartet absichtlich auf den Takt;
**Nicht im Posteingang** nennt ihre Anzahl und übliche Verzögerung getrennt, damit sie nicht wie ein
Push aussieht, der ausfällt.

Gemessen wird ab dem Moment, den der Anbieter selbst als Annahme festgehalten hat, nicht ab dem
Datum, das die Nachricht trägt. Dieses Datum stammt vom Absender: Ein Newsletter, der eine halbe
Stunde vor dem Versand datiert war, wurde früher so angezeigt, als sei plMail eine halbe Stunde zu
spät gewesen.

Unter den Konten listet **Die langsamsten in diesem Zeitraum** die langsamsten Nachrichten auf, eine
pro Zeile. Die Liste ist zugeklappt, bis du sie anklickst, und beim nächsten Laden der Seite wieder
zu:

| Spalte | Was sie zeigt |
|---|---|
| **Beim Anbieter angekommen** | Wann der Anbieter die Nachricht angenommen hat |
| **Abgelegt in** | Posteingang, Spam oder Woanders — wo sie bei der Ankunft lag, nicht wo sie jetzt liegt |
| **Geholt durch** | Was plMail dazu gebracht hat, sie abzuholen: Push, IDLE, der Takt oder jemand, der den Sync-Knopf gedrückt hat. Ein Strich bei Mail, die gespeichert wurde, bevor das festgehalten wurde |
| **Schon unterwegs seit** | Wie viel älter das Datum der Nachricht ist als der Moment, in dem der Anbieter sie hatte. Ein Absender, der sie zurückgehalten oder zu früh datiert hat; daran hätte plMail nichts verkürzen können |
| **Danach bis plMail sie hatte** | Die Verzögerung selbst. Hervorgehoben, wenn Mail im Posteingang fünf Minuten oder länger gebraucht hat — dann ist eine Meldung nie gekommen |

Mail im Posteingang, die auf einem Konto mit Push durch den Takt geholt wurde, ist die Zeile, nach
der du suchst. Wie der Rest dieser Seite sagen die Zeilen nichts darüber, was in der Mail stand:
kein Betreff, kein Absender.

**Was bei jedem Worker wartet.** Die Warteschlangen-Zahlen aus **System**, geordnet nach dem
Prozess, der sie abarbeitet: wie viele Jobs warten, wie lange der älteste schon wartet und wie lange
der Job läuft, der gerade in Arbeit ist. Ein Worker mit zwei Warteschlangen arbeitet die erste ab,
bevor er in die zweite schaut — `enrich_backlog`, das neben einem leeren `enrich` eine Stunde
wartet, ist also so gewollt und kein Fehler. Dieses Panel ist ein Stand von diesem Moment, mit
eigenem **Aktualisieren** — wie lange ein Job gewartet hat, wird nicht aufbewahrt, sobald er
erledigt ist.

**Modell-Host.** Was der Host des Sprachmodells tut: ob er antwortet, welche Modelle im Speicher
liegen und ob sie auf die GPU passen, und die aufgezeichneten Aufrufe pro Funktion — Geschwindigkeit,
Fehler und wie oft ein Modell erst geladen werden musste. Das Panel ist von **KI** hierher
umgezogen; dort ist der Suchindex-Durchlauf geblieben, weil der Start und Pause hat. Es
aktualisiert sich selbst und hat einen eigenen Zeitraum-Schalter.

**Neue Mail, die auf den Assistenten wartet.** Wenn jemand seine Mail vom Assistenten sortieren
lässt, bleibt neue Mail aus den Posteingangs-Tabs heraus, bis sie einsortiert ist (siehe **KI**
weiter unten). Die Zeile unter diesem Schalter sagt, wie lange das üblicherweise dauert. Dieses
Panel sagt, warum eine bestimmte Mail nicht üblich war. Jede Zeile ist eine zurückgehaltene
Nachricht:

| Spalte | Was sie zeigt |
|---|---|
| **Angezeigt nach** | Wie lange die Nachricht zurückgehalten wurde |
| **Gewartet** | Vom Speichern der Mail bis zur Frage an den Assistenten. Ein großer Wert heißt, der Worker war mit etwas anderem beschäftigt |
| **Modellaufruf** | Der Weg zum Modell-Host und zurück |
| **davon Laden** | Der Teil des Aufrufs, den der Host mit dem Laden des Modells in den Speicher verbracht hat. Nahe null, wenn das Modell schon geladen war; hervorgehoben ab einer Sekunde |
| **Einsortiert unter** | Der Tab, in dem sie gelandet ist |
| **Was passiert ist** | Einsortiert und dann angezeigt; zuerst angezeigt und mit der Antwort verschoben; oder ohne Antwort angezeigt |

Eine Zeile mit großem **davon Laden** ist die übliche Erklärung für eine langsame Nachricht unter
schnellen: Das Modell war seit der letzten Mail entladen worden. Dagegen hilft, unter KI **Schreib-Modell
geladen lassen für** hochzusetzen. Ein großer Wert bei **Gewartet** weist stattdessen auf den Worker.

Zeilen nennen das Konto und sonst nichts. Was in der Mail stand, wird hier nicht gezeigt — und
nirgends sonst im Administrationsbereich. Für Mail, die vor 0.3.1 einsortiert wurde, gibt es keine
Zeiten; dort steht ein Strich.

## Datenbank

Verbindungszahlen, Cache-Trefferquote, Deadlocks und Rollback-Quote, dazu die langsamsten
Anweisungen nach mittlerer Zeit (alles ab durchschnittlich 5 ms) und die aufwendigsten nach
Gesamtzeit, sowie das, was gerade läuft.

Die Auswertung braucht PostgreSQLs `pg_stat_statements`, das `app:db:migrate` beim Start
aktiviert. Durfte die Datenbankrolle die Erweiterung nicht anlegen, sagt das Panel es und bietet
**Jetzt aktivieren** an. Die Statistik beginnt in dem Moment, in dem die Erweiterung angelegt
wird, Abfragen von davor erscheinen also nie. **Statistik zurücksetzen** leert die gesammelten
Zahlen.

## Nachträge

Manche Korrekturen können nur Mail ändern, die nach dem Update ankommt. Ein **Nachtrag** repariert,
was vorher gespeichert wurde: Er schreibt eine falsch berechnete Spalte neu oder liest gespeicherte
Mail mit einem verbesserten Leser noch einmal. Die Versionshinweise sagen, wann sich einer lohnt.
Dieser Bereich startet sie ohne Terminal, dieselben Aufgaben, die `app:backfill` ausführt.

Die Liste ist **neueste zuerst**, gruppiert nach dem Monat, in dem eine Aufgabe dazukam, denn ein
Update verlangt fast immer nach der neuesten. Eine Aufgabe aus dem letzten Monat, die noch nicht von
dieser Seite gestartet wurde, trägt ein **Neu**. Wählst du eine aus, siehst du in einfachen Worten,
was sie tut, wann sie dazukam, wann sie hier zuletzt lief und ob sie **mehrfach ausführbar** ist. Die
meisten sind es: Sie wählen nur die Zeilen, die den Fehler noch haben, oder bauen aus dem Original
neu, ein zweiter Lauf kommt also dort an, wo der erste war. Zwei sind es nicht und sagen neben der
Erklärung, warum: `contacts` zählt jede Adresse bei jedem Lauf erneut, wodurch Leute aus älterer
Mail in den Adressvorschlägen nach vorn rücken, und `rethread` verwirft die KI-Zusammenfassungen,
die seit dem letzten Lauf entstanden sind.

- **Erst zählen** fragt eine Aufgabe, wie viele Nachrichten sie sich ansehen würde, ohne etwas zu
  ändern. Manche lesen jeden Kandidaten und ändern nur die mit dem Fehler; die Zahl sagt also, was
  sie liest, nicht was sie ändert. Aufgaben, die jede Nachricht durchgehen, können nicht vorher
  zählen und sagen das.
- Aufgaben, die **Mail neu lesen** (Termine, Insights), nehmen einen Zeitraum: die letzten 24
  Stunden, 7 Tage, 4 Wochen oder alle Mail. Die Tabellenreparaturen nehmen keinen; ein Fehler, der
  in jeder Zeile steckt, wird in jeder Zeile repariert.
- **Starten** reiht die Aufgabe für den Wartungs-Worker ein. Sie läuft nicht in der Seite, du kannst
  sie also verlassen. Ein zweiter Klick, solange sie eingereiht ist oder läuft, zeigt denselben Lauf,
  statt einen weiteren zu starten.
- **Dasselbe auf der Konsole** zeigt die `app:backfill`-Zeile für Aufgabe und Zeitraum, falls du sie
  lieber in einer Shell startest.

**Letzte Läufe** listet, was hier gestartet wurde: wann, von wem, über welchen Zeitraum und wie es
endete. Solange ein Lauf geht, stehen seine letzten Ausgabezeilen darunter, und die Karte lädt sich
selbst neu; ein fertiger Lauf behält seine Ausgabe hinter **Ausgabe zeigen**. Ein Lauf, der eine
halbe Stunde nichts ausgegeben hat, erscheint als *Seit 30 Minuten still*: Sein Worker wurde
wahrscheinlich neu gestartet. Eine als mehrfach ausführbar markierte Aufgabe startest du einfach
noch einmal.

Zwei Aufgaben stellen auf der Konsole eine Frage, `rethread` ("Rebuild all threads now?") und
`category` ("Re-run messages that already have a category?"). Von dieser Seite gestartet lautet die
Antwort ja, denn Starten nach dem Lesen der Erklärung ist diese Antwort; die Ausgabe hält sie fest.
Läufe von der Konsole erscheinen hier nicht.

## Protokolle

Ein filterbarer Browser über das, was plMail in die Datenbank geschrieben hat: eine
Mindeststufe — info, notice, **warning** (die Vorgabe), error oder critical — und ein Kanal,
hundert Einträge pro Seite, mit einem Kopierknopf je Eintrag.

Wie viel überhaupt in die Datenbank gelangt, entscheidet **Einträge behalten ab** in der zweiten
Zeile des Panels. Das ist eine andere Frage als der Filter darüber: Der Filter schränkt ein, was von
den gespeicherten Einträgen *angezeigt* wird, hier entscheidest du, was überhaupt *gespeichert*
wird. Auf `info` gesenkt siehst du zum Beispiel erfolgreiche Gmail-Push-Zustellungen oder die
Gründe, aus denen der Bild-Proxy ein entferntes Bild abgelehnt hat; beides wird auf Info-Stufe
protokolliert und sonst gar nicht festgehalten.

Die Änderung gilt sofort für den nächsten Request und für Hintergrund-Worker nach etwa zehn
Sekunden — sie merken sich die Antwort kurz, statt bei jeder Zeile die Datenbank zu fragen.

`APP_DB_LOG_LEVEL` bleibt der Standard, und eine Installation, die diese Einstellung nie anfasst,
folgt ihr weiterhin, auch wenn sie sich später ändert. **Aus der Umgebung** in der Auswahl gibt sie
wieder zurück, nachdem du hier eine Stufe gesetzt hast — was nicht dasselbe ist, wie den heutigen
Wert aus der Liste zu wählen, denn das würde ihn einfrieren.

**Leeren** löscht die Einträge, auf die der gerade eingestellte Filter passt — was verschwindet,
ist das, was du angesehen hast.

**Referenz** findet, was eine einzelne Anfrage protokolliert hat. Scheitert eine Anfrage im Browser,
lässt plMail die Seite, wie sie war, und zeigt stattdessen eine Meldung — etwa „Bei uns ist etwas
schiefgegangen" — mit einer kurzen Referenz wie `Ref. 2a4109f7` am Ende. Tippst du diese acht Zeichen
ins Feld, siehst du genau die Einträge dieser Anfrage, was schneller ist, als Uhrzeiten abzugleichen.
Dieselbe Referenz steht im Header `X-Request-Id` jeder Antwort; schickt ein Proxy seine eigene
Request-ID mit, bleibt sie erhalten. Solange eine Referenz gesetzt ist, gibt es **Leeren** nicht: Es
löscht nach Stufe und Kanal und würde mehr treffen, als zu sehen ist.

Alles ab Warnstufe, das keine Administratorin und kein Administrator gelesen hat, umrandet auf
**jeder** Seite das Benutzermenü, bernsteinfarben bei Warnungen und rot bei Fehlern, mit einer
Zahl. Den Protokollbrowser zu öffnen ist das, was sie als gesehen markiert, und die Marke wird
auf den Moment des Öffnens gesetzt und nicht auf den neuesten Eintrag auf dem Bildschirm — was
protokolliert wird, während du liest, bleibt also tatsächlich ungelesen.

Die Umrandung sehen nur Administratorinnen und Administratoren. Für alle anderen wäre sie ein
Alarm über etwas, das sie gar nicht ansehen dürfen.

### Was in einem Eintrag steht

Klappst du einen Eintrag auf, siehst du seinen Kontext als JSON, und **Kopieren** legt das Ganze —
Zeit, Stufe, Kanal, Quelle, Meldung und Kontext — in einem Stück in die Zwischenablage. Genau das
macht einen Eintrag brauchbar, wenn du ihn in einen Fehlerbericht einfügst.

Stammt der Eintrag von einer Exception, enthält der Kontext deren Klasse, Meldung, Code, Datei,
Zeile und Stacktrace und darunter die Kette der **vorherigen** Exceptions. In dieser Kette steckt
meistens die eigentliche Ursache: Eine Datenbank-Hülle meldet „beim Ausführen einer Abfrage ist ein
Fehler aufgetreten“, und die Exception darunter nennt die verletzte Bedingung. Einträge aus einem
Web-Request halten außerdem Methode, Pfad und Routennamen fest, sodass sich ein Fehler der Seite
zuordnen lässt, die ihn ausgelöst hat.

Zwei Dinge fehlen bewusst, und bei beiden geht es darum, dass sich auf einer Admin-Seite keine
Geheimnisse ansammeln:

- **Stack-Frames enthalten keine Argumentwerte.** Ein Frame wird mit Datei, Zeile und Funktion
  festgehalten, sonst nichts. Die Argumente eines Frames sind auf dem Anmeldeweg das Klartext-Passwort
  und auf dem Mail-Weg der Nachrichtentext.
- **Werte aus dem Query-String werden nicht gespeichert** — nur die Parameternamen. Dass ein Request
  ein `q` mitgebracht hat, sagt dir, dass eine Suche lief, und das ist die Frage, die zählt. Wonach
  jemand gesucht hat, geht nur diese Person etwas an, und wer hier mitliest, ist nicht immer die
  Person, die es getippt hat.

Anders als die System-Panels aktualisiert sich dieser Abschnitt nicht von selbst — beim Lesen
eines Stacktrace soll einem nicht mitten im Scrollen alles weggerissen werden.

### Browser-Fehler

Eine eigene Karte unter dem Protokoll, denn hier steht etwas anderes. Ein Serverfehler ist ein
Ereignis in einer Anfrage; eine kaputte Zeile in einem Skript läuft bei jedem Seitenaufruf für jede
Person. Eine Zeile hier ist deshalb ein einzelner **Fehler** — Meldung, Datei, Zeile — mit Zähler und
erstem und letztem Auftreten, und nicht eine Zeile pro Vorkommen. Im Protokoll oben stünden für einen
einzigen Bug vierhundert Zeilen, und niemand käme daran vorbei.

Der Zähler sagt, bei wie vielen **Seitenaufrufen** der Fehler auftrat, nicht wie oft er ausgelöst
wurde: Der Browser meldet jeden Fehler einmal pro Seite, und genau das hält eine kaputte Zeile in
einer Animationsschleife davon ab, tausend Anfragen über sich selbst zu schicken. Die nützlichere
Zahl ist es ohnehin — sie sagt, wie viele Leute darüber stolpern.

**Das meiste, was ein Browser meldet, ist nicht plMail.** Erweiterungen schieben Analyse- und
Formularskripte in die Seite, und die werfen Fehler; eine Karte, die alles annimmt, füllt sich mit
fremden Bugs und wird nicht mehr gelesen. Eine Meldung wird also nur behalten, wenn sie einem Skript
zuzuordnen ist, das dieser Server ausgeliefert hat — ein eingeschleustes Skript hat gar keine URL,
dafür steht Chromes `VM947`, und ein Skript von fremder Herkunft wird als blankes `Script error.`
gemeldet, ohne Datei, Zeile oder Meldung. Der Filter läuft im Browser und noch einmal auf dem Server,
denn die Browser-Hälfte gehört zu dem Code, über den berichtet wird.

Drei Sorten stehen hier:

- **Fehler** — eine nicht abgefangene Ausnahme, mit Stack.
- **Rejection** — ein Promise, um das sich niemand gekümmert hat. Es trägt keinen Dateinamen und wird
  deshalb nur behalten, wenn sein Stack diesen Server nennt.
- **Blockiert** — ein Verstoß gegen die [Content-Security-Policy](../internals/security-model.md), vom
  Browser selbst gemeldet und nicht von plMail. In der Produktion gilt die Richtlinie scharf, hier
  steht also, was diese Installation im echten Browser tatsächlich abgelehnt hat — anders ist das
  nicht zu erfahren. Eine blockierte Ressource ist meist entweder eine Erweiterung oder ein echter
  Fehler in der Richtlinie; die Meldung nennt Direktive und URI, damit du beides unterscheiden kannst.

*Leeren* räumt die Karte ab. Verloren geht nichts, was noch auftritt — ein lebender Fehler wird beim
nächsten Seitenaufruf erneut gemeldet, und genau so prüfst du auch, ob eine Behebung gewirkt hat.

## Gemeldete Mails

Alles, was jemand plMail als falsch gemeldet hat, in einer Liste. Es gibt zwei Sorten, und sie stehen
zusammen, weil die Frage, mit der du auf diese Seite kommst — *was ist noch offen* — keine zwei
Antworten hat:

- **Keine Info** — eine Mail, aus der der Radar etwas hätte holen sollen. Als Momentaufnahme
  gespeichert, nicht als Verweis: Absender, Betreff, Eingangszeitpunkt, der Anfang des Textes und die
  Notiz der meldenden Person, was plMail hätte erkennen sollen. Die Momentaufnahme ist der Punkt —
  die Mail selbst wird archiviert, gelöscht oder verschwindet vom Server, und eine Meldung, die ins
  Leere zeigt, sagt nur noch, dass einmal etwas übersehen wurde.
- **Falscher Tab** — eine Mail, die jemand in der falschen Kategorie gefunden hat. Hier wird die
  *Entscheidung* festgehalten, nicht die Nachricht: was Gmail, die Header-Regeln und das Modell
  jeweils gesagt haben, wer davon entschieden hat, welche Massenmail-Header die Mail trug und ob es
  überhaupt Klartext für das Modell zu lesen gab. Kein Mailtext wird gespeichert; das meiste, was
  falsch einsortiert wird, ist reines HTML — eine Textspalte wäre also ausgerechnet bei der Mail leer,
  die am häufigsten gemeldet wird.

Der Navigationseintrag zeigt, wie viel noch offen ist.

**Die Chips über der Liste sind die Auswahl.** Eine Reihe filtert nach Stand — offen oder erledigt —,
die nächste nach dem Problem selbst, ein Chip pro Uneinigkeit, die diese Installation tatsächlich
hervorgebracht hat (*Allgemein → Werbung*, *Keine Info*). Sie entstehen aus den Zeilen und nicht aus
einer festen Liste, denn beim falschen Tab *ist* das Problem ein Paar von Kategorien, und welche Paare
vorkommen, weiß nur deine Mail.

Hak die Zeilen an, die du willst, oder filtere auf ein Problem und drück *Alles Gezeigte auswählen*.
Filtern hakt nie etwas ab, eine über zwei Chips aufgebaute Auswahl bleibt also erhalten.

**Exportieren** gibt die Auswahl als eine JSON-Datei zurück: ein Kopf mit Zeitpunkt und Build, dann
jede Meldung vollständig — alle Urteile, die Header, auf denen sie beruhen, der Mailtext, wo es einen
gibt, und dieselbe einzeilige Zusammenfassung, die auch die Liste zeigt. Wählst du nichts aus,
bekommst du alles. Aus dieser Datei wird eine Regel oder eine neue Auswertung geschrieben. Es ist ein
POST und kein Link, aus demselben Grund wie beim Export unter [Sicherung](#sicherung): zurück kommen
fremde Mails, und eine URL, die das liefert, ließe sich von irgendeiner anderen Seite aus mit deinen
eigenen Cookies abrufen.

**Auswahl kopieren** legt dieselben Meldungen stattdessen als einfache Zeilen in die Zwischenablage —
die Form, die man in eine Anweisung, ein Ticket oder eine Nachricht an die Person einfügt, die die
Regel ändert.

**Der Download ändert nichts.** Erledigt ist eine Meldung, wenn du *Als erledigt markieren* drückst,
nicht wenn sie heruntergeladen wurde — sonst käme der zweite Export leer zurück und die Arbeit wäre
als getan verbucht von jemandem, der nicht angefangen hat. *Erledigte Meldungen löschen* räumt dann
den erledigten Stapel ab; der Knopf erscheint nur, wenn etwas darin liegt, und nennt die Anzahl.

## Integrationen

Drei Dinge wohnen hier: welche Dateidienste diese Installation anbietet, die Serveradresse für
ihre Kalenderdienste, und die OAuth-Anwendungen, über die Menschen sich bei ihrer Mail anmelden.

**Mail-Anmeldung** hält Client-ID und Client-Secret von Google und Microsoft, den
Microsoft-Tenant und für Gmail das Pub/Sub-Topic und das Push-Verifizierungstoken. Lässt du
eines davon leer, greift die passende Umgebungsvariable — `GOOGLE_OAUTH_*`,
`MICROSOFT_OAUTH_*`, `GMAIL_PUBSUB_*` —, eine so konfigurierte Installation läuft also
unverändert weiter.

Für den Kalenderzugriff ist hier nichts weiter nötig. Er reitet auf derselben Anmeldung mit:
Aktiviere die Google Calendar API und ergänze den Kalender-Scope im Zustimmungsbildschirm, oder
füge der Entra-Registrierung die delegierte Berechtigung `Calendars.ReadWrite` hinzu. Ohne das
funktioniert Mail weiter, und die Kalender erscheinen einfach nicht.

**Services** listet jeden Dateianbieter auf, gleich ob plMail ihn schon ansprechen kann. Jeder
hat:

- **Diesen Dienst anbieten** — aus heißt, dass sich niemand damit verbinden kann und er aus den
  Menüs zum Verfassen und zum Speichern verschwindet.
- Client-ID und Client-Secret, bei den OAuth-Diensten, mit der genauen **Redirect-URI** zum
  Einfügen in die Konsole des Anbieters.
- **Serveradresse**, bei den selbst gehosteten. Lass sie leer, und jede Person trägt ihre eigene
  ein; setze sie, und alle sind an diesen Server gebunden.

**Kalender** listet CalDAV und Kalender-Feeds unter den Dateidiensten auf, mit derselben Zeile und
demselben Formular hinter **Konfigurieren**. Beide stehen allen zur Verfügung, gleich was hier
eingestellt ist, darum steht in der Zeile **Für alle verfügbar**, und das Formular hat keinen
Schalter. Nextcloud steht dort nicht ein zweites Mal: Es wird einmal bei den Dateidiensten
eingerichtet, und seine Kalender nutzen diese Adresse.

- **CalDAV** hat die eine Einstellung, die der Einrichtungsassistent womöglich schon geschrieben
  hat: **Serveradresse**. Setze sie, und jede CalDAV-Verbindung findet ihre Kalender auf diesem
  Server; leere sie, und es gilt wieder die eigene Adresse jeder Person. Eine Änderung greift, wenn
  auf einer Verbindung das nächste Mal Kalender gesucht werden. Bereits gespiegelte Kalender
  behalten die Adresse, unter der sie gefunden wurden, und wer eine Adresse in einem privaten Netz
  leert, beendet auch ihre Ausnahme von der Regel für private Netze — diese Kalender
  synchronisieren dann nicht mehr, bis der Host unter **Server in privaten Netzen** steht. Sobald sich
  jemand verbunden hat, sagt das Formular, wie viele Verbindungen eine Änderung erreicht. Siehe
  [CalDAV](../providers/caldav.md).
- **Calendar feed**, der Kalender-Feed, hat keinen Server zum Festlegen, denn jeder Feed ist seine
  eigene Adresse; seine Zeile hat darum nichts einzurichten. Nur eine Adresse, die der
  Einrichtungsassistent früher gespeichert hat, wird angezeigt, mit **Konfigurieren**, um sie zu
  leeren: Eine solche Adresse lässt nur Feeds auf ihrem Host an der Regel für private Netze vorbei.

**Zugangsdaten von … übernehmen** kopiert für Google wie für Microsoft eine Client-ID und ein
Secret serverseitig hinüber, ohne das Secret je anzuzeigen. Ein Google-Cloud-Projekt deckt auch
Drive und Photos ab; eine Entra-Registrierung deckt auch OneDrive ab. Die Zugangsdaten zu
kopieren erteilt **nicht** die zusätzliche Berechtigung, die diese Dienste brauchen — das
bleibt eine Änderung beim Anbieter.

Secrets sind durchweg nur schreibbar: Das Formular zeigt, ob eines hinterlegt ist, nie welches,
und ein leer abgeschicktes Feld behält das gespeicherte. Genau das erlaubt es einer
Administratorin, eine Basis-URL zu ändern, ohne ein Secret neu einzufügen, das sie nicht mehr
hat. Eines zu löschen ist ein ausdrückliches Häkchen, das nur erscheint, wenn es etwas zu
löschen gibt.

Anbieter, die plMail noch nicht ansprechen kann, stehen trotzdem da, ausgegraut, mit lesbaren
Einrichtungshinweisen. Die Zugangsdaten lassen sich jetzt hinterlegen und greifen, sobald die
Unterstützung erscheint.

Die Einrichtungsschritte je Anbieter stehen auf [Google](../providers/google.md),
[Microsoft](../providers/microsoft.md) und, für die Kalenderseite,
[CalDAV](../providers/caldav.md).

### Server in privaten Netzen

plMail lehnt eine eingetippte Serveradresse ab, wenn sie auf eine private, Loopback- oder
Link-Local-Adresse auflöst, damit niemand, der angemeldet ist, darüber den Datenbank-Container, den
Cloud-Metadaten-Endpunkt oder sonst etwas in seinem Netz erreicht
([warum](../internals/security-model.md)). Der Abschnitt ganz unten unter **Integrationen** listet
die Server, die trotzdem erlaubt sind: ein Baïkal oder Nextcloud zu Hause, ein NAS, ein Kalender-Feed
im LAN. Wer auf *„Server address must not point at a private network“* stößt, wird von der Meldung
selbst hierher geschickt.

- **Server erlauben** nimmt einen Hostnamen oder eine IP-Adresse, oder die ganze Adresse aus der
  Fehlermeldung — übernommen wird nur ihr Host, kleingeschrieben. Ein Host pro Zeile und keine
  Platzhalter: `*.lan` ließe jede angemeldete Person jeden Rechner im Netz erreichen, und genau das
  soll die Regel verhindern.
- **Unverschlüsseltes http erlauben** ist ein eigener Haken pro Host, für einen Server ohne
  Zertifikat. App-Passwörter gehen dann unverschlüsselt durchs Netz, setz ihn also nur für den Server,
  der ihn braucht. Ein Server, der ohne ihn erlaubt ist, braucht weiterhin `https://`.
- **Entfernen** wirkt bei der nächsten Anfrage: Verbindungen zu diesem Server synchronisieren dann
  nicht mehr und melden den Fehler für private Netze, und genau darum geht es.

Eine Änderung gilt sofort, ohne Neustart, und die Liste reist in einer
[Konfigurationssicherung](#sicherung) mit. Der Host einer oben festgelegten Serveradresse ist von
selbst erlaubt und muss hier nicht stehen, und eine festgelegte `http://`-Adresse erlaubt diesem Host
auch unverschlüsseltes http.

Das ersetzt seit v0.4.3 die Umgebungsvariablen `INTEGRATIONS_ALLOWED_HOSTS` und
`INTEGRATIONS_ALLOW_HTTP`. Keine von beiden wird noch gelesen; das Update übernimmt einmalig, was in
ihnen stand, in diese Liste.

## Push

Ein Bildschirm, und er dreht sich nur um Firebase. Web Push braucht hier nichts: Seine
VAPID-Schlüssel sind Umgebungsvariablen, einmalig von `app:push:generate-vapid-keys` geprägt, und
sie bedienen Browser, die installierte PWA und UnifiedPush-Distributoren gleichermaßen. Eine
Einstellungsseite, die sie schreibgeschützt neben einem editierbaren Firebase-Schlüssel zeigte,
würde nahelegen, dass sie von hier aus änderbar sind.

Firebase Cloud Messaging ist der Weg, auf dem eine **native Android-App** im Hintergrund
Benachrichtigungen empfängt, denn Android hat keinen anderen Push-Dienst, und eine gewöhnliche
Android-App kann kein Web Push sprechen. Es ist im vollen Sinne optional — wer einen
UnifiedPush-Distributor betreibt, braucht nichts davon, und die Browser-App rührt es nie an.

Zwei Dateien, und keine ist allein zu gebrauchen:

- **Der Dienstkonto-Schlüssel**, aus Firebase-Konsole → Projekteinstellungen → Dienstkonten → Neuen
  privaten Schlüssel erzeugen. So sendet der Server. Er wird verschlüsselt gespeichert wie alles
  andere, was diese Installation vorhält, und nie wieder angezeigt.
- **`google-services.json`**, aus Projekteinstellungen → Deine Apps → die Android-App. Damit
  initialisiert die *App* Firebase. Die plMail-Android-App ist ein Build, der an jede Installation
  ausgeliefert wird, während jede Installation ihr eigenes Firebase-Projekt hat — sie lässt sich
  also nicht einkompilieren. Die Werte werden stattdessen in der JMAP-Session veröffentlicht, und
  die App baut ihre `FirebaseOptions` zur Laufzeit. Sie stecken im APK jeder Firebase-App und sind
  ihrer Natur nach öffentlich, werden also im Klartext gespeichert.

  **Das Paket, das du registrierst**, wenn du die Android-App zum Firebase-Projekt hinzufügst, ist
  `de.pluetzner.plmail`, die App aus dem Play Store. Die auf GitHub veröffentlichten APKs wurden als
  `de.plmail.google` gebaut; ein Projekt, das nur dieses Paket registriert hat, funktioniert weiter
  wie bisher. Eine Datei mit mehreren Paketen ist in Ordnung: plMail veröffentlicht die aus dem Play
  Store, wenn sie dabei ist, dann `de.plmail.google`, sonst die erste App in der Datei.

**Ein Paar aus zwei verschiedenen Projekten wird abgelehnt, unter Nennung beider.** Nichts weiter
unten kann diesen Fehler erkennen: Die App registriert sich fröhlich gegen das eine Projekt, der
Server sendet fröhlich an das andere, jede Nachricht wird in eine Protokolldatei hinein abgelehnt,
und das Symptom der Nutzerin ist, dass Benachrichtigungen nicht funktionieren. Dieser Bildschirm
ist die einzige Stelle, an der beide Hälften in einer Hand liegen.

Dasselbe gilt für die falsche Datei. Die Firebase-Konsole bietet vier Downloads an, die allesamt
gültiges JSON sind, also benennt eine Ablehnung die Schlüssel, die der Datei fehlen, statt sie für
ungültig zu erklären.

Der Schalter ist von den Zugangsdaten getrennt, damit FCM abzuschalten nicht dasselbe ist wie den
Schlüssel zu verlieren. Er lässt sich erst umlegen, wenn beide Dateien vorliegen — zu früh
einzuschalten hieße, FCM jedem Client anzukündigen und dann jede Registrierung abzulehnen, was ein
Client nicht von einem Fehler auf seiner eigenen Seite unterscheiden kann. Genau dafür unterscheidet
die Plakette neben der Überschrift **Aktiv**, **Eingerichtet, abgeschaltet**, **Halb eingerichtet**
und **Nicht eingerichtet**.

Nichts davon braucht einen Neustart. Das ist der ganze Grund, warum hier eine Datenbankzeile steht
und keine Umgebungsvariable.

### Letzte Zustellungen

Unter dem Firebase-Formular, und es umfasst **beide** Transportwege: jeden Versuch, ein Gerät zu
wecken, neueste zuerst, filterbar nach Benutzerin, Transportweg und Ergebnis. Es gibt das, weil
Push das Einzige war, was dieser Server tat, ohne eine Spur zu hinterlassen — eine Benachrichtigung,
die nie ankam, sah genauso aus wie eine, die die Nutzerin nur nicht bemerkt hat, und der einzige
Beleg war eine Log-Zeile, die nur bei einem Fehler geschrieben wurde.

Jede Zeile ist ein Versuch: wann, welche Benutzerin, welches Gerät (die ID, die sich der Client
selbst gegeben hat), der Transportweg, was transportiert wurde, wie lange es gedauert hat und was
die Gegenstelle gesagt hat.

| Ergebnis | Bedeutet |
|---|---|
| **Angenommen** | Der Transportweg hat es genommen. Kein Beleg dafür, dass es angezeigt wurde — ein Beleg dafür, dass es übergeben wurde |
| **Fehlgeschlagen** | Abgelehnt oder nicht erreichbar, das Gerät bleibt bestehen. In der Detailspalte steht der Status oder der FCM-Fehlername |
| **Gerät entfernt** | Die Adresse hat sich als dauerhaft tot erwiesen (ein 410 oder `UNREGISTERED`) und die Subscription wurde gelöscht. Diese Zeile ist die einzige Erklärung dafür, warum das Gerät aus der Liste der Nutzerin verschwunden ist |
| **Übersprungen** | Es wurde nichts gesendet: Der Transportweg ist nicht eingerichtet, oder die Zeile kann ihn nicht adressieren. Kein Fehler — eine Installation, die noch nicht fertig eingerichtet ist |

Die Unterscheidung **Übersprungen** ist die, die man genau lesen sollte. Eine Installation ohne
VAPID-Schlüssel oder mit abgeschaltetem Firebase erzeugt pro Gerät und Zustandsänderung einen
übersprungenen Versuch, und das ist eine Antwort über die Einrichtung, nicht über ein kaputtes
Gerät.

**Was gepusht wurde, wird bewusst nicht aufgezeichnet.** Das Protokoll hält den *Typ* der Nutzlast
fest — `StateChange` oder `PushVerification` — und sonst nichts von ihr. Eine `StateChange` benennt
die Konten und Zustandsmarken, die sich bewegt haben; sie aufzubewahren würde diese Tabelle in ein
aufbewahrtes, für Administratorinnen lesbares Verzeichnis verwandeln, wann bei wem Mail ankommt —
und das ist eine größere Sache als die Frage, bei der es helfen würde.

Nutzerinnen sehen ihre eigene Hälfte davon, ohne die anderen, unter **Einstellungen →
Benachrichtigungen**: jedes registrierte Gerät mit Transportweg, ob der Verifikations-Handshake
abgeschlossen ist, und seiner letzten Zustellung.

Aufbewahrt wird 30 Tage, nächtlich weggeräumt von `app:monitoring:prune`; `--push-days=N` ändert das.

## SSO

Single Sign-on: der OpenID-Connect-Anbieter, über den sich Menschen bei plMail anmelden — Authentik,
Keycloak, Authelia und ähnliche. Ein Formular: der Issuer, die Client-ID und das Client-Secret aus
der Konsole des Anbieters, der Name, den der Login-Button trägt, und zwei Schalter dafür, wie Konten
zugeordnet werden. Die Seite zeigt die Redirect-URI, die du beim Anbieter einträgst, und einen Chip,
der sagt, ob die Anmeldung **An**, **An, aus der Umgebung** oder **Aus** ist.

Speichern gilt sofort. Das Client-Secret ist nur schreibbar, wie alle Zugangsdaten in diesem
Bereich: Das Feld zeigt ein gespeichertes nie an, und ein leeres Feld behält es. Die Einrichtung
Schritt für Schritt, was jeder Schalter tut, und die `OIDC_*`-Variablen, die einspringen, wenn hier
nichts gespeichert ist, stehen unter [Single Sign-on](../providers/oidc.md).

**Das ist die eine Admin-Seite, die entscheidet, wer sich anmelden kann.** Wer sie speichern kann,
kann plMail auf einen eigenen Anbieter zeigen lassen und sich als jedes Konto anmelden, das keinen
zweiten Faktor hat — lies die Seite oben, bevor du Admin-Konten vergibst.

## KI

Optional, standardmäßig aus, und plMail ist auch ohne einen vollständigen Mail-Client. Hier wird
nichts eingeschaltet, bis du es einschaltest. Mails gehen an den Modell-Host, den du einträgst, und
sonst nirgendwohin: Läuft das Modell auf einer Maschine, die dir gehört, verlässt nichts dein Netz.

**Anbieter** ist die API, die der Modell-Host spricht. Es gibt zwei:

| Anbieter | Was das ist | Was plMail damit kann |
|---|---|---|
| **Ollama** | Ein [Ollama](https://ollama.com)-Container, meist in deinem eigenen Netz | Alles auf dieser Seite |
| **OpenAI-kompatibel** | Alles, was `/chat/completions` und `/embeddings` im OpenAI-Format beantwortet: llama.cpp, vLLM, LM Studio, LiteLLM, ein gehosteter Anbieter oder Ollama unter `/v1` | Schreiben, Zusammenfassungen, Einsortieren und Suche. Nicht die Keep-alive-Felder und nicht **Jetzt vorwärmen** |

Das OpenAI-Format kann nicht fragen, was ein Host im Speicher hält, kann kein Modell geladen halten
und keines vorab laden. Ist dieser Anbieter gewählt, werden die beiden Keep-alive-Felder und **Jetzt
vorwärmen** weggeräumt, und die Karte zum Modell-Host unter **Admin → Performance** zeigt, ob der Host
antwortet und was die Aufrufe gekostet haben, ohne die Hälfte „im Speicher“. Die Werte bleiben
erhalten, beim Zurückwechseln geht also nichts verloren.

**Wählst du einen gehosteten Anbieter, gehen deine Mails an ihn.** Das Einsortieren schickt jede
ankommende Nachricht, die keine Regel erkannt hat; die Suche schickt jede Nachricht einmal zum
Indizieren und jede Suchanfrage; Schreibhilfe und Zusammenfassungen schicken das, worum du sie
bittest. Gehostete Anbieter rechnen meist pro Anfrage ab. plMail weicht nie auf einen anderen Host
aus und schickt nie etwas an eine Adresse, die du nicht eingetragen hast.

**Modell-Host** ist die Adresse. Bei Ollama ist das der Container, mit Port —
`http://10.0.0.5:11434`. Bei einem OpenAI-kompatiblen Endpunkt ist es die Wurzel der API samt
Version, etwa `https://api.example.com/v1`; plMail hängt `/chat/completions` und den Rest an genau
das, was du eintippst. Das **Token** ist der API-Schlüssel eines gehosteten Anbieters, oder du
brauchst es nur, wenn du den Host hinter etwas gestellt hast, das danach fragt; Ollama selbst hat
keine Authentifizierung. Es geht als Bearer-Token
mit jeder Anfrage an diese Adresse und ist für diese Adresse gespeichert: Änderst du den Modell-Host,
ohne ein Token einzutippen, wird das gespeicherte verworfen. So landet es nie bei einem Host, für den
es nicht ausgestellt wurde. Ein Wechsel des Anbieters zählt als Wechsel der Adresse. Weiterleitungen
werden nicht verfolgt, sobald ein Token mitgeht, und bei einem OpenAI-kompatiblen Endpunkt nie: Die
Antwort wird als der Status gemeldet, der sie ist.

**Zusätzliche Header** sind für das, was vor dem Modell steht und mehr als ein Token verlangt: ein
Reverse-Proxy mit Basic Auth, ein Zero-Trust-Gateway, das eine Client-ID und ein Secret will, ein
Routing- oder Logging-Gateway mit eigenem Schlüssel, ein Anbieter, der ein Projekt per Header wählt.
Schreib einen pro Zeile als `Name: Wert`:

```
CF-Access-Client-Id: 1a2b3c.access
CF-Access-Client-Secret: …
```

Sie gehen mit jeder Anfrage an den Modell-Host, bei beiden Anbietern, und werden verschlüsselt
gespeichert. Die Seite nennt die Namen dessen, was hinterlegt ist, und zeigt nie wieder einen Wert.
Lässt du das Feld leer, bleiben sie; tippst du etwas ein, ersetzt das alle; **Gespeicherte Header
entfernen** verwirft sie. Wie das Token werden sie verworfen, wenn sich Adresse oder Anbieter ändern.
Ein hier eingetippter `Authorization`-Header geht anstelle des Tokens, so schreibt man Basic Auth.
Die Header, die plMail selbst setzt, `Host`, `Content-Type`, `Content-Length` und ähnliche, werden
abgelehnt. Der Einrichtungsassistent lässt dieses Feld weg; es steht nur unter Admin → KI.

Zwei Modelle, weil die Aufgaben verschieden sind. Das **Schreib-Modell** sollte instruction-tuned
sein und wird zum Entwerfen und Einsortieren benutzt; das **Such-Modell** ist ein Embedding-Modell
und meist deutlich kleiner. `llama3.1:8b` und `qwen3-embedding:0.6b` sind brauchbare Startpunkte.
Beide musst du vorher auf dem Host ziehen — plMail lädt nie ein Modell herunter.

### Suche auf einem eigenen Modell-Host

**Die Suche nutzt einen anderen Modell-Host** gibt dem Such-Modell einen eigenen Anbieter, eine
eigene Adresse, ein eigenes Token und eigene zusätzliche Header. Das ist standardmäßig aus, und
solange es aus ist, fragt die Suche den Modell-Host oben wie alles andere auch.

Die beiden Aufgaben wollen oft verschiedene Maschinen. Schreiben will das größte Modell, das du
betreiben oder mieten kannst. Die Suche will ein kleines, das ständig gefragt wird: bei jeder
Suchanfrage, und einmal für jede Nachricht eines Postfachs, um sie zu indizieren. Zwei Aufteilungen
kommen am häufigsten vor:

| Schreiben | Suche | Warum |
|---|---|---|
| Ein gehosteter, OpenAI-kompatibler Endpunkt | Ein Ollama zu Hause | Gute Entwürfe ohne eigene große GPU, während das Postfach auf einer Maschine indiziert wird, die dir gehört, und nichts pro Nachricht abgerechnet wird |
| Ein Ollama zu Hause | Ein anderer Host | Die GPU, die schreibt, wird nicht vom Indizieren unterbrochen |

Jeder Host bekommt nur sein eigenes Token und seine eigenen Header. Ein Such-Host ohne Token
bekommt keines; er leiht sich nie das des anderen. **Testen** fragt beide Hosts, jeden nach dem
Modell, das bei ihm liegt.

**Der Index gehört zum Modell, nicht zur Adresse.** Ziehst du die Suche auf einen anderen Host um,
der dasselbe Modell unter demselben Namen anbietet, bleibt der vorhandene Index erhalten. Ein anderer
Modellname ist ein neuer Index, wie schon immer: Starte einen Durchlauf über die Karte unten. Ist der
Name gleich, das Modell aber nicht, kann plMail das nicht erkennen; gib ihm einen anderen Namen, sonst
werden alte und neue Vektoren zusammen durchsucht und die Ergebnisse sind schlecht.

Das Keep-alive des Such-Modells wird angezeigt, wenn der Host, auf dem die Suche läuft, ein Ollama
ist, egal welcher der beiden das ist. Die Karte zum Modell-Host unter **Admin → Performance** liest
den Host, der schreibt, und sagt nichts über ein Such-Modell, das woanders liegt. Der
Einrichtungsassistent lässt das weg; es steht nur unter Admin → KI.

### Zum Such-Modell gehören zwei Einstellungen, und die sind nicht optional

Unter dem Such-Modell stehen eine **Anweisung für die Suchanfrage** und eine **Mindest-Ähnlichkeit**,
und die drei Felder sind in Wahrheit eine einzige Entscheidung. Zwei davon von verschiedenen Modellen
ergeben eine Suche, die selbstbewusst falsch ist statt sichtbar kaputt — und das ist die
unangenehmste Art zu scheitern: Die Ergebnisse sehen sortiert und vollständig aus und haben mit
deiner Frage nichts zu tun.

- Die **Anweisung** wird vor deinen Suchtext gesetzt, bevor daraus ein Vektor wird. Die meisten
  Embedding-Modelle sind darauf trainiert, gesagt zu bekommen, welche Seite einer Suche sie gerade
  vor sich haben — eine Anfrage ohne diese Kennzeichnung behandeln sie wie ein weiteres Dokument und
  landen damit bei dem, was am meisten nach Standardtext aussieht: Login-Links und Newsletter. Es
  betrifft ausschließlich Suchanfragen, du musst deine Mail dafür also nie neu indexieren.
- Die **Mindest-Ähnlichkeit** sagt, wie nah ein Treffer sein muss, von 0 bis 1. Jedes Modell hat
  seine eigene Skala, und es gibt keine Zahl, die zweimal richtig ist. Zu hoch findet nichts, zu
  niedrig liefert das ganze Postfach in beliebiger Reihenfolge.

Die **Voreinstellungen** darüber füllen alle drei Felder auf einmal — mit Modellen, gegen die dieses
Release tatsächlich gemessen wurde, jeweils mit einer Zeile dazu, was sie gut und was sie schlecht
können. Das Modellfeld bleibt freier Text, du kannst also betreiben, was du willst; wenn du aber
einen Namen einträgst, der nicht dabei ist, gehören Anweisung und Schwelle dir — für beide gibt es
keine sinnvolle Vermutung, die plMail für dich anstellen könnte.

`qwen3-embedding:0.6b` ist die Voreinstellung, weil es mehrsprachig ist. Für ein Postfach, das nicht
nur eine Sprache spricht, zählt das mehr als jeder Benchmark-Wert.

**Testen** fragt den Host, was er bereithält, ohne etwas zu speichern. Nutz das, bevor du speicherst:
Es sagt dir den Unterschied zwischen „unter der Adresse hat nichts geantwortet“ und „der Host hat
geantwortet, hat aber nicht das Modell, das du eingetragen hast“ — und das führt an zwei ganz
verschiedene Stellen.

Bei einem OpenAI-kompatiblen Endpunkt liest Testen dessen Modell-Liste unter `/models`. Dabei
unterscheidet es drei weitere Antworten: Der Host hat das Token abgelehnt, unter der Adresse
antwortet etwas, das nicht die API ist (meist eine Anmeldeseite), und unter der Adresse gibt es
keine Modell-Liste. Das Letzte heißt meistens, dass der Adresse ihr `/v1` fehlt. Einige Server haben
keine Liste und funktionieren trotzdem, deshalb ist es eine Warnung und kein Urteil: Speichere und
probier einen Entwurf aus.

### Wie lange die Modelle geladen bleiben

Dieser Abschnitt handelt von Ollama. Ein OpenAI-kompatibler Endpunkt entscheidet selbst, was er
geladen hält, und die Felder unten werden für ihn nicht angezeigt.

Ollama wirft ein Modell ein paar Minuten nach der letzten Anfrage aus dem Speicher, und es wieder
von der Platte zu lesen ist die ganze Wartezeit beim ersten „Hilf mir schreiben“ nach einer Pause —
ein 20-GB-Modell braucht dafür Dutzende Sekunden, in denen der Host überhaupt nichts liefert. Mit
**Schreib-Modell geladen lassen für** und **Such-Modell geladen lassen für** legst du fest, wie lange
plMail den Host bittet, das jeweilige Modell zu halten.

Trag eine Dauer ein — `5m`, `30m`, `4h` — oder einfach eine Zahl in Sekunden. `-1` lässt das Modell
dauerhaft geladen, `0` entlädt es nach jeder Anfrage. Je länger, desto schneller kommt die erste
Antwort; der Host hält den Speicher dafür die ganze Zeit belegt, ob ihn jemand braucht oder nicht.

Beide starten bei `5m` — das ist Ollamas eigene Voreinstellung. plMail ändert also von sich aus
nichts daran, wie dein Host sich verhält; die Felder sagen nur, was ohnehin schon passiert.

**Für das Such-Modell lohnt sich `-1`**, und es ist nur deshalb nicht voreingestellt, weil plMail
nicht sehen kann, wie viel Speicher dein Host hat. Dieses Modell ist klein und wird ständig
gebraucht — bei jeder Suche nach Bedeutung und bei jeder Nachricht, die indiziert wird. Es
festzuhalten kostet meist kaum Speicher und spart jedes Mal eine Wartezeit. Wenn der Host den
Speicher übrig hat, stell es um.

Lass ein Feld **leer**, dann schickt plMail gar nichts mit, und es gilt, was am Host selbst in
`OLLAMA_KEEP_ALIVE` steht. plMail kann diese Variable nicht lesen — ein leeres Feld ist also die
einzige Möglichkeit zu sagen „das überlasse ich dem Host“.

**Jetzt vorladen** lädt das Schreib-Modell sofort und sagt dir, wie lange das gedauert hat. „Modell
in 41 s geladen“ heißt: es kam von der Platte. „Modell in 30 ms geladen“ heißt: es war schon im
Speicher und der Klick hat nichts gebracht. Praktisch nach einem Neustart — und um herauszufinden,
was ein kalter Ladevorgang auf deiner Hardware wirklich kostet, bevor du entscheidest, wie lange du
das Modell hältst.

### Die sechs Funktionen sind einzeln schaltbar

Sie kosten sehr Unterschiedliches, und es hat sehr unterschiedliche Folgen, wenn das Modell danebenliegt.

| | Was es tut | Wann es läuft |
|---|---|---|
| **Nach Bedeutung suchen** | Ergänzt Treffer, die zu dem passen, was du gemeint hast | Bei jeder Suche, und einmal über dein Postfach |
| **Mail in Tabs einsortieren** | Setzt eine Kategorie, wenn keine Regel gegriffen hat | Bei jeder eingehenden Nachricht |
| **Beim Schreiben helfen** | Bietet Entwürfe und Umformulierungen im Editor an | Nur wenn du fragst |
| **Konversationen zusammenfassen** | Schreibt einen kurzen Abriss eines langen Gesprächs | Nur wenn jemand darum bittet |
| **Kontakthilfe** | Liest einen Kontakt aus eingefügtem Text und schlägt Änderungen an einem Kontakt anhand der Signatur seiner letzten Mail vor | Nur wenn jemand auf **Mit KI verbessern** klickt |
| **Nachrichten übersetzen** | Übersetzt eine Nachricht in die Sprache der Person, die sie liest | Nur wenn jemand auf **Übersetzen** klickt |

Beim Einsortieren solltest du am ehesten vorsichtig sein: Es läuft unbeaufsichtigt. Es kann immer nur
den Stichentscheid geben — wenn ein Header, ein Gmail-Label oder die Tatsache, dass du der Person
schon geschrieben hast, die Kategorie bereits bestimmt hat, wird das Modell gar nicht gefragt.
Ausschalten erfordert kein Aufräumen.

Drei Dinge sorgen dafür, dass das Einsortieren ankommender Mail nicht im Weg steht:

- **Nur aktuelle Mail wird beim Eintreffen einsortiert.** Nach Mail aus den letzten 30 Tagen wird
  sofort gefragt. Wenn du ein Konto hinzufügst, wird der Rest des Postfachs danach einsortiert, im
  Hintergrund, die neueste zuerst, und erst, wenn der Import abgeschlossen ist — ein erster Import
  besteht also nicht aus stundenlangen Modellaufrufen, hinter denen neue Mail wartet.
- **Importierte Mail wird nur bis zu einem Alter einsortiert.** **Importierte Mail einsortieren bis
  (Tage alt)** legt fest, wie weit ein Import und dieser Durchlauf im Hintergrund zurückgehen: 30 Tage
  als Vorgabe. Auf einem langsamen Modell-Host ist das der Unterschied zwischen einem Nachmittag und
  mehreren Tagen — bei zwanzig Sekunden pro Nachricht sind 14.000 Mails rund 70 Stunden Rechenzeit.
  Nach älterer Mail wird nie gefragt. Sie behält den Tab, den die normalen Regeln ihr gegeben haben —
  Gmails eigene Kategorie, die Header eines Newsletters oder einer Mailingliste, die Tatsache, dass
  du dem Absender schreibst — und **Allgemein**, wenn nichts davon gegriffen hat, und die Suche
  findet sie wie jede andere Mail. Neue Mail wird immer einsortiert, egal welches Datum sie trägt.
  `0` sortiert alles ein. Um die ältere Mail einmal einsortieren zu lassen, wann du willst, führe
  `php bin/console app:ai:classify-backlog --any-age --limit=20000` aus (mit `--email=` für die Mail
  einer Person). Eine kleinere Zahl hält auch ältere Mail an, die schon in der Warteschlange steht.
- **Auf den Assistenten warten, bevor neue Mail in einem Tab erscheint.** Für alle, die ihre Mail
  vom Assistenten sortieren lassen, bleibt neue Mail für den Moment, den der Assistent braucht, aus
  den Posteingangs-Tabs heraus — sie erscheint dann einmal, im richtigen Tab, statt in einem
  aufzutauchen und in einen anderen zu wandern. **Höchstens warten** ist die Obergrenze, 60
  Sekunden als Vorgabe: Danach wird die Mail dort angezeigt, wo die normalen Regeln sie einordnen,
  und verschoben, falls der Assistent später antwortet. Es ist eine Obergrenze, nicht die
  Wartezeit — ein bereits geladenes Modell antwortet in ein, zwei Sekunden.
  Die Zeile darunter nennt, wie lange Mail in den letzten 7 Tagen tatsächlich zurückgehalten wurde
  und wie oft die Wartezeit ablief — ist das meistens der Fall, ist dein Modell-Host zu langsam,
  als dass sich das Warten lohnt, und du kannst es abschalten. Mail aus einem ersten Import wird
  nie zurückgehalten.

Die Schreibhilfe ersetzt nie, was du geschrieben hast. Sie hängt an, dein Original bleibt stehen.

Zusammenfassungen sind der größte Prompt der sechs. Sie nutzen dasselbe Schreibmodell, aber ein ganzes
Gespräch ist eine deutlich größere Eingabe als ein Entwurf: Auf einem 30B-Modell mit einer GPU
rechne mit rund einer Minute für die erste Zusammenfassung nach einer ruhigen Phase und etwa der
Hälfte, solange das Modell warm ist. Die GPU ist die ganze Zeit belegt, auf einer geteilten Maschine
merken das also alle. Von allein wird nie etwas zusammengefasst — keine eingehende Nachricht, kein
nächtlicher Durchlauf — und eine geschriebene Zusammenfassung wird aufbewahrt und wieder angezeigt,
das zweite Öffnen derselben Konversation kostet also nichts.

Die Kontakthilfe schickt Text über andere Menschen: was jemand in einen neuen Kontakt eingefügt hat,
oder einen gespeicherten Kontakt zusammen mit dem Signaturblock der neuesten Mail, die dieser Kontakt
geschickt hat — der Teil unter `-- ` oder unter der Grußformel („Viele Grüße“), nie der Text der Mail.
Eine Mail mit keinem von beiden schickt nichts aus dieser Mail. Nichts, was sie vorschlägt, wird
gespeichert, bevor die Person es anhakt und den Kontakt speichert. Ohne sie funktioniert das Einfügen
trotzdem: plMail liest den Text nach Regeln, nur der Knopf, der das Modell fragt, fällt weg.

Das Übersetzen schickt den eigenen Text einer Nachricht — ohne die zitierte frühere Mail und bis etwa
6.000 Zeichen — an das Schreibmodell, und die Antwort ist so lang wie die Nachricht. Ohne GPU ist das
pro Aufruf die langsamste der sechs Funktionen: Die ganze Übersetzung entsteht auf der CPU, ein paar
Wörter pro Sekunde, eine lange Nachricht braucht also Minuten und hält so lange einen PHP-Worker. Eine
Übersetzung wird pro Nachricht und Sprache aufbewahrt, das erneute Öffnen kostet also nichts. Auf das
Modell kommt es hier mehr an als irgendwo sonst, weil die Person das Ergebnis nicht an einer Sprache
prüfen kann, die sie nicht liest: Ein kleines Modell schreibt flüssigen Text mit dem falschen
Wochentag darin. Probier deins an einer Nachricht aus, deren Original du lesen kannst, bevor du es für
andere einschaltest.

### Suchen nach Bedeutung braucht einmal einen Durchlauf

Die semantische Suche findet nur Mail, die indexiert wurde, und das Einschalten allein indexiert
nichts. Alles, was schon im Postfach liegt, braucht einen Durchlauf:

```bash
docker compose exec php php bin/console app:ai:embed-mailbox --email=du@example.com
```

Das läuft auf dem Maintenance-Worker in Häppchen und dauert bei einem großen Postfach Stunden. Du
darfst es unterbrechen und wiederholen — was schon eingebettet ist, wird übersprungen, ein zweiter
Lauf kostet also fast nichts. Ein Wechsel des Such-Modells macht alle gespeicherten Vektoren
ungültig; genau so forderst du ein neues Einbetten an: Modell ändern, Durchlauf noch einmal starten.

Die normale Suche bleibt davon völlig unberührt. Ist der Modell-Host aus oder der Durchlauf nie
gelaufen, sucht plMail genau wie immer.

### Eine Zusammenfassung wird einmal geschrieben und dann aufbewahrt

Wenn jemand zum ersten Mal fragt, schreibt plMail die Zusammenfassung und legt sie zur Konversation
ab — die nächste Person, die sie öffnet, oder dieselbe morgen, liest sie ohne Wartezeit. Ob sie noch
stimmt, findet plMail selbst heraus: Es vergleicht, was die Konversation *jetzt* sagt, mit dem, was
zusammengefasst wurde. Eine eingehende Antwort macht die Zusammenfassung damit veraltet, während
Lesen, Markieren oder Labeln der Konversation das nicht tut.

Eine veraltete Zusammenfassung wird trotzdem angezeigt, ausgegraut, mit dem Datum und einem Knopf,
um eine neue zu schreiben. Meistens stimmt sie noch weitgehend, und sie zu verstecken würde die
Wartezeit wegwerfen, die jemand schon bezahlt hat.

Ein Wechsel des **Schreibmodells** sorgt dafür, dass keine gespeicherte Zusammenfassung mehr
angezeigt wird — genauso, wie ein Wechsel des Such-Modells alle gespeicherten Vektoren ungültig
macht: Eine Zusammenfassung von einem Modell, das du nicht mehr betreibst, ist nicht deine
Zusammenfassung. Aufräumen musst du nichts — der alte Text wird schlicht nicht mehr angeboten und
beim nächsten Fragen ersetzt.

### Neue Mail wird nach einer Suche indexiert, und einmal pro Nacht

Mail wird **nicht** in dem Moment indexiert, in dem sie ankommt. Indexieren kostet pro Nachricht
eine Anfrage an den Modell-Host, und ausgerechnet nach der Mail, die du gerade gelesen hast, suchst
du am seltensten — plMail wartet deshalb auf einen von zwei Momenten:

- **Direkt nach einer Suche.** Für die Suche nach Bedeutung wird das Such-Modell geladen, um deine
  Anfrage in einen Vektor zu verwandeln, und das Indexieren benutzt genau dasselbe Modell — solange
  es also geladen und warm ist, indexiert plMail im Hintergrund still einen kleinen Schwung deiner
  neuesten noch nicht indexierten Mail. Deine Suche wartet nicht darauf, und es passiert höchstens
  alle paar Minuten, egal wie viel du suchst.
- **Einmal pro Nacht**, als Absicherung, damit Mail auch dann findbar wird, wenn du länger nicht
  gesucht hast.

In der Praxis heißt das: Mail, die vor ein paar Minuten angekommen ist, ist noch nicht nach
Bedeutung findbar. Die normale Suche findet sie sofort, wie immer, und eine Suche reicht meistens,
um den Rest nachzuziehen.

Ein Postfach, das weit hinterherhängt — die Funktion wurde letzte Woche eingeschaltet, oder du hast
das Such-Modell gewechselt —, ist nicht der Fall für den nächtlichen Durchlauf. Der hat mit Absicht
eine Obergrenze pro Postfach. Nimm dafür `app:ai:embed-mailbox` von oben, und schau unter
**Administration → KI**, wie weit er gekommen ist.

## Standardaussehen

Womit neue Konten anfangen. Stell das gewünschte Aussehen in deinen eigenen Einstellungen ein, wo du
es siehst, und klick dann auf **Mein Aussehen verwenden**. Das kopiert dein Theme, deine Farben, den
Hintergrund (auch ein hochgeladenes Bild), die Einstellungen der Nachrichtenliste und dein
[eigenes CSS](appearance.md#eigenes-css). Jedes Konto, das danach entsteht, durch dich oder durch
Single Sign-on, beginnt mit einer eigenen Kopie und kann alles daran ändern.

Wer schon ein Konto hat, behält sein Aussehen. **Auf Standard zurücksetzen** unter
**Einstellungen → Darstellung** gibt ihnen das Standardaussehen, ohne die Einstellungen der
Nachrichtenliste und ohne das CSS; **Vorgabe dieses Servers einfügen** auf ihrer Seite Eigenes CSS
bietet das CSS an.

**CSS für neue Konten** lässt sich auch hier bearbeiten, um eine Regel zu berichtigen, ohne sie
selbst zu tragen. CSS, das für ein Theme gemacht ist, kann auf einem anderen unlesbar sein. Halte es
also allgemein, oder schreib es für das Theme, zu dem es gehört (`html[data-theme="…"]`).

**Zurück zu dem von plMail** entfernt das Standardaussehen und sein CSS. Eine
Konfigurationssicherung enthält beides, aber nicht das Bild.

## Absenderbilder

Ob plMail Bilder für die Leute nachschlagen darf, die deinen Benutzern schreiben: Firmenlogos (BIMI)
und Website-Symbole von der Domain des Absenders, und Gravatar oder Libravatar für Benutzer, die das
möchten. Aus, bis du es einschaltest, denn danach schickt dein Server Anfragen, die er vorher nicht
geschickt hat, an Hosts, die sich aussucht, wer deinen Benutzern schreibt.

Das Nachschlagen läuft auf dem Maintenance-Worker, nie während eine Seite gezeichnet wird, und kein
Browser eines Benutzers spricht mit diesen Diensten. Jede Adresse und jede Domain wird einmal für den
ganzen Server nachgeschlagen. Beim Einschalten werden die Leute nachgeschlagen, die jedem Benutzer in
den letzten 90 Tagen geschrieben haben, höchstens tausend pro Benutzer; danach neue Absender, sobald
ihre Mail ankommt. Eine tägliche Runde (`app:sender-pictures:refresh`) fragt Antworten, die älter als
einen Monat sind, erneut ab, vergisst Absender, die seit sechs Monaten nicht geschrieben haben, und
löscht Dateien, die nichts mehr benutzt. Die Bilder liegen unter `uploads/sender-pictures` im
Speicher-Volume.

Jede Anfrage folgt denselben Regeln wie der Bild-Proxy: nur https, nie eine Adresse in einem privaten
Netz, höchstens drei Weiterleitungen und eine Größengrenze. Ein Bild wird neu gezeichnet, bevor es
gespeichert wird, und ein SVG-Logo wird auf seine Zeichnung zurückgeschnitten.

Ausschalten stoppt neues Nachschlagen und nimmt alle nachgeschlagenen Bilder sofort von allen Seiten.
Fotos an Kontakten und die eigenen Profilbilder der Benutzer werden in jedem Fall gezeigt: Sie liegen
schon auf diesem Server. Welche Arten sie möchten, wählt jeder Benutzer weiterhin selbst unter
**Einstellungen → Lesen & Schreiben → Lesen**. Eine Konfigurationssicherung enthält diesen Schalter.

### Die Bilder deiner Benutzer ausliefern (Libravatar)

Die zweite Karte auf derselben Seite dreht die Richtung um: plMail beantwortet die Mailprogramme,
Forges und Websites anderer Leute mit dem Profilbild, das deine Benutzer hier ausgesucht haben, als
[Libravatar](https://www.libravatar.org)-Server. Es ist aus, bis du es einschaltest, und auch dann
liefert es das Bild eines Benutzers nur aus, wenn er das selbst unter **Einstellungen → Profil**
einschaltet. Für alle anderen, und solange der Schalter aus ist, antwortet plMail, als kenne es die
Adresse nicht, damit niemand damit herausfinden kann, wer hier ein Konto hat.

Ein Libravatar-Programm findet den Server für eine Adresse über einen DNS-Eintrag bei der Domain der
Adresse. Die Karte listet jede Domain, unter der deine Benutzer Adressen haben, mit dem genauen
Eintrag, den sie braucht, und dem Host aus **Admin → Adresse**:

```
_avatars-sec._tcp.example.com. 3600 IN SRV 0 0 443 mail.example.com.
```

**DNS prüfen** schlägt jeden nach und sagt, was es gefunden hat. **OK** heißt, der Eintrag nennt
diesen Server auf Port 443. **Noch kein Eintrag** heißt, er muss noch angelegt werden. **Zeigt auf**
nennt einen anderen Server, also entweder einen Tippfehler oder eine Domain mit eigenem
Avatar-Server. **Falscher Port** heißt, der Eintrag nennt diesen Server auf einem anderen Port als
443. Domains von Mailanbietern wie Gmail oder Fastmail stehen ohne Eintrag unter der Liste: Dort kann nur
der Anbieter Einträge anlegen, und diese Benutzer bekommen ihr Bild stattdessen von Gravatar oder
Libravatar.

DNS ist nicht alles, und die Karte sagt das auch: Die öffentliche Adresse muss https sein, mit einem
Zertifikat, das Browser akzeptieren (ein selbst signiertes lehnen die Programme stillschweigend ab),
und `/avatar/` auf diesem Host muss aus dem Internet erreichbar sein. Hinter einem Reverse Proxy
musst du diesen Pfad durchreichen. Die Route beantwortet die Anfragen der Spezifikation vollständig:
ein Bild per MD5 oder SHA-256 einer Adresse, jede Größe von 1 bis 512 Pixeln und den `d=`-Standard
des Programms, wenn es kein Bild gibt. Jede Client-IP bekommt höchstens 600 Anfragen in zehn Minuten. Eine Konfigurationssicherung
enthält den Schalter und die Entscheidung jedes Benutzers.

## Systemmail

Woher plMails eigene Mail kommt: Einladungen und Links zum Zurücksetzen des Passworts. Wähle unter
**Senden von** ein Postfach und eine seiner Adressen: Ein Alias wie `noreply@` hält Antworten aus
dem Posteingang einer Person heraus. Die Liste enthält die Postfächer, die eine Administratorin
eingerichtet hat, und deine eigenen, nie das eigene Postfach einer anderen Person. Die Mail geht über
den eigenen Postausgang dieses Postfachs hinaus, so wie Mail, die du schreibst, und eine Kopie landet
in seinem Ordner Gesendet. Ein eigener Mailserver muss nicht eingerichtet werden, und `MAILER_DSN`
spielt keine Rolle ([Konfiguration](../install/configuration.md)).

**Test an mich senden** schickt vom gespeicherten Absender eine kurze Nachricht an deine eigene
Adresse, in deiner Sprache, und sagt, ob sie hinausging.

Die Seite gibt es, ob Teamfunktionen an sind oder nicht: Ein Haushalt braucht einen Link zum
Zurücksetzen so sehr wie ein Team. Ohne Absender wird nichts gemailt: Die Anmeldeseite zeigt kein
**Passwort vergessen?**, und Links für Einladungen und zum Zurücksetzen kopierst du stattdessen auf
der Seite der Person (unten). Ein Absender zählt nicht mehr als solcher, wenn sein Postfach entfernt
wird, das Senden ausgeschaltet bekommt oder die Adresse verliert.

## Benutzer

Eine durchsuchbare, seitenweise Liste aller, die sich anmelden können, mit dem Zeitpunkt der
letzten Anmeldung und der Angabe, ob die Zwei-Faktor-Authentifizierung an ist.

**Benutzer hinzufügen** nimmt eine E-Mail-Adresse, einen Namen, ein erstes Passwort von
mindestens zwölf Zeichen und ein Häkchen **Administrator**. Die Untergrenze für die Länge ist
absichtlich höher, als du sie für dich selbst wählen würdest: Wer dieses Passwort wählt, ist
nicht die Person, die es benutzen wird, die Länge ist also das einzige verfügbare Mittel.

Setze das Häkchen **Einladen statt Passwort festlegen** und lass das Passwort leer, dann wählt die
Person ihr eigenes über einen Einmallink, sieben Tage gültig. Ist [Systemmail](#systemmail)
eingerichtet, bekommt sie den Link per Mail, in deiner Sprache, bis sie eine eigene wählt; sonst
öffnest du sie und kopierst den Link, um ihn selbst weiterzugeben.

### Links für Einladung und Zurücksetzen

Das Bearbeitungsformular jeder anderen Person hat einen Kasten **Einladung**, solange sie nie ein
Passwort hatte, und danach einen Kasten **Passwort zurücksetzen**. **Einladung senden** oder **Link
zum Zurücksetzen senden** mailt ihr einen Link vom Absender der Systemmail. **Link holen** zeigt den
Link zum Kopieren, mit oder ohne Absender. In beiden Fällen gilt:

- Der Link gilt einmal: eine Einladung sieben Tage, ein Zurücksetzen eine Stunde.
- Ein neuer Link ersetzt den vorigen derselben Art, es gilt also der zuletzt gesendete oder
  kopierte.
- Wählt die Person ihr Passwort, enden alle ihre Links, und sie wird auf jedem Gerät abgemeldet,
  das sie angemeldet hielt.

Ein kopierter Link ist ein Weg hinein für jeden, der ihn hat, dich eingeschlossen, bis er benutzt
wird oder abläuft. Das ist der Preis dafür, die Konsole nicht zu brauchen. Drei Dinge stehen
weiterhin im Weg: Der zweite Faktor der Person wird weiter abgefragt, ihre Schlüssel sind durch ein
Passwort gesperrt, das niemand mit ihr gewählt hat (siehe
[Verschlüsselung](encryption.md#nach-einem-passwort-reset)), und sie merkt es, weil ihr altes
Passwort nicht mehr geht. Auf deinem eigenen Formular erscheint der Kasten nicht; dein eigenes
Passwort ist unter **Einstellungen → Sicherheit**.

Zwei Dinge kann eine Administratorin weiterhin nicht tun, aus einem Grund — eine Admin-Sitzung darf
kein zweiter Weg in jedes Postfach dieser Installation werden:

- **Jemandem den zweiten Faktor abnehmen.** Das ist `app:user:2fa-disable` auf der Konsole, und
  nur dort.
- **Die Mail von irgendjemandem lesen.** Nichts in diesem Bereich fasst eine Nachricht an, und die
  einzigen Konten, die er anfasst, sind die Postfächer, die eine Administratorin einrichtet (unten);
  deren Passwörter zeigt er nie.

Das Suchfeld filtert nach Adresse und Name, ab dem ersten Zeichen. Es ist ein einfacher
Teilstring-Vergleich, `an` findet also sowohl Anna als auch Yohanna.

### Postfächer für eine Person

Solange die Team-Funktionen an sind, hat das Bearbeiten-Formular jeder Person eine Karte
**Postfächer**. **Postfach hinzufügen** richtet ein Postfach für sie ein, mit demselben Formular wie
**Einstellungen → Konten → Konto hinzufügen**, und auch **Verbindung testen** funktioniert dort. Die
Person besitzt es wie jedes andere Postfach; es ist als **verwaltet** markiert, und das heißt:

- es erscheint bei ihr, ohne dass sie etwas einrichten muss,
- das gespeicherte Passwort sieht niemand, auch du nicht: Lässt du das Feld beim Bearbeiten leer,
  bleibt es,
- sie kann es nicht entfernen, nur ausblenden,
- seine Servereinstellungen kann sie nur ändern, wo die Richtlinie **Servereinstellungen verwalteter
  Postfächer ändern** an ist (sie ist aus, bis du sie änderst),
- Spitzname, Farbe, Absendername und Signatur ändert sie weiter selbst.

Ein Postfach über eine [Organisations-Anmeldung](#organisations-anmeldungen) wird nie für eine
Person eingerichtet: Es gehört der Organisation, ist also ein
[Organisationspostfach](#organisationspostfächer) und wird unter **Team → Postfächer** eingerichtet.
Eines, das vorher für eine Person hinzugefügt wurde, bleibt ihres; die Schaltfläche *… zum
Organisationspostfach machen* in seiner Zeile unter [Postfächer](#postfächer) verschiebt es.

Ein verwaltetes Postfach zählt nicht zur **Höchstzahl an Postfächern**, und **Eigene Postfächer
hinzufügen** auf **Nein** hält dich nicht davon ab, eines einzurichten. Die Karte listet die
verwalteten Postfächer, mit dem Stift für die Servereinstellungen und dem Papierkorb zum Entfernen;
die Postfächer, die die Person selbst hinzugefügt hat, werden nur gezählt, denn die zu ändern ist
nicht deine Sache. Ein Postfach, das seine Besitzerin ausgeblendet hat, sagt das in seiner Zeile.

Solange die Team-Funktionen aus sind, ist ein verwaltetes Postfach ein gewöhnliches: Die Besitzerin
kann es bearbeiten und entfernen, und die Karte ist nicht da. Die Markierung bleibt erhalten und
gilt wieder, sobald die Team-Funktionen wieder an sind. Die Konfigurationssicherung enthält sie.

### Ein Konto abschalten

Das Schloss in einer Zeile schaltet das Konto ab. Die Person kann sich nicht mehr anmelden, jedes
mit einem App-Passwort verbundene Mail-Programm hört ebenfalls auf, und eine noch offene Sitzung
endet beim nächsten Seitenaufruf — aber **nichts von ihr wird angefasst**. Adresse, Name, Passwort,
zweiter Faktor, Konten, Mails und Labels bleiben genau dort, wo sie waren, und das offene Schloss
schaltet das Konto wieder ein.

Das ist die Antwort auf eine Kollegin im Urlaub, ein Gerät, das kompromittiert aussieht, oder
jemanden, dessen Zugang ruhen soll, während der Grund geklärt wird. Es ist bewusst nicht dieselbe
Entscheidung wie das Entfernen, das sich nicht zurücknehmen lässt.

Dein **eigenes** Konto abzuschalten wird abgelehnt, aus demselben Grund, aus dem du es nicht
entfernen kannst: Es ist ein Klick davon entfernt, dass es niemanden mehr gibt, der es rückgängig
machen kann. Ein Konto wieder **einzuschalten** wird nie abgelehnt — genau das Konto, das es am
ehesten braucht, wäre von einer strengeren Regel eingesperrt worden.

Ein abgeschaltetes Konto trägt in der Liste die Markierung **Abgeschaltet** und bleibt, wo es war,
auffindbar über dieselbe Suche wie zuvor. Wer abgeschaltet ist und sich anmelden will, erfährt, dass
die Administration das Konto abgeschaltet hat — aber erst, nachdem das richtige Passwort getippt
wurde, damit das Anmeldeformular kein Weg ist, herauszufinden, welche Adressen dieser Installation
abgeschaltet sind.

### Jemanden entfernen

**Benutzer entfernen** ist ein weiches Löschen. Die Adresse und der Anzeigename werden
freigegeben — die Adresse ist eindeutig, sie stehen zu lassen würde also verhindern, dieselbe
Person je wieder hinzuzufügen — und die Zeile kann sich nicht mehr anmelden, aber die Konten,
Nachrichten, Labels und App-Passwörter daran bleiben, wo sie sind. Eine Kaskade aus einem
Fehlklick in einem Admin-Panel ist kein behebbarer Fehler.

**Es gibt keine Schaltfläche zum Wiederherstellen, und das mit Absicht.** Das Entfernen gibt die
Adresse frei, indem es sie überschreibt — eine entfernte Zeile weiß danach nicht mehr, wer sie war:
Die Adresse lautet `deleted-<id>@invalid`, der Name „Deleted User“, und der Passwort-Hash ist weg.
Ein Wiederherstellen müsste alle drei erfinden, und die frühere Adresse gehört inzwischen vielleicht
jemand anderem. Wenn du „diese Person soll sich vorerst nicht anmelden und später wieder“ meinst,
ist das **das Konto abschalten** weiter oben — dafür gibt es das. Die Mail einer entfernten Person
liegt weiterhin in der Datenbank, und wer Datenbankzugriff hat, kommt noch heran.

Zwei Entfernungen werden rundheraus abgelehnt: dein eigenes Konto und die letzte verbliebene
Administratorin. Die zweite ist die, die im Moment gut aussieht — jemand entfernt eine Kollegin,
und niemand merkt es, bis das nächste Mal jemand das Panel braucht. Dich selbst oder die letzte
Administratorin herabzustufen wird aus demselben Grund abgelehnt — und das Panel sagt das jetzt,
statt den Rest des Formulars zu speichern und das Häkchen kaputt aussehen zu lassen.

Dein **eigenes** Passwort änderst du gar nicht hier, sondern unter
[Sicherheit](security.md#dein-passwort-ändern), in den eigenen Einstellungen.

## Gruppen

Unter **Team**, solange die Team-Funktionen an sind. Eine Gruppe ist ein Name und die Personen
darin, damit du ein geteiltes Postfach oder eine Richtlinie zwanzig Leuten in einem Schritt geben
kannst statt in zwanzig. Eine Person kann in mehreren Gruppen sein und bekommt alles, was jede
davon bekommt, zusätzlich zu dem, was ihr allein gegeben wird. Unterscheidet sich eine Richtlinie
zwischen ihren Gruppen, gilt der großzügigste Wert; eine Einstellung für die Person selbst geht
allen ihren Gruppen vor.

**Gruppe hinzufügen** fragt nach einem Namen und danach, wer drin ist: Tipp bei **Mitglieder** einen
Namen oder eine Adresse ein und wähle die Person, dann wird sie zum Chip; das × am Chip nimmt sie
wieder heraus. Namen sind eindeutig, egal in welcher Schreibweise: Es gibt ein „Support“, nicht ein
„Support“ und ein „support“. Das Bearbeiten-Formular jeder Person unter **Benutzer** hat dasselbe
Feld für ihre Gruppen, du kannst also von beiden Seiten aus jemanden in seine Gruppen setzen.

### Gruppen aus dem Single Sign-on

Eine Gruppe kann stattdessen einer Gruppe bei deinem Anmeldeanbieter folgen. Gib unter
**Administration → SSO** an, in welchem Claim die Gruppen einer Person stehen – meist `groups`,
oder ein Pfad mit Punkten wie `realm_access.roles` für einen verschachtelten –, und trag bei
**Einer Gruppe aus dem Single Sign-on folgen** den Namen der Gruppe so ein, wie der Anbieter ihn
schickt. Ab dann entscheidet der Anbieter, wer drin ist: Bei jeder Anmeldung über den Anbieter
setzt plMail die Person in die Gruppen, die ihr Claim nennt, und nimmt sie aus denen heraus, die er
nicht mehr nennt. Groß- und Kleinschreibung spielt beim Vergleich keine Rolle.

Eine Gruppe, die dem Anbieter folgt, zeigt ihre Mitglieder als Chips, die sich nicht ändern lassen,
und das Bearbeiten-Formular einer Person nennt solche Gruppen nur als Text: Eine Änderung hier würde
bei der nächsten Anmeldung wieder verschwinden. Gruppen, deren Mitglieder du selbst auswählst, rührt eine Anmeldung nie an.

### Solange die Team-Funktionen aus sind

Gruppen bleiben mit ihren Mitgliedern erhalten und geben nichts. Sie stehen nicht im Baum, ihre
Seiten öffnen sich nicht, und nichts, was einer Gruppe gegeben wurde, zählt. Schaltest du die
Team-Funktionen wieder ein, sind sie wieder da wie vorher. Anmeldungen über den Anbieter halten die
Mitgliedschaften in der Zwischenzeit aktuell.

Wird eine Person entfernt, verlässt sie alle ihre Gruppen. Wird eine Gruppe gelöscht, verlieren
ihre Mitglieder nur die Gruppe: Ihre Konten, ihre eigenen Zugriffe und ihre anderen Gruppen
bleiben.

## Richtlinien

Unter **Team**, solange die Team-Funktionen an sind. Eine Richtlinie legt fest, was Leute mit plMail
tun dürfen: als Wert für alle, statt dem eine Gruppe oder eine einzelne Person einen eigenen
bekommen kann:

| Richtlinie | Werte |
|---|---|
| **Eigene Postfächer hinzufügen** | Ja · Nur diese Domains · Nein |
| **Postfächer mit Google oder Microsoft hinzufügen** | An · Aus |
| **Höchstzahl an Postfächern** | Keine Grenze oder 1 bis 25 |
| **Servereinstellungen verwalteter Postfächer ändern** | An · Aus |
| **Eigene Postfächer teilen** | An · Aus |
| **KI-Assistent**, **Regeln und Filter**, **Eigene Vorlagen**, **Labels anlegen und bearbeiten**, **Verschlüsselung (PGP)**, **Integrationen**, **Kalender, Kontakte und Aufgaben**, **Signatur bearbeiten** | An · Aus |

Alles ist an und ohne Grenze, bis du es änderst — außer **Servereinstellungen verwalteter Postfächer
ändern**, das aus ist: Ein Postfach, das du für jemanden einrichtest, behält die Server, die du ihm
gegeben hast (siehe [Postfächer für eine Person](#postfächer-für-eine-person)). **Eigene Postfächer
teilen** entscheidet, wer ein selbst hinzugefügtes Postfach teilen darf (siehe
[Das eigene Postfach teilen](accounts.md#das-eigene-postfach-teilen)); ausgeschaltet verhindert es
neue Freigaben, und die bestehenden bleiben, bis die Person, der das Postfach gehört, sie entfernt.
Solange die Team-Funktionen aus sind, ist es wie jede Richtlinie für alle an. Bei **Nur diese Domains** nimmt das Feld
**Erlaubte Domains** darunter die Domains, unter denen Postfächer hinzugefügt werden dürfen, durch Kommas getrennt.

Zuerst kommt der Wert für alle, dann die Gruppen der Person, dann ein Wert für die Person allein;
jeder ersetzt den davor. Unter mehreren Gruppen gilt der **großzügigste** Wert: Wer zusätzlich zu
Support in Praktikum steckt, verliert nichts, was Support erlaubt. Um ein Mitglied einer großzügigen
Gruppe einzuschränken, gib dieser Person einen eigenen Wert. Das **+** unter einer Richtlinie setzt
einen Wert für eine Gruppe oder Person; das × an ihrem Chip nimmt ihn wieder weg, dann gilt der Wert
darüber.

**Erklären für** wählt eine Person, mit Name und Adresse, und das Ende der Zeile jeder Richtlinie
sagt, was sie für diese Person ergibt und woher: „Aus · aus Gruppe Praktikum“, „An · für diese Person gesetzt“. Dieselbe Liste steht im
Bearbeiten-Formular jeder Person unter **Benutzer**, bei **Richtlinien**.

Eine ausgeschaltete Funktion ist weg, nicht nur versteckt: Ihre Einstellungsseiten verschwinden
aus dem Baum und aus ⌘K, ihre Knöpfe aus der Mailansicht, und der Server lehnt sie ab – eine
gespeicherte Seite antwortet mit 403, und die Apps bekommen für ihre Methoden JMAPs `forbidden`.
**Konto hinzufügen** verschwindet, sobald jemand kein weiteres Postfach hinzufügen darf, und ein
Postfach außerhalb der Domains oder über der Grenze wird mit Begründung abgelehnt – in den
Einstellungen, im Einrichtungsassistenten und nach einer OAuth-Anmeldung gleichermaßen. Postfächer,
die jemand schon hat, bleiben, wenn eine Grenze unter ihre Zahl sinkt; neue kommen nicht dazu.

### Solange die Team-Funktionen aus sind

Jede Richtlinie steht auf ihrem Standard: alles an, keine Grenze. Gelöscht wird nichts, und
schaltest du die Team-Funktionen wieder ein, sind die Werte wieder da wie vorher. Die
Konfigurationssicherung nimmt sie mit, eigene Werte nach Gruppenname und E-Mail-Adresse.

## Postfächer

Unter **Team**, solange die Team-Funktionen an sind. Jedes Postfach, das die Administration
eingerichtet hat: für jemanden (siehe [Postfächer für eine Person](#postfächer-für-eine-person)),
mit der Person, der es gehört, oder für niemanden im Besonderen (siehe
[Organisationspostfächer](#organisationspostfächer)), und wie vielen Personen und Gruppen es
jeweils freigegeben ist. Nur diese lassen sich hier teilen: Ein Postfach, das jemand selbst
hinzugefügt hat, gehört dieser Person und ist nicht deins zum Weitergeben. Sie kann es selbst teilen
(siehe [Das eigene Postfach teilen](accounts.md#das-eigene-postfach-teilen)); diese Freigaben stehen
nicht hier, du siehst und änderst sie nicht, und du hältst keine Kopie des Schlüssels eines solchen
Postfachs. Eine Zeile mit einem Problem nennt
es unter ihrem Namen, etwa eine Anmeldung, die nicht mehr funktioniert, oder einen Abgleich, der
immer wieder scheitert.

**Zugriff** an einem Postfach listet, wer außer der Person, der es gehört, es erreichen darf, und
**Zugriff geben für** fügt eine Person oder eine Gruppe hinzu. Jede davon bekommt:

| Einstellung | Werte |
|---|---|
| **E-Mail** | **Lesen** sieht die Mail · **Organisieren** markiert, verschiebt, archiviert, löscht und labelt sie außerdem |
| **Senden** | **Kein Senden** · **Nur Entwürfe** (Entwürfe und Antworten auf seine Mails schreiben, die jemand mit Senderecht sendet) · **Im Auftrag** (die Person als `Sender:`, das Postfach als `From:`) · **Senden als** |
| **Verwalten** | die Einstellungen und Adressen des Postfachs und den Zugriff anderer; schließt alles ein |
| **Immer sichtbar** | die Person kann es nicht ausblenden |

Eine Änderung wird gespeichert, sobald du sie machst. Die Rechte einer Person ergeben sich aus ihrer
eigenen Zeile und denen ihrer Gruppen zusammen, auf jeder Zeile gewinnt das höhere: Wer selbst
**Lesen** hat und über Support **Organisieren**, darf organisieren. Die Person, der das Postfach
gehört, hat alle Rechte und bekommt keine Zeile. Das × an einer Zeile nimmt den Zugriff wieder weg;
das wirkt ab der nächsten Seite, die die Person öffnet.

Ein geteiltes Postfach erscheint bei den Personen, denen es freigegeben ist, in der Seitenleiste
unter **Geteilte Postfächer**, unter ihren eigenen Konten, als eigener Posteingang mit seinen
Ordnern. In ihren gemeinsamen Posteingang wird es nicht gemischt. Siehe
[Geteilte Postfächer](mail.md#geteilte-postfächer).

Der erste Zugriff, den du vergibst, macht die Labels des Postfachs zu seinen eigenen statt zu denen
der Person, der es gehört, und sie bleiben seine, auch wenn der Zugriff wieder entzogen wird. Siehe
[Labels in einem geteilten Postfach](mail.md#labels-in-einem-geteilten-postfach).

### Organisationspostfächer

Ein Organisationspostfach gehört niemandem: ein Team-Posteingang wie `support@` oder `buero@`. Alle,
die es erreichen, du eingeschlossen, tun das über eine Zeile in seiner **Zugriff**-Liste, und
niemand ist Eigentümer.

- **Neues Postfach** oben in der Liste richtet eines ein, mit demselben Formular wie **Konto
  hinzufügen**, oder, sobald es eine unter [Organisations-Anmeldungen](#organisations-anmeldungen)
  gibt, **Stattdessen über eine Organisations-Anmeldung**. Es steht dann als
  *Organisationspostfach: gehört niemandem* in der Liste; gib als Nächstes Personen oder Gruppen
  Zugriff.
- **Stattdessen über eine Organisations-Anmeldung** richtet ein Microsoft-365- oder
  Google-Workspace-Postfach ohne Passwort ein: Anmeldung wählen, Adresse eingeben. Bevor etwas
  gespeichert wird, fragt plMail Google nach einem Token für diese Adresse oder liest den Posteingang
  des Microsoft-Postfachs; eine Delegierung oder Zugriffsrichtlinie, die es nicht abdeckt, steht also
  gleich im Formular. Es wird wie ein Gmail- oder Microsoft-Konto verbunden (Push, Ordner, Senden).
  Kalender und Kontakte kommen nur, wenn sie gewährt wurden: bei Google so, wie die Anmeldung es
  sagt, bei Microsoft so, wie die Berechtigungen der App im Token es sagen. Aufgaben (Microsoft To Do,
  Google Tasks) gehören einer Person und werden nicht angeboten. Niemand meldet sich dafür beim
  Anbieter an, und niemandem wird daran **Neu anmelden** oder **Über SMTP senden** angeboten. Nur
  hier lässt sich ein Postfach über eine Organisations-Anmeldung hinzufügen.
- **Mit Google als das Postfach anmelden** und **Mit Microsoft als das Postfach anmelden** im selben
  Formular sind für eine Adresse bei gmail.com oder outlook.com oder jedes Google- oder
  Microsoft-Postfach, dessen Passwort du hast. Du meldest dich einmal als das Postfach an, auf der
  Seite von Google oder Microsoft; plMail fragt nach Mail, Senden, Kalendern und Kontakten. Es gehört
  niemandem, auch dir nicht, und niemand, mit dem es geteilt ist, meldet sich je bei Google oder
  Microsoft an. Eine Adresse, die schon ein Organisationspostfach ist, wird abgelehnt: Melde jenes
  stattdessen neu an.
- **Die Gebäude-Schaltfläche** an einem Postfach, das du für eine Person eingerichtet hast, macht es
  zum Organisationspostfach. Die Person ist dann nicht mehr Eigentümer und behält es mit allen
  Rechten, **Verwalten** eingeschlossen. Seine Labels und Filter werden die des Postfachs, wie beim
  ersten Teilen, und seine Kalender, Aufgabenlisten und Adressbücher gehen mit. Das lässt sich hier
  nicht rückgängig machen.
- **Der Stift** ändert seine Servereinstellungen; **der Mülleimer** entfernt es für alle auf einmal.
  Die Mails werden hier gelöscht, nicht auf dem Server.

Eine Anmeldung bei Google oder Microsoft gehört zu diesem Google- oder Microsoft-Konto: Ändert sich
dort das Passwort oder entzieht jemand plMail den Zugriff, gleicht es nicht mehr ab. Seine Zeile hier
sagt das dann, mit **Neu anmelden**, und seine Mitglieder sehen dasselbe unter **Einstellungen →
E-Mail-Konten → Mit dir geteilt**, wo auch alle mit **Verwalten** es neu anmelden können. Die anderen
erfahren, dass die Administration oder jemand, der es verwaltet, das tun muss. Eine
[Organisations-Anmeldung](#organisations-anmeldungen) hat kein solches Passwort, das sich ändern
könnte; für Postfächer in Microsoft 365 und Google Workspace ist sie deshalb die beständigere Wahl.

Wer **Verwalten** an einem Organisationspostfach hat, bearbeitet seine **Zugriff**-Liste ebenfalls,
unter **Einstellungen → E-Mail-Konten → Mit dir geteilt**, mit denselben Zeilen und Rechten wie hier.
Alle mit **Verwalten** können **Verwalten** vergeben und entziehen, auch sich selbst. Nichts wird
weitergereicht: Die Liste ist die ganze Antwort, egal wie eine Zeile hineinkam. Der Schlüssel des
Postfachs bleibt bei der Administration. Am eigenen Postfach einer Person öffnet **Verwalten** die
Zugriff-Liste nie: Das tust nur du.

Ein Organisationspostfach hat noch kein **Spam melden** und keine Posteingangs-Tabs, wie für
Mitglieder jedes geteilten Postfachs; seine Mails kommen trotzdem über **Verschieben nach** in seinen
**Spam**-Ordner. Probleme mit seiner Verbindung stehen in dieser Liste statt auf der Statusseite einer
Person. Niemand meldet sich als das Postfach an: plMail führt dafür ein Konto,
das sich über keinen Weg anmelden kann (Web, App, JMAP, CalDAV/CardDAV, Single Sign-on) und nirgends
unter den Personen aufgeführt oder mitgezählt wird. Die Konfigurationssicherung trägt es mit seinem
Postfach.

### Aktivität

Jedes geteilte Postfach führt ein Protokoll, wer darin was getan hat. **Aktivität**, neben
**Zugriff**, öffnet es: das Neueste zuerst, nach Tagen, fünfzig Einträge auf einmal und **Ältere**
für mehr. Wer ein Postfach verwaltet, findet dasselbe Protokoll unter **Einstellungen → Konten →
Mit dir geteilt**.

Es hält fest:

- **Mail:** Senden (mit der Absenderadresse, unter der es hinausging), Sendungen, die abgelehnt
  wurden, weil die Person das Recht verloren hatte, Archivieren, in den Papierkorb und zurück,
  Verschieben in einen Ordner, endgültiges Löschen und Labels hinzufügen oder entfernen.
- **Zuweisen:** eine Unterhaltung, die jemandem zugewiesen oder wieder abgenommen wurde (siehe
  [Wer dran ist](mail.md#wer-dran-ist-und-wer-geantwortet-hat)).
- **Zugriff:** hier gegeben, geändert (mit den Rechten, die er jetzt hat) oder entzogen.

Jeder Eintrag nennt die Person, die es getan hat, mit dem Namen, den sie damals hatte, auch nachdem
ihr Konto gelöscht ist. Ein Postfach zeichnet nur auf, solange es geteilt ist und die
Team-Funktionen an sind, und nur, was Personen tun: Mailregeln und Änderungen auf dem Server stehen
nicht darin. Einträge werden 365 Tage aufbewahrt.

### Schlüssel

Unter den Zugriffszeilen zeigt **Schlüssel** den Schlüssel des Postfachs: seinen Fingerabdruck,
woher er kommt, einen Link auf seinen öffentlichen Schlüssel und alle, die ihn haben — die Person,
der es gehört, Mitglieder und Administration —, mit den letzten 16 Stellen des Schlüssels, auf den
ihre Kopie versiegelt ist. Jede Zeile steht auf **Hat ihn**, **Wartet** oder **Hat die
Verschlüsselung noch nicht entsperrt**. Vergleich die Stellen mit der Person, wenn du sicher sein
willst, dass die Liste stimmt: Ein Server, der jemanden einschmuggelt, müsste ihn hier zeigen.

- **Solange die Person, der das Postfach gehört, einen Schlüssel für seine Adresse hat**, sagt die
  Seite das und wartet: Die Person wird gebeten, ihn freizugeben (siehe
  [Geteilte Postfächer](encryption.md#geteilte-postfächer)). Ein zweiter Schlüssel würde die Mails
  des Postfachs auf zwei verteilen.
- **Ohne jeden Schlüssel** erstellt **Schlüssel erstellen** einen in deinem Browser, und
  **Vorhandenen Schlüssel mitbringen** nimmt einen privaten Schlüssel (armored) und seine
  Passphrase.
- **Zugriff geben** übergibt der neuen Person den Schlüssel im selben Schritt aus deinem Browser,
  wenn du ihn hast und sie die Verschlüsselung einmal entsperrt hat. Dasselbe passiert, wenn du die
  Mitglieder einer Person oder Gruppe änderst. Wer noch wartet, bekommt ihn mit **Schlüssel an …
  übergeben**, sobald es geht.
- **Schlüssel ersetzen** erstellt einen neuen für neue Mails; der alte bleibt, damit alte Mails
  weiter aufgehen. Der neue Schlüssel wird überall veröffentlicht, wo der alte war.
- **Veröffentlichen** stellt den öffentlichen Schlüssel des Postfachs dorthin, wo andere ihn über
  die Adresse finden:
  - **Web Key Directory dieser Installation**, für die Adressen des Postfachs auf den Domains, für
    die die Installation spricht (`APP_WKD_DOMAINS`). Veröffentlicht werden nur die Adressen, die
    es beim Klick auf **Veröffentlichen** hat; eine später hinzugekommene steht als *noch nicht
    veröffentlicht* da, bis du sie auch veröffentlichst. Eine Adresse, mit der sich jemand
    anmeldet, veröffentlicht nie das Postfach.
  - **keys.openpgp.org** und jeder andere Schlüsselserver, den die Installation führt und der
    Uploads annimmt. Der Server schickt jeder Adresse einen Bestätigungslink, der im geteilten
    Postfach landet; jedes Mitglied kann ihn öffnen. **Erneut prüfen** fragt, was der Server jetzt
    hat.

All das passiert in deinem Browser, der zuerst nach deinem Passwort fragt, wenn deine Schlüssel
gesperrt sind; der Server prüft nur, was zurückkommt. Hast du den Schlüssel selbst nicht, sagt die
Seite das: Dann muss die Person, der das Postfach gehört, oder jemand aus der Administration, der
ihn hat, ihn übergeben.

### Solange die Team-Funktionen aus sind

Die Zeilen bleiben erhalten und geben nichts: Niemand außer der Person, der es gehört, erreicht ein
Postfach, der Abschnitt **Geteilte Postfächer** ist weg, und die Seite öffnet sich nicht.
Schaltest du die Team-Funktionen wieder ein, ist jede Freigabe wieder da wie vorher. Wird eine
Person entfernt, verschwinden ihre Zeilen; wird eine Gruppe gelöscht, die der Gruppe. Die
Konfigurationssicherung nimmt die Zeilen mit, nach den Adressen der Person, der das Postfach gehört,
und des Postfachs und nach der Adresse der Person oder dem Namen der Gruppe. Auch die Kopien des
Schlüssels eines Postfachs bleiben und werden niemandem gegeben; die Konfigurationssicherung nimmt
die Schlüssel und alle Kopien mit, weiterhin versiegelt.

## Vorlagen & Signaturen

**Admin → Team → Vorlagen & Signaturen** gibt Teams dieselben Antworten auf häufige Fragen.

**Vorlagen der Organisation** schreibst du für alle oder für die Mitglieder einer Gruppe. Jede
Überschrift auf der Seite — **Alle**, dann jede Gruppe — hat **Neue Vorlage**, und eine Vorlage
öffnet sich im selben Editor, in dem alle ihre eigenen schreiben, mit **Für** statt des Ordners.
Sie erscheinen in der Vorlagenauswahl aller, für die sie gedacht sind, neben den eigenen, und nur
die Administration kann sie ändern. Siehe [Vorlagen](templates.md#vorlagen-deiner-organisation).

Eine **Signatur**-Variable in einer Vorlage der Organisation unterschreibt mit der eigenen Signatur
der Person, die sie einfügt, nie mit deiner: Die Signatur einer Person für alle auszuwählen, gibt
es nicht.

**Signaturvorlagen** sind eine Signatur für alle und höchstens eine pro Gruppe, mit Platzhaltern,
die aus dem Profil jeder Person ausgefüllt werden: `{name}`, `{email}` (die Adresse, von der die
Mail ausgeht), `{title}` und `{phone}`. Position und Telefonnummer stehen im Profil — jede Person
trägt sie unter **Einstellungen → Profil** ein, oder du auf ihrer Seite unter **Benutzer**.
**Signatur festlegen** öffnet den Signatur-Editor; **Entfernen** nimmt die Vorlage weg. **Vorschau
für** zeigt jede Signaturvorlage ausgefüllt für die Person, die du wählst, und sagt, mit welcher sie
unterschreibt: Die Vorlage einer Gruppe geht der für alle vor, und von mehreren Gruppen die erste
nach Namen.

Was eine Signaturvorlage tut, hängt von der Richtlinie **Signatur bearbeiten** ab:

- **An:** Sie ist eine Vorgabe. Wer für das Konto oder die Adresse keine eigene Signatur gesetzt
  hat, unterschreibt mit ihr; die eigene geht weiter vor. Eine Adresse, die bewusst ohne Signatur
  sendet, bleibt ohne.
- **Aus:** Sie ist fest. Die Person unterschreibt mit ihr, egal was sie gespeichert hatte, und das
  Schreibfenster zeigt **Signatur von der Administration festgelegt**.

### Solange die Team-Funktionen aus sind

Die Seite öffnet sich nicht, niemandem werden die Vorlagen angeboten, und niemand unterschreibt mit
einer Signaturvorlage. Beides bleibt erhalten und ist wieder da, wenn die Team-Funktionen wieder
eingeschaltet werden. Wird eine Gruppe gelöscht, verschwinden ihre Vorlagen und ihre
Signaturvorlage. Die Konfigurationssicherung nimmt sie mit, nach dem Namen der Gruppe (und dem der
Vorlage), und Position und Telefonnummer jeder Person mit dem übrigen Profil.

## Organisations-Anmeldungen

**Admin → Team → Organisations-Anmeldungen** hält die Zugangsdaten, mit denen plMail die Postfächer
einer Microsoft-365- oder Google-Workspace-Organisation erreicht. Wer diese Postfächer nutzt,
meldet sich nur bei plMail an: Ein eigenes Microsoft- oder Google-Konto ist nicht nötig, und die
persönliche Anmeldung von niemandem ist beteiligt.

- **Microsoft 365 hinzufügen** nimmt eine Entra-App-Registrierung: den Mandanten (seine ID oder
  eine bestätigte Domain), die Anwendungs-ID und einen geheimen Clientschlüssel. Die App braucht die
  Microsoft-Graph-*Anwendungs*berechtigungen `Mail.ReadWrite` und `Mail.Send`, für Kalender und
  Kontakte dazu `Calendars.ReadWrite` und `Contacts.ReadWrite`, mit Administratorzustimmung.
  Anwendungsberechtigungen erreichen jedes Postfach im Mandanten; beschränke die App deshalb in
  Exchange Online auf die geteilten Postfächer, mit einer Anwendungszugriffsrichtlinie oder RBAC für
  Anwendungen.
- **Google Workspace hinzufügen** nimmt den JSON-Schlüssel eines Dienstkontos, vollständig
  eingefügt. Gib in der Workspace-Admin-Konsole unter **Sicherheit → API-Steuerung → Domainweite
  Delegierung** der Client-ID des Dienstkontos den Scope `https://mail.google.com/`, und die Kalender-
  und Kontakt-Scopes, wenn du **Auch Kalender und Kontakte** ankreuzt. Kreuze es nur an, wenn die
  Delegierung sie gewährt: Google verweigert ein Token, das mehr verlangt. Das Postfach muss ein
  Workspace-Nutzer sein.

Postfächer fügst du auf der Seite einer Person hinzu: siehe [Postfächer für eine Person](#postfächer-für-eine-person).

Geheimnisse werden verschlüsselt gespeichert und nie wieder angezeigt: Wer eine Anmeldung bearbeitet
und das Geheimnis leer lässt, behält das gespeicherte. **Testen** fragt den Anbieter nach einem
Token, bei Google für die angegebene Postfach-Adresse, weil die Delegierung pro Nutzer geprüft wird,
und zeigt die Antwort des Anbieters. Jede Zeile zeigt, wie viele Postfächer die Anmeldung nutzen;
eine genutzte lässt sich nicht löschen.

### Solange die Team-Funktionen aus sind

Die Seite öffnet sich nicht. Die Anmeldungen bleiben erhalten. Die Konfigurationssicherung nimmt sie
mit, Geheimnisse eingeschlossen, nach Namen, und das Konto jedes Postfachs nennt die Anmeldung, die
es nutzt.

## Sicherung

Alles, womit diese Installation *konfiguriert* ist, in einer passwortverschlüsselten Datei — und der
Weg zurück. Keine E-Mails: keine Nachrichten, keine Kalendertermine, keine Anhänge. Die Personen
**sind** dabei — jedes Konto der Installation, mit Passwort-Hashes, Zwei-Faktor-Geheimnissen,
App-Passwörtern und allen gespeicherten Postfach-Zugangsdaten. Die ganze
Geschichte samt Dateiformat steht in der [Konfigurationssicherung](../install/config-backup.md); das
Format ist dokumentiert, damit die Datei nie davon abhängt, dass plMail läuft.

**Exportieren** fragt zweimal nach einem Passwort und lädt `plmail-config-<datum>.backup` herunter.
Das Passwort wird nirgends gespeichert, und es gibt keine Wiederherstellung dafür. Die Datei enthält
jedes Geheimnis der Installation, auch den entschlüsselten Inhalt der verschlüsselten Spalten — das
ist Absicht, denn die Installation, auf der sie geöffnet wird, hat einen anderen
`APP_ENCRYPTION_KEY`, und Chiffrat wäre dort unlesbar. Bewahre die Datei so sorgfältig auf wie den
Schlüssel selbst.

**Importieren** nimmt Datei und Passwort und zeigt eine Prüfung, bevor irgendetwas geschrieben wird.
Die Prüfung hat drei Teile, in absteigender Reihenfolge dessen, was dich beschäftigen sollte:

- **Was plMail selbst schreibt**, und das ist fast alles: das Firebase-Projekt, die
  Mail-OAuth-Registrierungen und die Integrationsanbieter, neu verschlüsselt mit dem Schlüssel
  *dieser* Installation und ab dem Commit wirksam — dazu das JWT-Schlüsselpaar und jeden
  Umgebungswert, in `var/secrets/generated.env` und die Dateien daneben. Das sind die Dateien, die
  der Container-Entrypoint beim Start liest, sie liegen also sofort bereit und sind nach einem
  Neustart *in Kraft*. Die Seite sagt das einmal, für die ganze Liste.
- **Was noch bei dir liegt**, und das sollte auf einem unveränderten Stack leer sein: Die Liste
  füllt sich nur, wenn deine Compose-Datei einen Wert auf etwas Nichtleeres festlegt, der dann beim
  nächsten Start den wiederhergestellten überschreibt. Jeder kommt mit der exakten Zeile und dem
  Grund zurück — eine nicht leere Liste liest man besser, als sie zu überfliegen.
- Ein aufklappbarer Hinweis **„Stellst du auch die alte Datenbank wieder her? Dann brauchst du ihren
  alten Verschlüsselungskey"**, der erklärt, warum `APP_ENCRYPTION_KEY` bewusst nicht geschrieben
  wird: Die Zugangsdaten, die der Import gerade geschrieben hat, sind mit dem aktuell geltenden
  Schlüssel verschlüsselt.

Jede Zeile sagt außerdem, ob der Wert hier neu ist, etwas anderes ersetzt oder bereits
übereinstimmt. Bei diesem mittleren Zustand lohnt es sich innezuhalten: Eine Wiederherstellung auf
einer laufenden Installation ersetzt lebende Zugangsdaten.

Derselbe Import läuft auch bei der Ersteinrichtung, unter dem Kontoformular auf `/install`, sodass
eine neue Installation konfiguriert hochgezogen werden kann, bevor es ihren Administrator gibt —
Datei hochladen und Passwort eintippen ist dort die ganze Arbeit, und nach einem Neustart kommt die
Instanz als die alte hoch. Dieser Einstiegspunkt schließt mit 404, sobald das erste Konto angelegt
ist.

## Zurücksetzen

`app:reset`, als Knöpfe. Sechs Stufen, von denen jede alles löscht, was die darüber löscht, und
mehr:

| Stufe | Löscht |
|---|---|
| **Synchronisierte Mail** | Nachrichten, Konversationen, Nachrichtenteile und alles Eingereihte. Konten, Ordner und Labels bleiben; die Sync-Marker werden zurückgesetzt |
| **Mail und Postfachstruktur** | Das Obige, dazu Ordner und Labels. Die nächste Synchronisierung baut beides neu auf |
| **Mail, Struktur und Kontakte** | Das Obige, dazu die gesammelten Kontakte. Die Adress-Vervollständigung startet leer |
| **Mail, Struktur, Kontakte und Konten** | Das Obige, dazu die Konten und ihre Aliase. Jedes Postfach-Passwort und jede OAuth-Verbindung muss neu eingerichtet werden. Deine eigene Anmeldung bleibt unberührt |
| **Vollständig zurücksetzen** | Jeden Benutzer, dich eingeschlossen, jedes gespeicherte Passwort und die Dateien auf der Platte |
| **Vollständig zurücksetzen und Geheimnisse erneuern** | Das Obige, dazu die generierten Geheimnisse |

Die oberen vier werden mit einem Dialog bestätigt: Der schlimmste Fall ist eine erneute
Synchronisierung, die Stunden kostet und keine Information. Die unteren zwei verlangen, dass der
**Instanzname** — der Host, unter dem plMail antwortet — ins Formular getippt wird, und das
wird auf dem Server geprüft und nicht in JavaScript. Ein Klick allein genügt nicht für eine
Operation, die nichts zurückbringt.

Ein vollständiges Zurücksetzen leitet nirgendwohin weiter. Es kann nicht: Die Person, die es
ausgeführt hat, gibt es nicht mehr, es liegt also keine Seite mehr hinter der Firewall, und die
Antwort selbst ist die einzige Gelegenheit zu sagen, was passiert ist und was noch zu tun
bleibt.

Monitoring-Daten bleiben auf jeder Stufe erhalten. Die Protokolle leerst du unter
**Protokolle**, veraltete Heartbeats unter **Wartung**.

## Wo du weiterliest

- [Dateien und Integrationen](integrations.md) — was eine Person sieht, sobald du einen Dienst
  freischaltest.
- [Konten und Aliase](accounts.md) — die Anmeldung, die du konfigurierst, vom anderen Ende her.
- [Fehlersuche](../install/troubleshooting.md) — die Fehler, die tatsächlich vorgekommen sind.
- [Konfigurationsreferenz](../install/configuration.md) — `APP_DB_LOG_LEVEL`, die
  OAuth-Variablen, die für Pub/Sub.
- [Architektur](../internals/architecture.md) — was die Worker, der Scheduler und der Supervisor
  sind.

## Fallstricke

**Mail, die vor einer Minute angekommen ist, ist noch nicht nach Bedeutung durchsuchbar.**
Indexiert wird nach einer Suche und einmal pro Nacht, nicht bei der Ankunft — die erste Suche des
Tages zieht also die Mail des Tages nach, und zwar für die Suche danach, nicht für sich selbst. Die
normale Suche findet neue Mail sofort, weshalb das meistens gar nicht auffällt.

**Ein Lauf mit `--any-age` reicht nur so weit wie sein `--limit`.** Der geplante Durchlauf danach
hält wieder an der Altersgrenze, ein Lauf mit dem Standardlimit von 200 sortiert also 200 ältere
Nachrichten ein und lässt den Rest liegen. Gib ihm ein Limit, so groß wie die Mail, die du
einsortiert haben willst. Solange der letzte Durchlauf noch in der Warteschlange steht, tut er
außerdem nichts und sagt das — starte ihn dann noch einmal, wenn sie leer ist.

**Der Export der gemeldeten Mails sind fremde Mails.** Es ist eine schlichte, unverschlüsselte
JSON-Datei mit dem Text von Nachrichten, die deine Leute weitergegeben haben — anders als die
Konfigurationssicherung, die mit einem Passwort deiner Wahl verschlüsselt ist. Bewahre die Datei
dort auf, wo du auch das Postfach aufbewahren würdest, und lösche sie, wenn die Arbeit getan ist.

**Die Geheimnisse zu erneuern, ohne den ganzen Stack neu zu starten, macht die Hälfte davon
kaputt.** Jeder andere Dienst hält den alten `APP_ENCRYPTION_KEY` im Speicher, bis er neu
startet, alles, was in der Zwischenzeit gespeichert wird, wird für die Dienste unlesbar, die es
nicht getan haben. Das Panel sagt das; der Neustart ist nicht optional.

**`POSTGRES_PASSWORD` wird bewusst nie erneuert.** Postgres wurde damit initialisiert und hält
eine eigene Kopie, ein neues würde plMail also die Anmeldung an genau der Datenbank verwehren,
die es gerade zurückgesetzt hat. Das zu ändern heißt, das Datenbank-Volume zu löschen, und das
kann das Panel nicht.

**Die Wartungsknöpfe reihen Arbeit ein, sie erledigen sie nicht.** Es passiert nichts, wenn kein
Worker konsumiert — die Container für Scheduler und Worker müssen laufen. Ohne sie feuert auch
keiner der geplanten Durchläufe.

**Ein Worker mit veralteten Doctrine-Metadaten überlebt eine Migration und scheitert seltsam.**
Langlaufende Prozesse halten die Zuordnungen über ihre gesamte Lebensdauer im Cache, eine von
einer Migration hinzugefügte Spalte ist für sie also unsichtbar, bis **Worker neu starten**
gedrückt wird. Das ist das Erste, was zu versuchen ist, wenn eine Warteschlange direkt nach
einem Update zu scheitern beginnt.

**Protokolle zu leeren löscht, worauf der Filter passt, und nicht nur die Seite.** Die Zahl in
der Rückfrage ist die echte.

**Erfolgreiche Gmail-Pushes sind auf der voreingestellten Protokollstufe unsichtbar.** Sie
werden auf Info-Stufe protokolliert und nicht gespeichert, „keine Ereignisse“ im Webhook-Panel
heißt also nicht „es wurde nichts zugestellt“, solange nicht `APP_DB_LOG_LEVEL=info` gesetzt
ist.

**`pg_stat_statements` aus dem Panel heraus zu aktivieren beginnt die Sammlung in diesem
Moment.** Abfragen von davor erscheinen nie, ein unmittelbar danach leeres Panel ist also zu
erwarten.

**Zugangsdaten mit „Zugangsdaten von … übernehmen“ zu kopieren erteilt nicht die zusätzliche
Berechtigung.** Es kopiert eine Client-ID und ein Secret und sonst nichts; der Scope oder die
delegierte Berechtigung muss weiterhin beim Anbieter ergänzt werden, sonst scheitert das
Verbinden bei der Zustimmung.

**Ausgeblendete Entwicklerwerkzeuge sind nicht gesperrt.** Der Schalter entscheidet nur, was der
Baum und ⌘K anbieten. Jede Seite dahinter öffnet weiter unter ihrer Adresse, für jede
Administratorin, und die Seite zum Zurücksetzen ist eine davon.

**Eine Gruppe aus dem Single Sign-on ändert sich nur, wenn sich ihre Mitglieder anmelden.** Der
Anbieter kann plMail nicht mitteilen, dass jemand eine Gruppe verlassen hat, also bleibt die Person
hier drin bis zu ihrer nächsten Anmeldung über den Anbieter. Um jemandem den Zugriff sofort zu
nehmen, schalte das Konto unter **Benutzer** ab. Eine Gruppe, deren Claim-Wert du änderst, oder eine
handverwaltete Gruppe, die du auf Single Sign-on umstellst, behält ihre jetzigen Mitglieder, bis
sich jedes davon anmeldet.

**Team-Funktionen auszuschalten merken alle auf einmal.** Wer ein geteiltes Postfach offen hatte,
verliert es mit der nächsten Seite, und eine Nachricht, die daraus noch in der Warteschlange lag,
wird abgelehnt, wenn sie hinausgehen würde. Gelöscht wird nichts, aber nichts davon funktioniert,
bis der Schalter wieder an ist.

**Eine ausgeschaltete Richtlinie lässt die Daten, wo sie sind.** Verschlüsselung auszuschalten
verhindert neue Schlüssel, Veröffentlichen und verschlüsseltes Senden, aber verschlüsselt
angekommene Mail öffnet sich weiter. Regeln auszuschalten pausiert sie; eingeschaltet laufen sie
wieder. Kalender, Kontakte und Aufgaben auszuschalten nimmt ihre Bereiche auch aus jedem
Arbeitsbereich, in dem sie angedockt waren; wieder eingeschaltet sind die Bereiche zurück, sofern die Person
den Arbeitsbereich in der Zwischenzeit nicht umgebaut hat.

**Die letzte Administratorin oder dich selbst kannst du nicht entfernen.** Beides wird abgelehnt
statt mit einer Warnung versehen, was gelegentlich wie ein kaputter Knopf aussieht. Dasselbe Paar
lässt sich auch nicht abschalten, und wenn du bei deinem eigenen Konto das Häkchen
**Administrator** entfernst, sagt das Panel jetzt warum, statt es stillschweigend nicht zu
speichern.

**Eine entfernte Person lässt sich nicht wiederherstellen.** Das Entfernen überschreibt Adresse und
Namen, um die Adresse wieder freizugeben, es ist also nichts mehr da, worauf sich etwas
zurückholen ließe. Schalte das Konto stattdessen ab, wann immer die Antwort später „doch wieder
hereinlassen“ lauten könnte.

**Ein Konto abzuschalten meldet die Person nicht sofort aus einem Mail-Programm ab.** Die
Web-Sitzung endet beim nächsten Seitenaufruf, ein App-Passwort hört bei der nächsten Anfrage auf —
ein Programm, das gerade nichts tut, merkt es aber erst beim nächsten Abgleich.

**`APP_ENCRYPTION_KEY` zu wechseln nimmt den Firebase-Schlüssel mit.** Das Dienstkonto-JSON liegt
verschlüsselt wie jedes andere Geheimnis, ein geänderter Schlüssel macht es also unlesbar — Push
über FCM geht still aus, die Session sagt ab da `fcm: false`, und die Behebung ist, den Schlüssel
erneut einzufügen. Die google-services-Werte überleben, weil sie nie verschlüsselt waren.

**Nur eine der beiden Firebase-Dateien zu ersetzen wird abgelehnt, wenn die Projekte
auseinandergehen.** Das ist Absicht, und die Meldung ist zu lesen statt zu umgehen: Ein
Dienstkonto-Schlüssel aus dem einen Projekt mit einer `google-services.json` aus einem anderen
ergibt eine Installation, in der alles eingerichtet aussieht und nie etwas zugestellt wird.

**Ein leeres Zustellprotokoll heißt, dass nichts *versucht* wurde, nicht dass alles funktioniert
hat.** Push feuert nur, wenn sich tatsächlich ein Zustand ändert, und nur an Geräte, die den
Verifikations-Handshake abgeschlossen haben — eine frische Installation mit einem registrierten
Browser kann also stundenlang leer bleiben und völlig gesund sein. Genau deshalb unterscheidet das
Panel „Keine Zustellung passt zu diesem Filter" von „Es wurde noch nichts zugestellt": Die zweite
Zeile ist die, bei der man die Einrichtung darüber prüft.

**„Angenommen" heißt nicht „bei einem Menschen angekommen".** Es heißt, dass der Push-Dienst die
Nachricht genommen hat. Ein Telefon im Doze-Modus, ein Browser, dem das Betriebssystem die
Berechtigung entzogen hat, und eine weggewischte Benachrichtigung sehen von hier aus identisch aus;
das Nächste, was man prüft, ist das Gerät und nicht diese Seite.

**Das Zustellprotokoll wird nach 30 Tagen weggeräumt**, ein vor sechs Wochen entferntes Gerät hat
hier also keine Zeile, die es erklärt. Wenn jemand meldet, Benachrichtigungen hätten „vor einer
Weile" aufgehört, sieh nach, bevor du annimmst, es sei nie etwas versucht worden.
