<!-- translated-from: features/mail.md sha1:0172e10ba425efaedacacf4002e0de0d4843cdb0 -->

# Mail

Alles, was zwischen dem Eintreffen einer Nachricht und dem Moment passiert, in dem du mit ihr
fertig bist: sie lesen, sie später wiederfinden, sie weglegen und antworten.

![Der plMail-Posteingang](../screenshots/inbox.png)

## Die Seitenleiste, und was die Listen bedeuten

Die linke Leiste ist nach Labels geordnet und nicht nach Ordnern, denn ein Label reicht über
alle Konten, die du verbunden hast. Ein Klick auf **Posteingang** zeigt die Posteingänge aller
Konten auf einmal; ein Klick auf ein Label, das du angelegt hast, zeigt alles, was es trägt —
gleich, wo es angekommen ist.

| Eintrag | Was er auflistet |
|---|---|
| **Posteingang** | Alles, was noch im Posteingang liegt, über alle Konten hinweg, neueste Konversation zuerst — oder eine Zeile je Posteingang, sobald du deine Konten auf mehrere verteilst (siehe [Mehrere Posteingänge](#mehrere-posteingänge)) |
| **Ungelesen** | Jede ungelesene Konversation in einer Liste, egal wo sie abgelegt ist — aus, bis du es einschaltest |
| **Markiert** | Konversationen mit mindestens einer markierten Nachricht |
| **Zurückgestellt** | Konversationen, die auf ihre Weckzeit warten |
| **Gesendet**, **Entwürfe**, **Papierkorb** | Das jeweilige Systemlabel, über alle Konten hinweg |
| **Archiv** | Konversationen, die du archiviert hast |
| **Alle E-Mails** | Jede Konversation außerhalb von Spam und Papierkorb, Archiviertes, Gesendetes und Entwürfe eingeschlossen — aus, bis du es einschaltest |
| **Konten** | Eine Zeile je Konto; ein Klick darauf öffnet den Posteingang dieses Kontos |

Jeder Systemeintrag — **Posteingang**, **Ungelesen**, **Gesendet**, **Entwürfe**, **Zurückgestellt**,
**Archiv**, **Alle E-Mails**, **Papierkorb** und **Spam**, sofern ein Konto einen Spam-Ordner hat —
hat unter **Einstellungen → Labels** ein Auge: Schaltest du einen aus, verschwindet seine Zeile aus
der Seitenleiste, schaltest du ihn wieder ein, ist sie zurück — beides sofort. **Ungelesen** und
**Alle E-Mails** beginnen ausgeschaltet.

**Zurückgestellt**, **Archiv**, **Spam** und **Papierkorb** warten hinter einer Zeile **Mehr**, und
unter **Einstellungen → Allgemein → Layout & Bedienung** legst du fest, welche Zeilen das sind: Haken
setzen, und der Ordner rutscht hinter „Mehr“; Haken entfernen, und er kommt zurück in die
Seitenleiste selbst. Der **Posteingang** bleibt immer oben, ebenso **Alle E-Mails**, das nicht zur
Wahl steht. Die übrigen Zeilen behalten auf beiden Seiten die Reihenfolge der Seitenleiste, und ohne
einen einzigen Haken gibt es gar kein „Mehr“. Das bestimmt, wo eine Zeile steht, nie, ob es sie gibt
— das Auge unter Einstellungen → Labels schaltet sie weiterhin ganz aus, und **Ungelesen** und
**Spam** warten weiterhin darauf, dass ihr Label eingeschaltet ist, **Zurückgestellt** darauf, dass
etwas zurückgestellt ist, egal wohin du sie legst. „Mehr“ ist aufgeklappt, sobald du dich auf einer
Seite darin befindest. Die Wahl wird an dein Konto gebunden, steckt in einer Konfigurationssicherung
und zeigt sich nur in der vollen Seitenleiste: Die schmale Symbolleiste hat kein „Mehr“, ein
dahinter versteckter Ordner fehlt dort also.

**Die Breite der Seitenleiste** bestimmst du: Zieh den Rand zwischen Seitenleiste und Mail, oder geh
mit Tab auf diesen Rand und nimm die Pfeiltasten; ein Doppelklick setzt die Standardbreite zurück. Sie
reicht von 180 bis 480 Pixel und drückt die Mail nie schmaler als ein Handy. Die Breite wird an dein
Konto gebunden und steckt in einer Konfigurationssicherung, sie ist also in der Mail, im Kalender, in
den Einstellungen und im Adminbereich dieselbe, und auf deinen anderen Geräten auch. Für ein langes
Label, das du nur ab und zu lesen willst, musst du sie nicht verbreitern: Ist ein Name abgeschnitten,
lehnt sich die Seitenleiste über die Mail hinaus, solange der Zeiger oder der Tastaturfokus darauf
liegt, gerade so weit wie der längste Name, und die Mail daneben bewegt sich nicht. Solange nichts
abgeschnitten ist, passiert nichts, und **Lange Namen beim Darüberfahren zeigen** unter Einstellungen →
Allgemein → Layout & Bedienung → Seitenleiste schaltet es aus. Die schmale Symbolleiste hat beides
nicht. Hervorgehoben ist nur die Zeile, auf der du bist; ein übergeordnetes Label bleibt schlicht,
während eines seiner Unterlabels offen ist.

Jedes Konto in der Seitenleiste hat einen Punkt in seiner [Farbe](accounts.md#die-kontenliste). Bei
vielen Konten, die du per [Spitzname](accounts.md#spitzname) unterscheidest, helfen die Punkte nicht
mehr, und **Kontopunkte** an derselben Stelle schaltet sie aus. Das betrifft nur die Seitenleiste:
Das Dreieck an Nachrichtenzeilen ist **Konto-Ecke** unter [Nachrichtenliste](#was-eine-listenzeile-zeigt),
ein eigener Schalter.

**Ungelesen** sammelt ungelesene Mails von überall — archivierte und gelabelte Konversationen
eingeschlossen, ohne Kategorie-Tabs — und lässt nur weg, was du weggeräumt hast: Papierkorb, Spam
und alles Zurückgestellte. Ziehst du eine Konversation darauf, wird sie als ungelesen markiert und
bleibt, wo sie ist — der schnellste Weg, dir etwas für später aufzuheben, ohne es zu verschieben.
**Markiert** nimmt eine Konversation genauso an: Sie wird markiert, wo sie liegt, und eine schon
markierte bleibt markiert.

Ein Klick auf ein Konto öffnet **dessen Posteingang** — dieselbe Frage, die der Posteingang ganz
oben stellt, nur über ein Postfach statt über alle. Gesendet, Entwürfe, Spam und Papierkorb dieses
Kontos stehen als Ordnerzeilen darunter, einen Klick weiter; die Kontozeile ist kein Archiv über
alles, was das Konto je enthalten hat.

**Alle E-Mails** ist alles, was du hast, in einer Liste: was angekommen ist, was du gesendet hast,
deine Entwürfe und vor allem, was du archiviert hast und sonst in keiner Liste durchsehen kannst.
Nur Spam und Papierkorb bleiben draußen. Es ist Gmails „Alle E-Mails“, und wie dort steht auch deine
eigene Mail darin. Eingeschaltet ist es eine Zeile neben **Entwürfe** für alle Konten zusammen und
eine Zeile ganz oben in den Ordnern jedes Kontos für dieses Konto allein; die Kontozeile selbst
öffnet weiterhin den Posteingang des Kontos. Ein Auge unter **Einstellungen → Labels** zeigt oder
verbirgt beide. Archivierst du eine Konversation in Alle E-Mails oder stellst sie zurück, bleibt sie
in der Liste, wo sie weiterhin hingehört; verschiebst du sie in Spam oder den Papierkorb, ist sie
weg. Eine Konversation mit mehreren Labels steht einmal da, und der Ungelesen-Filter zählt dieselbe
Liste. Ablegen kannst du darauf nichts — in eine Liste, die schon alles enthält, gibt es nichts zu
verschieben.

Klappst du unter **Konten** ein Konto auf, siehst du die Labels, die es dort tatsächlich gibt.
Diese Liste ist absichtlich schmaler als die Label-Liste der Seitenleiste selbst: die
Seitenleiste meint „über alle Konten hinweg“, die Liste pro Konto beantwortet „was hat dieses
Postfach wirklich“. Welches Konto du aufgeklappt gelassen hast, merkt sich der Server und nicht
der Browser — die Seitenleiste wird also bereits aufgeklappt gezeichnet, statt nach dem
Seitenaufbau aufzuspringen.

Die Überschriften **Labels** und **Konten** klappen zu. Eine davon zuzuklappen wird an deinem
Konto gemerkt und nicht am Browser, folgt dir also auf dein Telefon, und sie wird bereits zugeklappt
gezeichnet, statt sich kurz nach dem Seitenaufbau zuzuschnappen. Was zuklappt, ist der ganze
Abschnitt — eine Wand aus Labels ist das, was die Konten aus einem kurzen Fenster nach unten
drückt —, ein verschachtelter Label-Baum klappt für alle, die verschachteln, weiterhin für sich
allein zu.

Ein Ungelesen-Badge ist ein Link. Ein Klick öffnet dieselbe Ansicht ohne alles bereits Gelesene —
Posteingang, **Markiert**, **Archiv**, **Spam**, **Zurückgestellt** oder ein Label, unter einem
Konto oder über alle hinweg —, sodass die Zahl auf der Pille genau die Anzahl der Zeilen ist, auf
denen du landest. Genau darum zählt sie Konversationen und nicht ungelesene Nachrichten: Eine
Konversation mit drei ungelesenen Antworten ist eine Zeile, und ein Badge, den du anklickst, muss
sagen, wie viele Zeilen er dir gibt.

Denselben Filter hat jede dieser Listen in ihrer Werkzeugleiste, als **Ungelesene zeigen** — für
eine Liste, deren Badge ausgeblendet ist oder auf dem gerade offenen Tab null zeigt. Gesendet,
Papierkorb, Entwürfe und Spam haben ihn auch, obwohl dort selten etwas ungelesen ist; **Ungelesen**
und eine Suche haben ihn nicht.

Solange eine Liste eingegrenzt ist, sagt sie **Nur ungelesene**, mit **Alle anzeigen** daneben —
sonst sieht eine gefilterte Liste aus wie eine, in der wirklich nichts liegt. Alles andere an der
Ansicht übersteht den Filter: das Konto, auf das sie eingegrenzt war, die Sortierung, der Tab. So
bringt dich **Alle anzeigen** dorthin zurück, wo du warst, und nicht irgendwohin daneben.

**Papierkorb** und **Entwürfe** sind keine Links, die Sammelzahl über **Labels** ebenfalls nicht.
Die ersten beiden tragen eine Gesamtzahl statt eines Ungelesen-Zählers, dort wird also gar nicht
nach Ungelesenem gefragt; die Sammelzahl steht für mehrere Listen auf einmal und hat keine einzelne,
die sie öffnen könnte. Die Zahl an **Ungelesen** gehört zum Link der Zeile selbst: In dieser Liste
ist ohnehin jede Zeile ungelesen, die Zahl öffnet also dieselbe Liste wie die Zeile.

Eine zugeklappte Überschrift **Labels** trägt das Ungelesene, das darunter verborgen ist, als
Anzahl von Konversationen. Es ist bewusst nicht die Summe der einzelnen Zahlen: Eine Konversation
unter zwei Labels würde doppelt gezählt, und die Überschrift würde mehr versprechen, als das
Aufklappen zeigen kann. **Konten** bekommt keine solche Zahl, weil es keine ehrliche gibt — jene
Zähler gelten je Konto, und geladen ist immer nur das eine, das du aufgeklappt hast.

Ein Label mit Unterlabels klappt genauso zu, und es gilt dieselbe Regel: Zugeklappt zählt seine Zahl
die Konversationen in ihm und in allen Labels darunter, jede einmal. Aufgeklappt zeigt wieder jedes
Label seine eigene Zahl.

Jede Liste umfasst fünfzig Konversationen pro Seite. **Neuer** und **Älter** in der
Werkzeugleiste blättern.

### Mehrere Posteingänge

Ein **Posteingang** über alle Konten ist der Anfang für alle. Willst du Arbeit und Privates getrennt
lesen, legt **Einstellungen → Posteingang → Kontogruppen** weitere an: eine Gruppe hinzufügen, ihr
Namen und Symbol geben und mit **+ Konto hinzufügen** Konten hineinlegen. Jede Gruppe ist eine eigene
Posteingangszeile in der Seitenleiste, in der Reihenfolge, in die du sie ziehst, mit eigenem
Ungelesen-Zähler, eigenem „Neu“-Punkt und eigenen Tabs — die Tabs einer Gruppe zählen nur die Mail
ihrer Konten, und **Alle auswählen** reicht darin nicht weiter. Die erste Gruppe ist die, die die
einfache **Posteingang**-Adresse öffnet, und ein neues Konto landet dort, es sei denn, du hakst beim
Hinzufügen andere Gruppen an. Gruppen sind auch das, was ein [Arbeitsbereich](workspaces.md) zeigt.

Ein Konto kann in mehreren Gruppen sein. Nimmst du es aus seiner letzten heraus, landet es in
**Sonstige**, dem Rest: den Konten, die in keiner deiner eigenen Gruppen sind. In Sonstige kannst du
kein Konto legen und sie nicht umbenennen; legst du ein Konto in eine deiner Gruppen, verlässt es
Sonstige. Sonstige erscheint in der Seitenleiste nur, solange sie ein eingeschaltetes Konto enthält;
du kannst ihr ein anderes Symbol geben und sie verschieben, aber nicht löschen. Löschst du eine
eigene Gruppe, wandern die Konten, die in keiner anderen Gruppe sind, nach Sonstige — in keinem Fall
wird Mail gelöscht, eine Gruppe ist nur eine Art, sie aufzulisten. Lässt du den Namen leer, heißt die
Gruppe in deiner Sprache **Posteingang**.

**Ungelesen**, **Markiert**, **Zurückgestellt** und die übrigen Systemzeilen reichen über alle Konten,
es sei denn, ein Arbeitsbereich beschränkt sie auf seine Gruppen, und der Browser-Tab zählt den
Posteingang, den du offen hast. Jedes Konto behält unter **Konten** seinen eigenen Posteingang. Eine
Konfigurationssicherung enthält die Gruppen und welche Konten in jeder sind. Apps auf dem Telefon
können sie über JMAP lesen (`UnifiedInbox/get`); angeordnet werden sie nur hier.

**Wo plMail öffnet**, ist der Posteingang, es sei denn, du wählst unter **Einstellungen →
Posteingang → Kontogruppen → Öffnen mit** einen anderen Ort: einen deiner Posteingänge, **Alle
E-Mails**, **Markiert** oder ein Label. Dort landest du nach der Anmeldung, beim Klick aufs Logo und
in den Apps auf dem Telefon, wenn sie starten. Wird der gewählte Posteingang oder das Label gelöscht
oder umbenannt, öffnet plMail den Posteingang, bis du neu wählst, und eine Konfigurationssicherung
enthält die Wahl.

## Geteilte Postfächer

Ein Postfach, das deine Administration oder die Person, der es gehört (siehe
[Das eigene Postfach teilen](accounts.md#das-eigene-postfach-teilen)), für dich freigegeben hat, steht in der Seitenleiste unter
**Geteilte Postfächer**, unter deinen eigenen Konten. Es ist ein eigener Posteingang: Ein Druck darauf
öffnet den Posteingang dieses Postfachs, und sein Pfeil klappt seine Ordner auf, wie bei deinen
eigenen Konten. Seine Zeile zeigt, wie viele Unterhaltungen in seinem Posteingang Ungelesenes
enthalten. Die Suche findet seine Mails zusammen mit deinen. Zu deinem gemeinsamen **Posteingang**
gehört es nur, wenn du es dorthin legst (siehe unten), zu **Markiert**, **Ungelesen** oder deinen
Ordnern nie. Den Abschnitt gibt es nur, solange etwas für dich freigegeben ist.

Was du darin tun darfst, hängt vom Zugriff ab, den du bekommen hast (siehe
[Postfächer](admin.md#postfächer)):

| Zugriff | Was du tun kannst |
|---|---|
| Mail: **Lesen** | Seine Listen, Ordner, Unterhaltungen und Anhänge lesen. Nichts, was du tust, ändert es: Eine Unterhaltung zu öffnen markiert sie nicht als gelesen. |
| Mail: **Organisieren** | Außerdem seine Mails archivieren, löschen, wiederherstellen, zurückstellen, anheften und markieren, als gelesen oder ungelesen markieren, mit Labels versehen und in seine Ordner verschieben und all das rückgängig machen; außerdem seine Labels anlegen, umbenennen, umfärben oder löschen. |
| Senden: **Nur Entwürfe** | Außerdem auf seine Mails antworten und daraus schreiben, als Entwürfe in seinen **Entwürfen**; jemand mit Senderecht sendet sie. |
| Senden: **Im Auftrag** oder **Senden als** | Außerdem daraus senden (siehe [Aus einem geteilten Postfach senden](#aus-einem-geteilten-postfach-senden)) und seine Mails als gelesen oder ungelesen markieren, auch wenn Mail auf Lesen steht. |

Über einer Unterhaltung in einem geteilten Postfach steht das — **Geteilt · nur lesen** oder
**Geteilt** —, und sie zeigt nur die Aktionen, die du ausführen darfst. Gelesen, Markierungen,
Anheften und Zurückstellen gehören dem Postfach, alle, die es teilen, sehen also dasselbe.

**Spam melden** bleibt der Person vorbehalten, der das Postfach gehört, außer in einem
Organisationspostfach. Seine eigenen Tabs erscheinen in deinem Posteingang, sobald du es in einen
legst: siehe [Tabs geteilter Postfächer](#tabs-geteilter-postfächer).

Ein **Organisationspostfach** gehört niemandem (siehe
[Organisationspostfächer](admin.md#organisationspostfächer)). Es zeigt *Organisationspostfach*, wo
ein anderes die Person nennt, der es gehört. Hast du **Verwalten** daran, öffnet die
Personen-Schaltfläche daneben unter **Einstellungen → E-Mail-Konten → Mit dir geteilt** seine
Zugriff-Liste, und du kannst Zugriff vergeben und entziehen wie die Administration.

In einem Organisationspostfach gibt es **Spam melden** für alle mit **Organisieren**: Es verschiebt
die Unterhaltung in den Spam des Postfachs, den alle sehen, die es teilen. Den Filter, der die
nächste Mail des Absenders abfängt, gibt es nur mit **Verwalten**, und er ist der Filter des
Postfachs, nicht deiner. Mit **Verwalten** steht eine abgelaufene Anmeldung oder eine Synchronisierung,
die immer wieder scheitert, auch als Karte auf deiner [Zustandsseite](health.md), mit
**Neu anmelden**, wo das Postfach per Anmeldung bei Google oder Microsoft verbunden wurde.

Ein Organisationspostfach hat **eigene Posteingangs-Tabs**: Alle, die es öffnen, sehen dieselbe
Leiste, egal was ihre eigenen Einstellungen sagen. Wer **Verwalten** hat, stellt sie mit der
Tab-Schaltfläche daneben unter **Einstellungen → E-Mail-Konten → Mit dir geteilt** ein: ob es Tabs
hat, wie seine Mail sortiert wird, welche eingebauten Tabs an sind, ihre Reihenfolge und die eigenen
Tabs des Postfachs, in die seine eigenen
[Filter](filters.md#die-filter-eines-geteilten-postfachs) ablegen. Wer **Organisieren** hat, verschiebt seine Konversationen zwischen seinen Tabs;
eine auf einen deiner Tabs zu ziehen legt sie in den gleichnamigen Tab des Postfachs, und das wird
abgelehnt, wenn das Postfach keinen hat. Wird das Postfach einer Person zum Organisationspostfach,
nimmt es seine Tabs mit: die Tab-Einstellungen der Person und ihre Tabs, in denen seine Mail lag.

Seine Kalender, Aufgabenlisten und Adressbücher werden mit ihm geteilt: siehe
[Kalender geteilter Postfächer](calendar.md#kalender-geteilter-postfächer),
[Aufgabenlisten geteilter Postfächer](tasks.md#aufgabenlisten-geteilter-postfächer) und
[Adressbücher geteilter Postfächer](contacts.md#adressbücher-geteilter-postfächer).

### Labels in einem geteilten Postfach

Die Labels und Ordner eines geteilten Postfachs gehören ihm selbst, nicht einer einzelnen Person.
Alle, mit denen es geteilt ist, sehen sie unter dem Postfach in der Seitenleiste, und sie bleiben,
wenn jemandem der Zugriff entzogen wird.

So gehören jedem Postfach seine Labels, ob geteilt oder nicht. Mit dem Update, das das eingeführt
hat, wurde ein Label, das jemand auf mehreren seiner Konten verwendet hat, geteilt: Jedes Postfach hat
ein eigenes mit diesem Namen bekommen, samt seinen Mails. Ein Label, das noch auf keiner Mail ist,
bleibt bei der Person, die es angelegt hat. Auch ihre Regeln sind an die Postfächer gegangen (siehe
unten).

Mit **Organisieren** versiehst du seine Mails mit seinen Labels und nimmst sie wieder ab, nutzt
**Verschieben nach** und legst seine Labels an, benennst sie um, färbst sie um oder löschst sie. Mit
**Lesen** siehst du sie und öffnest ihre Listen. Ein eigenes Label kann nicht auf die Mails eines
geteilten Postfachs, und das gilt auch für die Person, der es gehört: Auch sie nutzt dort die Labels
des Postfachs. Deine eigenen Regeln und Benachrichtigungsschalter dürfen trotzdem eines seiner
Labels nennen.

### Regeln in einem geteilten Postfach

Auch die Filter eines geteilten Postfachs gehören ihm selbst. Sie laufen für alle auf seinen Mails,
die persönlichen Filter von niemandem, auch nicht die der Person, der es gehört. Jedes Postfach hat
seine eigenen Filter, ob geteilt oder nicht. Mit dem Update, das das eingeführt hat, ist ein Filter
nur für ein Postfach an dieses übergegangen, und ein Filter für alle Konten wurde auf jedes Postfach
kopiert und zeigt dort auf dessen Labels. Ein später hinzugefügtes Postfach bekommt seine Kopien, wenn
es hinzugefügt wird.

Wer **Verwalten** darf, findet die Filter des Postfachs unter **Einstellungen → Filter** unter den
eigenen und legt sie dort an, bearbeitet, sortiert, pausiert, wendet an oder löscht sie. Ein Filter
des Postfachs nutzt dessen Labels; das Einsortieren in einen Posteingangs-Tab und das Speichern in
eine Verbindung bleiben der Person vorbehalten, der es gehört. Ein Filter, der beim Melden von Spam
entsteht, mit **Diesen Absender immer in den Spam** oder der ganzen Domain, gehört ebenfalls dem
Postfach. Siehe
[Filter](filters.md#die-filter-eines-geteilten-postfachs).

### Aus einem geteilten Postfach senden

Mit einem Senderecht steht das Postfach in der **Von**-Liste des Editors, unter **Geteilte
Postfächer** nach deinen eigenen Adressen. Jeder Eintrag sagt, wie er sendet:

- **Sendet als das Postfach**: Empfänger sehen nur das Postfach, unter seinem Namen oder dem
  Absendernamen, den du dafür eingestellt hast (unten).
- **Sendet im Auftrag des Postfachs**: Das Postfach steht in Von und du in Sender, die meisten
  Mailprogramme zeigen also „*dein Name* im Auftrag von *das Postfach*“.

- **Nur Entwürfe**: Du schreibst aus dem Postfach, gesendet wird es aber von jemandem, der daraus
  senden darf. **Senden** lässt deinen Entwurf in den **Entwürfen** des Postfachs und sagt das.

Es stehen nur die Adressen des Postfachs da, die dein Zugriff erlaubt. Auf seine Mails antworten
braucht mindestens **Nur Entwürfe** und beginnt mit dem Postfach. Darfst du es nur lesen, kannst du
seine Mails trotzdem weiterleiten, von deiner eigenen Adresse.

Entwürfe gehören dem Postfach: Sie liegen in seinen **Entwürfen** für alle, die es teilen, und bleiben
dort, wenn jemand den Zugriff verliert. Alle mit **Nur Entwürfe** oder einem Senderecht können sie
öffnen und ändern; senden, planen und ein Senden rückgängig machen braucht ein Senderecht. Wer einen
Entwurf sendet, den jemand anderes geschrieben hat, sendet ihn unter dem eigenen Namen.

Das Recht wird noch einmal geprüft, wenn die Mail wirklich hinausgeht. Ein Senden, das noch im
Rückgängig-Fenster wartet oder für später geplant ist, von jemandem, der nicht mehr aus dem Postfach —
oder von der gewählten Adresse — senden darf, wird nicht gesendet, und der Entwurf sagt **Nicht
gesendet: Du darfst aus diesem Postfach nicht mehr senden**. Dasselbe passiert, wenn deine
Administration die Team-Funktionen ausschaltet. Wird dir der Zugriff auf ein Postfach genommen,
lassen deine offenen Tabs es ohne Neuladen weg; eine Nachricht, die du gerade schreibst, bleibt offen,
und beim Senden steht da, warum sie nicht hinausgehen kann.

### Wer dran ist und wer geantwortet hat

In einem geteilten Postfach sehen alle, mit denen es geteilt ist, und die Person, der es gehört, wer
sich um eine Unterhaltung kümmert und wer was beantwortet hat. Nichts davon geht in die Mail.

- Solange jemand eine Unterhaltung offen hat, sehen die anderen **Alex liest** an ihrer Zeile und
  einen Hinweis in der Unterhaltung; solange die Person darauf antwortet, **Alex antwortet**, mit
  *Schau nach, bevor du auch antwortest*. Das verschwindet, wenn sie sie schließt, und von selbst
  nach einer halben Minute, wenn ihr Browser still wird. Dich selbst siehst du nie.
- **Zuweisen** in der Werkzeugleiste einer Unterhaltung gibt sie einer Person: der, der das Postfach
  gehört, oder jemandem, der daraus senden darf. Alle, die senden dürfen, können das ändern oder auf
  **Niemandem** zurücksetzen; die anderen sehen, wem sie zugewiesen ist. Die Liste zeigt den Namen
  neben der Unterhaltung, und die [Aktivität](admin.md#aktivität) des Postfachs hält fest, wer sie
  wem zugewiesen hat.
- Hat diese Person keinen Zugriff mehr, wird der Name zur Warnung, und die Unterhaltung sagt, dass
  sie jemand anderem zugewiesen werden sollte, damit sie nicht liegen bleibt. Wird eine Person
  gelöscht, ist ihre Unterhaltung wieder niemandem zugewiesen.

- Eine Unterhaltung, deren neueste Mail aus plMail gesendet wurde, zeigt in der Liste **Beantwortet
  von** und den Vornamen der Person. In der Unterhaltung steht unter dieser Mail **Beantwortet von
  Chris Weber, als das Postfach** oder **im Auftrag (Sender: …)**, mit dem Hinweis *nur Mitglieder
  sehen das*.
- Ein Entwurf sagt, wer ihn **begonnen** und wer ihn **zuletzt bearbeitet** hat, wenn das jemand
  anderes war. In der Liste steht er als **Entwurf ·** und der Vorname der Person, die ihn begonnen
  hat. Entwürfe von bevor plMail das festgehalten hat, gelten als von der Person begonnen, die sie
  zuletzt gespeichert hat.

Ein Postfach, das nicht geteilt ist oder nicht mehr geteilt wird, zeigt nichts davon.

### Deine eigenen Einstellungen für ein geteiltes Postfach

**Einstellungen → Konten → Mit dir geteilt** listet jedes Postfach, das mit dir geteilt ist. Was du dort
wählst, gilt nur für dich: Die Person, der es gehört, und alle anderen, mit denen es geteilt ist,
behalten ihre Einstellungen.

- **Name und Farbe** (der Stift): wie deine Seitenleiste, deine Listen und seine Punkte es nennen und
  färben. Ein leerer Name oder **Farbe des Eigentümers** nimmt wieder die der Person, der es gehört.
- **Reihenfolge**: Die Pfeile schieben es im Abschnitt **Geteilte Postfächer** nach oben oder unten.
- **Posteingang**: **Auch in Posteingang** (oder einem deiner anderen Posteingänge) listet seine Mails
  auch dort, zusammen mit deinen eigenen Konten, und zählt sie in dessen Zahl und Tabs mit. Seine
  Zeilen tragen dann seine Farbe, damit du sie von deinen eigenen Mails unterscheiden kannst.
- **Ausblenden** (das Auge): nimmt es aus deiner Seitenleiste, deinen Posteingängen und deiner Suche.
  In den Einstellungen bleibt es, damit du es wieder einblenden kannst. Ein Postfach mit Schloss
  lässt sich nicht ausblenden: Deine Administration hält es für dich sichtbar.
- **Absendername und Signatur** (der Stift, wenn du daraus senden darfst): Sendest du als das
  Postfach, ist dein Absendername der Name in Von; im Auftrag ist er der Name in Sender, und leer nimmt
  deinen eigenen Namen. Deine Signatur fügt der Editor ein, wenn du aus dem Postfach schreibst; leer
  nimmt die des Postfachs. Ein ausgeblendetes Postfach steht nicht in deiner Von-Liste.
- **Aktivität** (die Uhr, wenn du es verwaltest): wer im Postfach was getan hat – Senden, Löschen,
  Verschieben, Archivieren, Labels und Zugriff –, ein Jahr lang aufbewahrt. Siehe
  [Aktivität](admin.md#aktivität).

## Tabs

Der Posteingang ist in die fünf Gmail-Kategorien aufgeteilt — **Allgemein**, **Soziale
Netzwerke**, **Werbung**, **Updates** und **Foren**. Bei einem Gmail-Konto vertraut plMail
Gmails eigenen `CATEGORY_*`-Labels. Bei allem anderen leitet es die Kategorie aus Headern ab,
die ohnehin schon gespeichert sind — darum braucht eine Neukategorisierung nie eine erneute
Synchronisierung.

Die Tabs gibt es im Posteingang ganz oben, und du kannst sie auch im **Posteingang eines einzelnen
Kontos** haben (Klick auf das Konto in der Seitenleiste): **Einstellungen → Posteingang → Kategorien & Sortierung**,
**Tabs in jedem Konto**. Es ist aus, bis du es einschaltest; dann hat ein Outlook-Konto oder jedes
andere sie auch, [eigene Tabs](#eigene-tabs) eingeschlossen. Ist es aus, zeigt die Seite eines Kontos
seinen ganzen Posteingang als eine Liste. Den Schalter gibt es nur, solange **Tabs im Posteingang**
an ist, und eine Konfigurationssicherung enthält ihn. Ein Tab ist da, solange er Mail enthält, und auf der Seite
eines Kontos zählt er nur dessen Mail — ein eigener Tab, der nur in einem anderen Konto Mail
enthält, fehlt auf dieser Seite also. Die Tabs auf
der Kontoseite sind schlichter: eine Ungelesen-Zahl nur dieses Kontos, aber keine
„neu“-Markierungen, keine Absenderhinweise und keine Ungelesen-Färbung, denn die zählen alle Konten zusammen und würden dort das falsche Postfach
beschreiben. Eine Konversation auf einen Tab zu ziehen geht nur im Posteingang ganz oben.

Ein Tab-Wechsel ersetzt den Eintrag im Browser-Verlauf, statt einen neuen anzulegen, so wie in Gmail. Die Zurück-Taste des Browsers verlässt darum den Posteingang, statt dich durch die Tabs zurückzuführen, die du dir angesehen hast. Für die Tabs auf der Seite eines Kontos gilt dasselbe.

### Ein Posteingang ohne Tabs

Wenn dir eine einzige Liste lieber ist, stelle **Tabs im Posteingang** unter **Einstellungen →
Kategorien** auf **Eine Liste**. Der Posteingang zeigt dann alles, was
darin liegt, das Neueste zuerst, und die Tabs sind weg — samt allem, was zu ihnen gehört: die
„Neu“-Marken, das Ziehen einer Unterhaltung auf einen Tab und die Erklärung, warum eine Nachricht
dort einsortiert wurde, wo sie ist.

Es wird nichts umsortiert und nichts geht verloren. Mail bekommt beim Eintreffen weiterhin eine
Kategorie, damit die Tabs stimmen, sobald du sie wieder einschaltest. Das heißt auch: Der Assistent
liest neue Mail weiter, wenn du ihn unten gewählt hast — für Tabs, die du nicht siehst. Die Karte
sagt das, wenn beides zutrifft, und mit **Regeln** hört es auf.

### Auswählen, was deine Mail einsortiert

Beide Voreinstellungen kannst du ändern, unter **Einstellungen → Kategorien**.

**Sortiert nach** legt fest, wer entscheidet. **Regeln** liest Header — einen Mailinglisten-Header,
einen Abmeldelink, einen Absender, dem du schon geschrieben hast — und antwortet bei derselben
Nachricht immer gleich, ohne je ein Modell zu fragen. Bei **Der Assistent** liest das Modell jede
Nachricht und entscheidet, worum es geht: besser bei Mail, die sich nicht selbst ankündigt, und
gelegentlich selbstbewusst daneben. Was der Assistent noch nicht erreicht hat, übernehmen die
Regeln — der Tab füllt sich also nach und nach, statt bis dahin falsch zu sein. Die Assistenten-
Option setzt voraus, dass die Mail-Sortierung für die Installation *und* für dich eingeschaltet ist;
sonst sagt sie das.

Eines überstimmt der Assistent nie: Wer dir schreibt und dem du schon geschrieben hast, bleibt in
Allgemein. Diese Regel ist keine Vermutung über die Mail, sondern eine Tatsache über dich — ein
Modell darüber würde an einem schlechten Nachmittag eine Kollegin unter Werbung einsortieren.

Eine Grenze hat sie, und die braucht sie, weil die Regel sonst zu großzügig war: Mail, die
offensichtlich ein **Massenversand** ist — mit Abmeldelink, Mailinglisten-Kennung oder einem Header,
der schlicht „bulk“ sagt — wird auch dann als solcher einsortiert, wenn du an die Absenderadresse
schon geschrieben hast. Sonst heftet eine einzige Anfrage an das `info@` eines Shops wegen eines
kaputten Teils jeden Sale dieses Shops auf ewig nach Allgemein. Wer dir persönlich schreibt, schickt
keine Mail mit Abmeldelink; seine Marketing-Plattform tut das, von derselben Adresse aus.

**Bei Gmail-Konten** entscheidet, ob das alles Google widersprechen darf. Die Voreinstellung behält
Googles Kategorien, weil sie ohnehin schon da sind und zwei Systeme, die dasselbe Postfach
sortieren, schlechter sind als jedes für sich — aber wenn Google deine Mail auf eine Art einsortiert,
die dir noch nie gefallen hat, ist das der Schalter, mit dem plMail selbst antwortet.

**Wenn du eine der beiden änderst, wird deine vorhandene Mail neu einsortiert.** Das passiert im
Hintergrund — bei einem großen Postfach dauert es ein paar Minuten, gib den Tabs also einen Moment —
und es kostet außerhalb von plMail nichts: Die Kategorie wird aus Daten berechnet, die ohnehin schon
an jeder Nachricht hängen, es wird also nichts neu geladen und kein Modell gefragt. Gespräche, die
du selbst in einen Tab geschoben hast, bleiben genau da, wo du sie hingelegt hast.

(`app:backfill category` gibt es weiterhin und macht dieselbe Arbeit für alle Postfächer auf einmal —
das will jemand mit Admin-Rechten, wenn die Regeln selbst sich geändert haben.)

**Neueste Mail neu einsortieren** ist ein anderer Knopf und taucht nur auf, wenn der Assistent
verfügbar ist. Der Assistent antwortet einmal pro Nachricht, wenn sie ankommt, und behält die
Antwort — richtig so, denn die Nachricht ändert sich nicht. Was sich ändert, ist die Frage: Die
Anweisung ist editierbar, das Modell ist eine Einstellung, und was plMail dem Modell neben der
Nachricht mitschickt, ändert sich zwischen Versionen. Das hier fragt für deine neuesten 100, 200
oder 500 Nachrichten noch einmal.

Es ist begrenzt, weil es pro Nachricht einen Modell-Aufruf kostet — ein paar hundert sind Minuten
auf einem warmen Host, ein ganzes Postfach Stunden. Und bei der neuesten Mail fällt ein falscher Tab
ohnehin zuerst auf. Von allein fragt nichts noch einmal nach, und das ist auch richtig so.

### Die Tabs anordnen

Die Karte **Tabs** auf derselben Seite listet jeden Tab in der Reihenfolge, in der der Posteingang
sie zeigt. Zieh einen, um ihn zu verschieben, oder nimm die Pfeile daneben, per Tastatur oder am
Handy. **Allgemein** steht immer vorn und ist immer an: Dort öffnet sich der Posteingang, und dort
landet die Mail eines Tabs, den du ausschaltest.

Jeden der anderen vier eingebauten Tabs kannst du **Aus**schalten. Foren ist der übliche Kandidat —
selbst Gmail legt dort kaum etwas ab. Ein ausgeschalteter Tab ist nicht nur versteckt: Es wird nichts
mehr hineinsortiert, weder von den Regeln noch von Googles Labels noch vom Assistenten, und die Mail,
die dort gelandet wäre, liegt in Allgemein. Der Bereich **Details** sagt das bei so einer Nachricht
(„es wäre Foren, und das hast du ausgeschaltet“). Einen Tab aus- oder wieder einzuschalten sortiert
deine vorhandene Mail im Hintergrund neu, genau wie eine Änderung daran, was deine Mail einsortiert;
schaltest du ihn wieder ein, ist seine Mail zurück, weil die Kategorie aus dem neu berechnet wird, was
an jeder Nachricht gespeichert ist. Eine Konversation, die du in einen Tab gezogen hattest, den du
ausschaltest, wird danach wieder einsortiert wie jede andere.

### Eigene Tabs

Die fünf sind das, was plMail zu erkennen weiß. Willst du einen Tab für etwas, das es nicht
erkennen kann — Pakete, Belege, die Mail eines Kunden —, leg ihn unten auf der Karte **Tabs** unter
**Einstellungen → Kategorien** an: ein Name, sonst nichts. Er steht am Ende der Leiste, bis du ihn
verschiebst. Ein eigener Tab enthält nichts, bis ein
[Filter](filters.md#in-einen-tab-ablegen), dessen Aktion **In Kategorie ablegen** ist, Mail
hineinlegt, und wie die anderen erscheint er im Posteingang nur, solange er Mail enthält. Ein Filter
legt auch Gmail-Mail ab: Googles Kategorien haben Vorrang vor plMails eigener Sortierung, solange du
nichts anderes sagst, aber einen Filter hast du selbst geschrieben, und er hat Vorrang vor beiden.

Mail bleibt in deinem Tab, wenn der Filter, der sie dort abgelegt hat, geändert oder gelöscht wird —
so wie ein Label an der Mail bleibt, wenn sein Filter geht. Herausziehen oder den Tab löschen ist der
Weg hinaus.

Eine Konversation steckt in genau einem Tab; Mail, die in einem deiner Tabs abgelegt wird,
verlässt also den eingebauten Tab, in dem sie sonst gelegen hätte — die Benachrichtigung eines
Paketdienstes, die früher in Werbung lag, liegt jetzt in Sendungen, und Werbung zählt, zeigt und
markiert nur noch, was übrig ist. Du kannst eine Konversation auch auf einen eigenen Tab ziehen, oder von einem auf
einen eingebauten Tab, genau wie zwischen den fünf; eine Konversation, die du von Hand verschoben
hast, bleibt, wo du sie hingelegt hast.

Der Bereich **Details** einer Nachricht nennt deinen Tab, wenn die Konversation dort liegt, und
sagt, dass sie von einem deiner Filter dort abgelegt wurde (oder, nach einem Drag, dass du sie
verschoben hast). Einen Tab umzubenennen benennt ihn überall zugleich um. Einen **zu löschen** legt
seine Mail in den Tab zurück, in dem sie sonst läge; gelöscht wird nichts.

Die Android-App zeigt deine Tabs wie der Browser — in deiner Reihenfolge, ohne die ausgeschalteten —
und verschiebt Mail zwischen ihnen. Andere Mail-Apps, die sich per JMAP verbinden, sehen, was sie
immer gesehen haben: die fünf eingebauten Kategorien, eine Konversation aus deinem Sendungen-Tab in
dem eingebauten Tab, in dem sie sonst läge. Gmail selbst weiß nichts von deinen Tabs.

### Tabs geteilter Postfächer

Ein geteiltes Postfach, das du in einen deiner Posteingänge gelegt hast (siehe
[Geteilte Postfächer](#geteilte-postfächer)), bringt seine Tabs mit: Seine Mail liegt in dem Tab, in
den die Filter der Person, der es gehört, sie abgelegt haben, und dieser Tab steht in deiner Leiste,
solange er Mail enthält, hinter deinen eigenen. Ein eigener Tab mit demselben Namen ist dort derselbe
Tab: Deine **Rechnungen** enthalten deine Rechnungen und die des geteilten Postfachs.

Deine eigenen Filter können nicht in den Tab eines geteilten Postfachs ablegen, und deine eigene Mail
kannst du nicht darauf ziehen. Das **+** neben seinem Namen, **Zu meinen Tabs hinzufügen**, legt mit
einem Klick einen eigenen Tab mit diesem Namen an und öffnet ihn; ab dann ist es ein Tab, und deine
Filter können hineinablegen.


Öffne bei einer Nachricht das **an …**-Klappmenü: Die unterste Zeile fragt, ob sie im falschen Tab
liegt. Wähl aus, wohin sie gehört, und drück **Melden**. Es verschiebt sich nichts — das hier ist
kein Weg, eine Nachricht von Hand einzusortieren, dafür ziehst du das Gespräch auf einen Tab —
sondern es hält die ENTSCHEIDUNG fest, damit jemand herausfinden kann, was sich ändern muss.

Festgehalten wird, worauf sie beruhte: was Gmail, die Regeln und der Assistent jeweils gesagt haben,
welche Bulk-Header die Nachricht trägt, wer sie geschickt hat und der Betreff. Nicht der Text — er
ist der heikelste Teil einer Nachricht und hier der am wenigsten nützliche, denn die meiste
Werbemail hat gar keinen Klartext-Teil.

Wer Admin-Rechte hat, findet die gesammelten Meldungen unter **Admin → KI**, mit einem Knopf, der
sie als Text kopiert. Um diesen Text geht es: Er ist das, was du demjenigen gibst, der eine Regel,
die Anweisung oder das Modell ändern wird.

**Zusehen kannst du in der Topbar.** Der Lauf taucht in der Anzeige für Hintergrundarbeit neben dem
Suchfeld auf, mit einem Zähler und einem Hinweis, falls etwas schiefgeht — dieselbe Stelle, an der
auch „alle 5.455 als gelesen markieren“ Bescheid gibt. Du kannst die Einstellungen zumachen, es
läuft weiter.

> **Beim Upgrade von vor 0.2:** Das Urteil des Assistenten wurde bisher als stiller Stichentscheid
> herangezogen — nur dort, wo die Regeln nichts gefunden hatten, ohne Möglichkeit, es zu sehen, zu
> bevorzugen oder abzuschalten. Genau das heißt jetzt **Der Assistent**, und **Regeln** heißt, was
> dasteht. Wenn du die Mail-Sortierung anhattest und mochtest, was sie tat, wähl den Assistenten.

Jeder Tab liest sich wie bei Gmail: ein Symbol — ausgefüllt auf dem Tab, auf dem du gerade bist
— und, solange in einer Kategorie Post liegt, die dir nie gezeigt wurde, ein Fähnchen **„3 neu”**
in der Farbe der Kategorie, mit einer zweiten Zeile, die nennt, von wem diese neue Post ist,
neueste zuerst. „Neu” und „ungelesen” sind verschiedene Fragen, deshalb trägt ein Tab zwei Zahlen:
Das Fähnchen sagt, was angekommen ist, ohne dir gezeigt worden zu sein, und eine schlichte
**Ungelesen-Zahl** neben dem Namen des Tabs sagt, in wie vielen Unterhaltungen dieser Kategorie
Ungelesenes liegt. Die Zahl ist der Posteingangs-Badge der Seitenleiste, nach Tabs aufgeteilt — die
Tabs ergeben zusammen also genau ihn. Sie steht auf jedem Tab, auch auf dem, auf dem du gerade bist,
und ist bei null ausgeblendet. Wie die Badges der Seitenleiste ist sie ein Link: Ein Klick darauf
öffnet den Tab mit nur seinen ungelesenen Unterhaltungen, ein Klick irgendwo sonst auf den Tab
öffnet den ganzen Tab. Abschalten lässt sie sich unter **Einstellungen → Posteingang →
Kategorien**. (Frühere Versionen hielten diese Zahl von den Tabs fern, mit dem
Argument, Badge und fette Zeilen sagten Ungelesenes schon. Sie können aber nicht sagen, *wo*: Zeigt
der Posteingangs-Badge 1, ist Primär geöffnet und leer, deutete nichts auf der Leiste auf den Tab
mit der Post.) Die Leiste ist live — Fähnchen, Zahlen und Absendernamen aktualisieren sich an Ort und
Stelle, wenn Post eintrifft, ohne auf ein Neuladen zu warten, und ein Hinweis verschwindet in
dem Moment, in dem du seinen Tab anschaust.

Ein Tab mit ungelesener Post trägt außerdem die Farbe seiner Kategorie auf dem Symbol. Nicht der
Tab, auf dem du gerade bist — dessen Post steht ohnehin in der Liste darunter, und die Farbe soll
auf das zeigen, was du *nicht* siehst. Die Farbe sagt *hier liegt etwas*, die Zahl neben dem Namen
sagt, wie viel.

Am meisten bringt das unter **Nur ungelesene**, wo die Leiste sonst stumm ist: Jede Zeile auf dem
Schirm ist ungelesen, fette Schrift unterscheidet also nichts mehr, und der Posteingangs-Badge in
der Seitenleiste ist eine einzige Summe, die nicht sagen kann, in welchem Tab seine Post liegt.
Ohne die Farbe sieht ein voller Tab genauso aus wie ein leerer, und der einzige Weg zur Post ist,
alle Tabs der Reihe nach anzuklicken. Im normalen Posteingang wird sie ebenfalls gezeichnet,
damit die Leiste überall dasselbe bedeutet.

Eine Konversation, die du in den Papierkorb geschoben hast, zählt nicht mehr mit — genauso wenig,
wie sie noch in der Liste auftaucht. Ein farbiger Tab öffnet sich also immer auf Post.

Öffne den Bereich **Details** einer Nachricht, um zu sehen, warum sie dort liegt, wo sie liegt. Die
erste Zeile ist der Tab, in dem die Konversation tatsächlich steckt; darunter steht, was Gmail, die
Regeln und der Assistent jeweils gesagt haben, und welcher davon entschieden hat — die drei sind sich
öfter uneinig, als man denkt, und zu sehen, wer gewonnen hat, ist der Unterschied zwischen „eine
Einstellung ändern“ und „gar nichts ändern“.

Zwei Dinge sagt dir der Bereich, die leicht wie Fehler aussehen. Eine Konversation hat **eine**
Kategorie, die der neuesten Nachricht, die du darin bekommen hast — eine Antwort kann also die ganze
Unterhaltung aus dem Tab tragen, in den eine ältere Nachricht gehört; steht das an, sagt der Bereich
es. Deine eigenen Antworten zählen nicht. Und eine Kategorie,
die du per Drag auf einen Tab selbst gesetzt hast, hält gegen alles andere, was ebenfalls dort steht.

Ist es schlicht falsch, sagst du mit **Melden** unten im Bereich, wohin es gehört hätte. Das landet
bei deiner Administration unter [Gemeldete Mails](admin.md#gemeldete-mails), zusammen mit den drei
Urteilen und den Belegen dahinter — daraus wird eine Regel oder eine Anweisung geändert. Gesendet
werden Absender, Betreff und die Entscheidung; die Nachricht selbst nicht.

## Was eine Listenzeile zeigt

**Einstellungen → Posteingang → Nachrichtenliste** entscheidet, was jede Zeile der Mailliste trägt.
Jede Vorgabe ist das, was die Liste tat, bevor es die Option gab — es bewegt sich also nichts, bis du
etwas änderst. Oben auf der Seite steht eine Vorschau: vier erfundene Unterhaltungen, von derselben
Vorlage gezeichnet wie deine Liste, die sich beim Auswählen ändern. **Telefon**, **Schmal** und
**Breit** stellen ein, wie breit die Vorschauliste ist, denn wie eine Zeile aufgebaut ist, hängt von
der Breite der Liste ab.

| Bedienelement | Was es tut |
|---|---|
| **Einzeilige Darstellung** | Wann eine Zeile Absender, Betreff und Vorschau in eine Zeile setzt. **Sobald sie passt** ab mittlerer Listenbreite, wie bei Gmail, mit etwas engeren Zeilen; **Nur bei breiten Listen** ab einer sehr breiten; **Nie**. Schmaler wird die Zeile gestapelt: drei Zeilen auf dem Handy, dazwischen Absender und Betreff über der Vorschau |
| **Dichte** | Wie viel Platz eine Zeile bekommt: die Dichte aus der Darstellung **übernehmen**, oder **Komfortabel**, **Gemütlich**, **Kompakt** oder **Dicht** nur für die Liste. Siehe [Dichte](appearance.md#dichte-und-wie-ein-bereich-seine-eigene-bekommt) |
| **Vorschau** | Was eine Zeile von der Nachricht zeigt: **Keine**, **Hinter dem Betreff** in dessen eigener Zeile, **Eine Zeile** oder **Zwei Zeilen** darunter. Eine einzeilige Zeile zeigt die Vorschau hinter dem Betreff; bei **Zwei Zeilen** bricht sie einmal um, und die Zeile wird höher |
| **Anhänge** | **Ausgeblendet**, eine **Büroklammer** oder **Chips**: bis zu drei Dateien mit Namen unter der Vorschau, dann „+N“. Ein Chip öffnet den Betrachter für PDF, Bild, Video, Dokument, Tabelle, Präsentation, Textdatei oder Archiv und lädt alles andere herunter |
| **Labels** | **Vor dem Betreff** als Chips, als **Punkte** in der Farbe des Labels (der Name erscheint beim Überfahren), in einer **Eigenen Zeile** oder **Ausgeblendet** |
| **Absender** | **Alle**, die in der Unterhaltung geschrieben haben, oder nur der **Zuletzt** schreibende. In Gesendet und Entwürfe nennt eine Zeile so oder so die Empfänger. Liegt in einer Unterhaltung ein Entwurf, den du noch nicht gesendet hast, enden die Namen mit einem roten **Entwurf**, und die Vorschau ist die des Entwurfs, wie bei Gmail |
| **Datum** | **Intelligent** — heute die Uhrzeit, in diesem Jahr der Tag, davor das ganze Datum — oder **Datum und Uhrzeit** in jeder Zeile |
| **Anzahl der Nachrichten** | Die Zahl hinter dem Betreff einer Unterhaltung |
| **Pfeil für Beantwortet** | Ein Pfeil vor dem Betreff, wenn die neueste Mail der Unterhaltung beantwortet ist. Standardmäßig aus |
| **Stern** | Ob eine Unterhaltung ohne Stern ihren Umriss **Beim Überfahren** oder **Immer** zeigt |
| **Absenderkreise** | Der farbige Kreis mit der Initiale des Absenders — siehe den Fallstrick unten, dieser hier verschwindet nicht |
| **Konto-Ecke** | Das farbige Dreieck unten links in einer Zeile, das sagt, über welches Konto die Nachricht eingegangen ist. Standardmäßig an; gezeichnet wird es ohnehin nur in einer Liste, die mehrere Konten mischt |
| **Ungelesene Zeilen** | **Dezent**, **Standard** oder **Stark** — wie laut die Liste sagt, dass eine Zeile ungelesen ist |

**Ungelesene Zeilen** ändert den Farbton hinter der Zeile und den Akzentbalken daneben, und sonst
nichts. Der fette Absender und der fette Betreff bleiben bei jeder Einstellung, und zwar mit Absicht:
Fettschrift ist das Signal, das eine farbenblinde Leserin, eine lichtdurchlässige Fläche über einem
Foto und einen Ausdruck übersteht. Dezent nimmt den Farbton ganz weg, Stark vertieft ihn und setzt
einen Balken an die vordere Kante der Zeile.

Zwei Vorschauzeilen sind die Obergrenze, weil eine Zeile für zwei Platz hat. Die Knöpfe
zum Archivieren, Löschen, als Spam Melden, Zurückstellen und Gelesen-Markieren erscheinen, wenn der
Mauszeiger über einer Zeile steht; eine Einstellung, sie in jeder Zeile zu zeigen, gibt es nicht,
denn in jeder Liste, die nicht sehr breit ist, verdrängen sie den Betreff.

Die Ungelesen-Zahl neben dem Namen jedes Posteingangs-Tabs stellst du unter **Einstellungen →
Posteingang → Kategorien** ein, neben den Tabs, die sie zählt.

Diese Einstellungen gehören zu deinem Konto, nicht zum Browser, und standen früher auf der Seite
Erscheinungsbild. Sie sagen, was eine Zeile dir mitteilt, nicht, wie die App aussieht — ein
exportiertes Theme trägt sie deshalb nicht, ein Konfigurations-Backup schon. Die Android- und
iOS-Apps haben ihre eigene Liste und lesen von hier nur Konto-Ecke, Absenderkreise, Hervorhebung
ungelesener Zeilen und die Zahl der Vorschauzeilen.

**Absenderkreise lassen sich nicht abschalten, nur leeren.** Dieser Kreis *ist* das Auswahlkästchen
der Zeile: Das eigentliche Eingabefeld sitzt dahinter, und jede Sammelaktion in der Werkzeugleiste
liest es. Ihn auszuschalten übermalt die Identität — Farbe und Buchstabe gehen — und lässt ein
kleines quadratisches Kästchen stehen, wie das in der Werkzeugleiste. Die Fläche, die den Klick
annimmt, bleibt so groß wie der Kreis, und die Zeile behält ihre Höhe.

**Die Konto-Ecke taucht nur in einer Liste auf, die Konten mischt.** Auf einer Installation mit einem
einzigen Konto wurde sie nie gezeichnet, und sie einzuschalten lässt sie nicht erscheinen.

## Die Markierung „Neu“

Eine Konversation ist **neu**, bis ihre Zeile dir *gezeigt* wurde. Nicht geöffnet — gezeigt.
Scrollst du im Posteingang an etwas vorbei und klickst es nie an, verschwindet die Markierung, denn
es überrascht dich nicht mehr; die Konversation bleibt ungelesen, denn gelesen hast du sie immer
noch nicht. Das sind zwei verschiedene Fragen, und plMail behält beide Antworten.

Sie erscheint als gefülltes Fähnchen **Neu** neben dem Absender in der Zeile, als Zähler-Fähnchen
**„3 neu”** auf den Kategorie-Tabs des Posteingangs — der Hinweis, den du aus Gmail kennst — und
als stiller Punkt, ohne Zahl, auf den Labels und Rollen der Seitenleiste und auf Markiert.
Fähnchen wie Punkt bedeuten „hier ist etwas angekommen”, und genau das sagt ein
Ungelesen-Zähler nicht.

Nichts bleibt länger als **24 Stunden** nach seiner letzten Nachricht neu, ob du die Zeile je zu
sehen bekommen hast oder nicht. Eine Markierung, die sich nur abtragen lässt, indem man jede Zeile
anschaut, ist eine Schuld und keine Markierung — also läuft sie von selbst ab.

Auch Suchergebnisse räumen das Fähnchen ab: Eine Zeile, deren Absender und Betreff du gerade in
einer Trefferliste gelesen hast, ist dir gezeigt worden, in welcher Liste auch immer.

## Das Radar

plMail liest bestimmte Fakten aus Mails heraus, während sie ankommen: Sendungsnummern aus
Versandbestätigungen, Flüge aus Airline-Buchungen und Check-in-Mails, Veranstaltungstickets,
Issue- und Pull-Request-Aktivität aus GitHub-Benachrichtigungen, Einmalcodes zum Anmelden,
Rechnungen mit Betrag und Fälligkeit sowie Abos, die sich demnächst verlängern, und Testphasen, die
auslaufen. Jeder Fund wird eine kleine Karte.
Was ein Datum trägt, reiht sich im Kalender-Panel **Demnächst** ein, unter **Auf deinem Radar**;
eine Konversation, in der etwas gefunden wurde, zeigt ihre Karten außerdem in einer Leiste
**In dieser Konversation gefunden** über den Nachrichten. Die Karte eines Einmalcodes hat überall,
wo sie erscheint, eine Schaltfläche **Kopieren**; über den Nachrichten genügt ein Klick irgendwo auf
die Karte.

Mail im Spam ergibt keine Karten, auch nicht Mail, die du später dorthin verschiebst: Ihre Karten
verschwinden aus dem Panel und aus dem Bereich „Steht bald an“, und eine Spam-Konversation zeigt
keine über ihren Nachrichten — eine gefälschte Versandbenachrichtigung ist genau das, was Spam
nachahmt. **Kein Spam** (oder das Verschieben in den Posteingang) holt sie zurück. Der Papierkorb ist
etwas anderes: Wer eine Versandbestätigung löscht, hält das Paket nicht auf, also bleiben ihre Karten.

Auch ein Shop, der nie einen Zusteller nennt, ergibt ein Paket. Amazon nennt eine Bestellnummer und
einen Link in den eigenen Tracker und nirgends eine Sendungsnummer — genau das trägt dann die Karte.
Und ein Liefertag, der in Worten statt in Ziffern steht ("Arriving today", "Ankunft Montag"), wird
gegen den Eingang der Mail aufgelöst und nie gegen die Uhr: Wer eine alte Mail noch einmal liest,
landet auf demselben Tag wie beim ersten Mal. "Heute" ist der Tag, der in deinem Kalender stand, als
die Mail ankam, in der Zeitzone aus **Einstellungen → Allgemein → Sprache & Region** (oder der Vorgabe der Installation, wenn du
nie eine gewählt hast). Eine Mail, die früh morgens in Sydney oder abends in Los Angeles ankommt,
landet so nicht einen Tag daneben. Gelesen werden die Amazon-Shops amazon.de, amazon.com, amazon.fr,
amazon.co.uk, amazon.ca, amazon.com.au, amazon.in und amazon.sg, und der Button einer Karte öffnet
den Shop, der die Mail geschickt hat. Ein Datum mit Schrägstrichen wie "23/10/2026" wird bei den
Shops aus Ländern, die den Tag zuerst schreiben, als Tag/Monat gelesen, und nur mit Jahr; bei
amazon.com und amazon.ca gar nicht, weil dort der Monat vorne stehen kann.

Auch die französischen Zusteller werden gelesen — Colissimo, Chronopost, Mondial Relay, Colis Privé,
DPD France, GLS France (der achtstellige Code unter "Numéro de colis") und Cainiao, und Amazon.fr
wie die anderen Amazon-Shops. Ein Paket, das in einem Paketshop oder Locker auf dich wartet, hat
eine eigene Stufe, **Abholbereit**, weder unterwegs noch zugestellt, und sobald es abgeholt wurde
("Votre colis a été retiré", "récupéré par son destinataire"), ist es **Zugestellt**. Das
Pickup-Relaisnetz (network1.pickup.fr, network2.pickup.fr) wird ebenfalls gelesen, übergibt aber
die Pakete mehrerer Zusteller, seine Adresse nennt also keinen davon: Eine Karte übernimmt den
Zusteller aus dem Absendernamen, wenn der mit Chronopost oder Colissimo beginnt, und trägt sonst
die Überschrift **Pickup**, ohne Zusteller und ohne Sendungslink. Noch nicht gelesen werden die
Stufen "an den Absender zurück" und "Zustellversuch gescheitert". Die Zufriedenheitsumfrage, die
ein Zusteller nach der Zustellung schickt, wird ignoriert, damit sie eine Karte **Zugestellt**
nicht in etwas anderes zurückverwandelt. **Zugestellt** ist ein Paket erst, wenn die Mail sagt, dass
es passiert ist: "will be delivered", "scheduled to be delivered" oder "when it's delivered" meinen
eine Zustellung, die noch kommt. Und eine Nummer, die als etwas anderes beschriftet ist, etwa
"Order number", "Reference" oder "Bestellnummer", gilt nicht als Sendungsnummer, auch wenn sie so
aussieht.

### Der Bereich „Steht bald an“

Datierte Insights erscheinen außerdem im Bereich **Steht bald an**: höchstens drei, das Nächste
zuerst, jeweils mit dem, was es ist, wann es ist, und der einen Schaltfläche, die sich lohnt
(**Verfolgen**, die Sache auf GitHub, oder **Kopieren** bei einem Einmalcode). Es ist dieselbe Menge, die auch das Radar-Panel führt,
nur dort gesagt, wo du ohnehin bist: Das Panel beantwortet "Was steht an?", wenn du danach suchst,
der Bereich sagt dir, dass ein Paket in Zustellung ist, wenn du nicht gesucht hast.

Er ist ein Bereich wie die anderen in einem [Arbeitsbereich](workspaces.md): teile ihn, verschiebe
ihn, setz ihn neben die Liste oder unter den Kalender, oder schließ ihn über sein `⋯`-Menü. Auch ein
Arbeitsbereich ohne Mailliste kann ihn zeigen. Er zeigt die Konten des Arbeitsbereichs: in einem
Arbeitsbereich mit [Kontogruppen](workspaces.md#konten-seitenleiste-und-was-neu-ist) nur deren
Insights, in einem, der alle Konten zeigt, die aller Konten. Neue Konten und Arbeitsbereiche, die
gespeichert wurden, bevor er ein Bereich war, haben ihn über der Mailliste, wo er früher als Leiste
stand.

**Solange er nichts zu sagen hat, nimmt er keinen Platz ein.** An einem gewöhnlichen Tag ohne
Anstehendes klappt er weg, und die Bereiche daneben füllen seinen Platz; sobald etwas auftaucht,
kommt er von selbst zurück, in der Größe, die du ihm gegeben hast. Im Bearbeitungsmodus ist er immer
zu sehen, damit du ihn dort verschieben oder schließen kannst. Auf dem Telefon ist er ein Tab, mit
einem Zähler für seine Karten, und nur, solange er welche hat.

Der Bereich hält sich selbst aktuell. Findet ein Durchlauf etwas Neues, aktualisiert er sich an Ort
und Stelle, ohne Neuladen und ohne dass du auf einer bestimmten Seite sein musst.

**Das ✕ in seiner Kopfzeile heißt "gerade nicht", nicht "nie".** Es blendet die Karten aus, bis ein
Insight auftaucht, das der Bereich dir noch nie gezeigt hat: Ein Paket, das morgen losgeht, holt ihn
zurück, das eben Weggewischte bleibt fort. Dauerhaft ist das Ausblenden einer einzelnen Karte über
ihr `⋮`-Menü, und wenn die letzte Karte geht, klappt der Bereich weg. Ganz loswerden kannst du ihn,
indem du ihn schließt, oder mit dem Schalter unter **Einstellungen → Radar**, der ihn überall leer
lässt; die Fakten werden so oder so weiter gelesen und landen weiter im Radar-Panel und in der
Konversation.

**Wieder zeigen** unter **Einstellungen → Radar** nimmt das ✕ zurück, sodass die ausgeblendeten
Karten zurückkommen, ohne auf eine neue zu warten; die Schaltfläche ist da, solange etwas so
ausgeblendet ist. Willst du den Bereich auf dem Bildschirm behalten, aber klein, minimier ihn
stattdessen (`⌥ M`, oder **Minimieren** in seinem `⋯`-Menü): Er klappt auf eine Zeile zusammen, etwa
*3 stehen an · als Nächstes: Paket — Heute · 14:00*, und ein Klick öffnet ihn wieder. Siehe
[Arbeitsbereiche → Minimiert, ausgeblendet und bei Bedarf](workspaces.md#minimiert-ausgeblendet-und-bei-bedarf).

Das Auslesen ist deterministisch und lokal. Es läuft auf deinem eigenen Server, gegen
Absender-Domains, Header und feste Muster — Sendungsnummern, Flugcodes, `#123` —, ohne
Cloud-Dienst und ohne Modell: Nichts rät, und eine Mail, die auf kein bekanntes Muster passt,
ergibt schlicht nichts. Das ist ein bewusster Tausch — das Radar übersieht lieber ein Paket, als
eines zu erfinden.

Jede Quelle hat ihren eigenen Schalter unter **Einstellungen → Radar**. Schaltest du eine aus,
entstehen aus ihr keine neuen Karten mehr; was sie schon gefunden hat, bleibt, bis du es
ausblendest. Die Menge der Quellen ist absichtlich erweiterbar — ein Extraktor, der zu einem Build
hinzukommt, trägt sich selbst auf dieser Einstellungsseite ein und läuft los, ohne dass sich sonst
etwas ändert.

Neue Extraktoren lesen alte Mails nicht von allein noch einmal. `app:backfill insights` reicht
Mails, die schon in der Datenbank liegen, jedem eingeschalteten Extraktor. Gelesen werden die
letzten 24 Stunden, solange du nichts anderes sagst: `--since=7d`, `--since=2026-09-01` oder
`--since=all` gehen weiter zurück.

Einmalcodes sind die einzige Quelle, deren Zeitpunkt ein Ablauf ist und kein Termin. Die Karte
trägt den Moment, an dem der Code laut Mail nicht mehr gilt — "gültig für 10 Minuten", "gültig bis
09:30" —, und verschwindet damit vom Radar, wenn er tot ist, statt dort weiter benutzbar
auszusehen. Nennt die Mail keine Gültigkeit, trägt die Karte gar keine Zeit: Zehn Minuten zu raten
würde entweder einen Code zurückziehen, der noch geht, oder schlimmer, einen toten frisch
aussehen lassen. Das Radar zeigt so einen Code trotzdem, aber nur fünfzehn Minuten nach Eingang der
Mail; die Karte über der Mail selbst behält ihn.

### Eine Mail melden, die das Radar übersehen hat

Weil nichts rät, ergibt eine Mail in einer Form, für die noch niemand einen Parser geschrieben hat,
schlicht nichts — und das sieht genauso aus wie eine Mail, in der nichts drinsteht. **Fehlendes
Insight melden** im `⋮`-Menü einer Nachricht ist der Weg zu sagen, welches von beidem es war. Ein
kurzer Dialog fragt, was plMail hier hätte erkennen sollen — "Das ist eine Rechnung, fällig am 3."
— und legt die Meldung ab.

**Melden gibt die Mail weiter.** Die Meldung nimmt eine Kopie der Mail mit: Absender, Betreff,
Ankunftszeit und den Anfang des Textes, dazu deine Notiz. Diese Kopie landet in einem Bereich, den
deine Administration lesen und herunterladen kann, und der Dialog sagt dir das, bevor du
abschickst — denn ein Parser lässt sich nur an der Form einer echten Mail schreiben. Melde die
Mail, deren Form erkannt werden soll, und nicht eine, deren Inhalt du lieber für dich behältst.

Meldest du dieselbe Mail noch einmal, entsteht keine zweite Meldung — du korrigierst die erste,
deine Notiz steht dabei zum Ändern bereit. Was die Administration mit dem Stapel macht, steht unter
[Administration → Gemeldete Mails](admin.md#gemeldete-mails).

## Konversationen

Antworten klappen zu einer Konversation zusammen, von alt nach neu sortiert, die letzte
Nachricht aufgeklappt. Jede Nachricht hat ihr eigenes Menü: **Als Anhang weiterleiten**,
**Markieren**, **Archivieren**, **Als ungelesen markieren**, **Diese Nachricht löschen**,
**Drucken** und **Original anzeigen**.

Um eine Konversation von ihrer neuesten Nachricht an zu lesen, wähle **Neueste zuerst** unter
**Einstellungen → Lesen & Schreiben → Lesen → Reihenfolge in Konversationen**. Die neueste
Nachricht steht dann oben, weiterhin aufgeklappt, und **Antworten**, **Allen antworten** und
**Weiterleiten** stehen darüber statt am Ende der Seite — eine Antwort, die du schickst, kommt also
oben in die Konversation. Eine lange Konversation faltet in beiden Fällen dieselben Nachrichten
ein, und auch die eingefalteten stehen dann neueste zuerst. Das ist eine Einstellung der Web-App;
die Apps auf dem Handy behalten ihre eigene Reihenfolge.

Wenn du eine Nachricht einer Konversation löschst, bleibt die Konversation, wo sie ist: Sie steht im
Posteingang und unter ihren Labels, bis jede Nachricht darin im Papierkorb liegt, und zusätzlich im
Papierkorb. Jede Liste zeigt ihren Teil davon. Aus dem Papierkorb geöffnet zeigt sie nur die
gelöschten Nachrichten, von überall sonst nur die anderen. Absender, Vorschau, Datum und Anzahl der
Nachrichten in der Zeile gehören zum selben Teil, ebenso ihre Knöpfe: Im Posteingang ist sie Post mit
**Löschen**, im Papierkorb gelöschte Post mit **In den Posteingang** und **Endgültig löschen**. Eine
Konversation, die ganz im Papierkorb liegt, wird überall vollständig gezeigt.

### Einzelne E-Mails statt Konversationen

Wenn du lieber jede E-Mail für sich siehst, schalte die Konversationsansicht aus: **Konversationsansicht**
unten im Sortiermenü jeder Liste, `t` oder **Einstellungen → Posteingang → Nachrichtenliste →
Konversationsansicht**. Der Wechsel wirkt sofort, in der Liste, die du gerade ansiehst, und du kannst
jederzeit hin und her wechseln. Wechselst du in der Liste, sagt ein Hinweis, in welche Richtung, damit
ein versehentliches `t` nicht unbemerkt bleibt.

Ist sie aus, hat jede Liste eine Zeile pro E-Mail, mit dem Datum dieser E-Mail:

- **Jede E-Mail steht dort, wo sie abgelegt ist.** Deine eigenen Antworten stehen unter Gesendet,
  nicht im Posteingang neben der Mail, auf die sie antworten, und eine E-Mail einer Konversation, die
  im Papierkorb landet, verlässt die Liste, während der Rest der Konversation bleibt.
- **Eine geöffnete Zeile zeigt diese E-Mail**, mit derselben Leiste und denselben Antwortknöpfen wie
  eine Konversation. **Ganze Konversation zeigen** darüber öffnet den Rest.
- **Alles, was du mit einer Zeile machst, betrifft diese E-Mail:** Archivieren, Löschen, Markieren,
  gelesen und ungelesen, Labels, Verschieben nach, Anheften und Zurückstellen, aus der Zeile, der
  Leiste, mit einer Wischgeste, der Tastatur, über eine Auswahl oder indem du sie auf einen Ordner,
  ein Label, Markiert oder Ungelesen ziehst. Spam steht unter Verschieben nach.
- **Die Zähler für Ungelesenes zählen E-Mails**, die Zahl neben einem Ordner ist also, wie viele
  fette Zeilen er zeigt.
- **Kategorie-Tabs bleiben Sache der Konversation.** Eine E-Mail steht im Tab ihrer Konversation, und
  Mail in einen anderen Tab zu verschieben verschiebt die Konversation.

Beim Wechseln geht nichts verloren: Eine Anheftung oder Zurückstellung aus der einen Ansicht zeigt
sich in der anderen (siehe [Anheften](#anheften) und [Zurückstellen](#zurückstellen)).

**Original anzeigen** zeigt die Nachricht so, wie sie angekommen ist, und stellt die SPF-, DKIM-
und DMARC-Urteile daneben, sofern der Anbieter einen `Authentication-Results`-Header hinterlassen
hat. Sowohl dieser Punkt als auch **Drucken** öffnen in einem eigenen Tab. plMail bewahrt beim
Synchronisieren das Original jeder Nachricht auf; Nachrichten von Gmail und Microsoft werden beim
ersten Bedarf vom Anbieter geholt. Schlägt das fehl, zeigt **Original anzeigen** stattdessen eine
Rekonstruktion aus den gespeicherten Headern und dem Text und sagt das auch.

**Als Anhang weiterleiten** öffnet eine neue Nachricht, an der die Mail als `.eml`-Datei hängt,
benannt nach ihrem Betreff, statt zitiert zu werden: Der Empfänger bekommt die Nachricht mit allen
Headern und Teilen so, wie sie angekommen ist — das, was ein Support oder eine Missbrauchsmeldung
verlangt. Der Punkt steht im Menü jeder Nachricht und für die angehakten Zeilen im Menü **Mehr**
der Liste, eine Datei pro Zeile. Eine Konversationszeile hängt ihre neueste Nachricht an; ist die
Konversationsansicht aus, hängt jede E-Mail sich selbst an. Lässt sich das Original einer Nachricht
nicht holen, sagt das Fenster, welche es ist, und lässt sie weg, statt eine Rekonstruktion
anzuhängen. Für die angehängte Nachricht selbst gibt es keine Größengrenze; eine Nachricht, die für
deinen Mailserver zu groß ist, scheitert beim Senden.

HTML-Texte werden direkt eingebettet dargestellt und nicht in einem iframe. Vorher läuft der
Text genau einmal, beim Import, durch einen Sanitizer: `cid:`-Verweise werden auf plMails
eigene Anhang-Route umgeschrieben, `<style>`-Blöcke werden auf die Elemente heruntergezogen,
für die sie galten, und Skripte, iframes und Klassen fallen weg. Ein Formular wird aufgelöst statt
entfernt: Sein Inhalt bleibt, seine Textfelder und Auswahllisten fallen weg, und die Mail sieht so
aus, wie ihr Absender sie für ein Mailprogramm ohne Formulare gedacht hat. Links werden gezwungen,
außerhalb der App zu öffnen.

Eine Webadresse, die der Absender nur ausgeschrieben hat, ist ebenfalls ein Link, in HTML- und in
reinen Textnachrichten, wenn sie mit `https://`, `http://` oder `www.` beginnt. Ein Name allein, wie
`example.org`, bleibt Text.

### Ein langes Gespräch zusammenfassen

Wo der Assistent eingeschaltet ist — von einer Administratorin, und von dir unter
**Einstellungen → Assistent** — trägt eine Konversation aus zwei oder mehr Nachrichten, deine Entwürfe nicht mitgezählt, am rechten
Ende ihrer Betreffzeile einen Knopf **Gespräch zusammenfassen**. Vorher wird nichts
zusammengefasst, und vorher gibt es auch nichts anzusehen: Die Karte erscheint über den
Nachrichten, wenn du danach fragst, und nicht früher. Eine
Zusammenfassung ist das Teuerste, was plMail von einem Modell verlangt: Rechne beim ersten Mal nach
einer ruhigen Phase mit rund einer Minute, danach mit etwa der Hälfte. Der Text kommt Stück für
Stück an, du siehst also, dass etwas passiert. **Anhalten** bricht ab und behält nichts.

Die Zusammenfassung entsteht aus den Nachrichten selbst und aus sonst nichts — nicht aus deinen
Notizen unter **Einstellungen → Assistent**, die dafür da sind, wie *du* angeschrieben werden
möchtest, und die in einer Beschreibung fremder Mail nichts zu suchen haben. Ein deutsches Gespräch
bekommt eine deutsche Zusammenfassung. Deine Entwürfe bleiben draußen: Eine Antwort, die du noch
nicht gesendet hast, gehört nicht zu dem, was gesagt wurde, und die Zusammenfassung veraltet nicht,
während du eine schreibst.

#### Wenn das Gespräch zu lang ist, um es ganz zu schicken

Es gibt eine Grenze dafür, wie viel von einem Gespräch auf einmal zum Modell geht, und die sucht
plMail sich nicht aus: Ein Modell kann nur eine bestimmte Menge Text auf einmal halten, und alles
darüber fällt kommentarlos weg — eine Zusammenfassung eines übergroßen Gesprächs würde also
stillschweigend beschreiben, welches Ende zufällig übrig geblieben ist. Statt das passieren zu
lassen, kürzt plMail vorher und sagt, dass es gekürzt hat.

Zwei Arten von Kürzung, und die Karte benennt beide:

- Ein langes Gespräch wird aus **Anfang und jüngsten Nachrichten** zusammengefasst; die Mitte fällt
  weg, mit einem Hinweis, um wie viele Nachrichten es ging.
- Eine einzelne riesige Nachricht — eine Kette, die ein Dutzend Mal weitergeleitet und zitiert wurde,
  ist *eine* Nachricht und nicht zwölf — wird **abgeschnitten**.

In beiden Fällen steht auf der Karte *„Das Gespräch war zu lang, um es ganz zu schicken“*, und
darunter **Stattdessen das ganze Gespräch zusammenfassen**.

Dieser Knopf tut, was er sagt: Er schickt alles und bittet den Modell-Host, dafür Platz zu machen.
Rechne mit deutlich mehr Zeit — bei einem langen Verlauf eher Minuten als Sekunden — und damit, dass
es der Maschine hinter dem Modell mehr abverlangt. Es wird nichts gemerkt: Es gilt für die eine
Zusammenfassung, um die du gebeten hast, und für keine andere. Ist das Gespräch so lang, dass selbst
das nicht reicht, bekommst du trotzdem eine Zusammenfassung, der Hinweis bleibt stehen, und der
Knopf verschwindet, statt dich zweimal dasselbe abwarten zu lassen.

**Das läuft im Hintergrund, du musst nicht dabeibleiben.** Auf der Karte steht, dass es in der
Warteschlange ist, und danach bist du frei: Mach die Konversation zu, geh zu einer anderen, schließ
den Tab ganz. Die Zusammenfassung wird von einem Worker geschrieben und gespeichert, wenn sie fertig
ist — beim nächsten Öffnen des Gesprächs ist sie da, und wenn du noch draufschaust, taucht sie von
allein auf.

Das ist keine Bequemlichkeit, sondern der einzige Weg, auf dem es zuverlässig funktioniert. Eine
normale Zusammenfassung ist schnell genug, um ihr beim Ankommen zuzusehen — deshalb streamt sie. Eine
vollständige schweigt minutenlang, während das Modell liest, und eine Browser-Verbindung, die über
diese Stille offen gehalten wird, hat einen Proxy, ein Netzwerk und ein zuklappendes Notebook in
sich — jedes davon kann sie beenden, ohne jemandem Bescheid zu sagen. Die Arbeit an einen Worker zu
geben, beseitigt diese Abhängigkeit, statt sie zu überdauern zu versuchen.

**Reißt die Verbindung ab, während sie geschrieben wird, wird sie trotzdem fertiggestellt.** Lad die
Konversation neu, dann ist die Zusammenfassung da. Das deckt ein zuklappendes Notebook ab, ein
wegbrechendes Netz und einen Reverse Proxy, der bei einer langsamen Antwort aufgibt — nichts davon
kann plMail sehen, und alles davon hat die Arbeit früher an der Stelle weggeworfen, an der es
passiert ist. Eine andere Konversation zu öffnen oder den Tab zu schließen zählt als Weggehen, nicht
als Nein — auch diese Zusammenfassung wird fertig und wartet auf dich. Nur **Anhalten** bricht
wirklich ab und behält nichts.

Einmal geschrieben, wird sie aufbewahrt und beim nächsten Öffnen der Konversation ohne Wartezeit
wieder angezeigt. Kommt danach eine Antwort, siehst du sie ausgegraut mit dem Hinweis, dass sich das
Gespräch geändert hat, und einem Knopf für eine neue. Lesen, Markieren oder Labeln der Konversation
löst das nicht aus — nur die Nachrichten selbst.

Es ist die Darstellung eines Modells, nicht die Mail. Die Zeile darunter sagt das, und die
Nachrichten stehen direkt darunter.

### Eine Nachricht übersetzen

Wo die Administration das Übersetzen eingeschaltet hat, steht im **⋮**-Menü einer Nachricht
**Übersetzen**. Damit wird diese eine Nachricht in deine Sprache übersetzt: in die Sprache, in der
plMail läuft, oder in die, die du unter **Einstellungen → Assistent → Übersetzen in** gewählt hast —
dort gibt es viel mehr Sprachen als Oberflächen von plMail. Übersetzt wird erst, wenn du darum bittest.

Die Übersetzung tritt an die Stelle der Nachricht, auf einem Blatt mit gestricheltem violettem Rand
und einem Etikett **KI-Übersetzung** an der Ecke, damit sie nie für das gehalten wird, was der
Absender geschrieben hat. Zeigst du auf das Blatt, nennt es das Modell, das übersetzt hat. Darüber,
unter dem Absender, steht ein Schalter **Original · Deutsch** und **Englisch · KI**: Die gedrückte
Hälfte ist die, die du liest, und ein Klick auf die andere schaltet um, so oft du willst. Die Sprache
der Nachricht ist die, die das Modell beim Übersetzen nennt; nennt es keine, steht im Schalter nur
**Original**. Die Übersetzung kommt Stück für Stück an; wie
lange das dauert, hängt von der Maschine ab, auf der das Modell läuft, und auf einer ohne
Grafikkarte braucht eine lange Nachricht Minuten. Du musst nicht warten: Verlässt du die Nachricht,
wird sie trotzdem fertig übersetzt und öffnet sich beim nächsten Mal übersetzt.

Einmal geschrieben, wird die Übersetzung aufbewahrt, und die Nachricht öffnet sich ohne Wartezeit als
Übersetzung. Ändert sich die Nachricht selbst danach, sagt das Blatt das, und neben dem Schalter
erscheint **Noch einmal übersetzen**.

Eine Nachricht, die schon in deiner Sprache ist, wird nicht übersetzt: Das Modell hört auf, sobald
es die Sprache genannt hat, eine Zeile unter dem Absender sagt, dass es nichts zu übersetzen gibt,
und die Nachricht bleibt, wie sie ist. Auch das wird aufbewahrt, eine neue Anfrage kostet also nichts.

Geschickt wird der eigene Text der Nachricht, als reiner Text:

- **Ohne die früheren Nachrichten, die sie zitiert.** Die hast du schon, jede lässt sich für sich
  übersetzen, und sie jedes Mal mitzuschicken, würde jede Antwort in einem langen Gespräch langsamer
  machen. Das Blatt sagt, wenn etwas weggelassen wurde. Eine Weiterleitung ohne eigenen Text wird
  ganz geschickt.
- **Bis etwa 6.000 Zeichen.** Eine längere Nachricht wird von ihrem Anfang her übersetzt, und das
  Blatt sagt das.

Die Übersetzung ist reiner Text: Layout, Bilder und Links bleiben im Original. Antworten und
Weiterleiten zitieren immer das Original, nie die Übersetzung.

Es ist die Übersetzung eines Modells, und kleine Modelle machen Fehler, die sich gut lesen — ein
Wochentag, eine Zahl, ein Name. Wo es darauf ankommt, sieh ins Original oder frag beim Absender nach.

## Labels

Labels legst du selbst an, über **Label erstellen** in der Seitenleiste oder unter
**Einstellungen → Labels**. Ein Label hat einen Namen, eine von neun Farben — Grau, Rot,
Orange, Bernstein, Grün, Petrol, Blau, Violett oder Rosa — und wahlweise ein übergeordnetes
Label, worüber die Verschachtelung läuft. Ein Label lässt sich aus der Seitenleiste ausblenden,
ohne es zu löschen.

Ein Label anzulegen legt nie einen Ordner an. Gmail bekommt das Label, sobald es das erste Mal auf
eine Nachricht angewendet wird, und Umbenennen und Löschen werden zu Gmail und Microsoft gespiegelt;
siehe [Labels beim Anbieter](accounts.md#labels-beim-anbieter). Bei einem reinen IMAP-Konto
markiert ein Label, das du auf eine Nachricht setzt, die Nachricht und verschiebt nichts: Es bleibt
in plMail oder wird, wenn [Labels als Schlüsselwörter](accounts.md#labels-als-schlüsselwörter) an
ist, ein IMAP-Schlüsselwort, das andere Mailprogramme sehen. Bei einem Microsoft-Konto ist ein Label eine
Outlook-Kategorie; siehe [Labels als Outlook-Kategorien](accounts.md#labels-als-outlook-kategorien).

Die Ordner eines IMAP-Kontos erscheinen in der Seitenleiste unter dem Konto — der Posteingang,
Gesendet und jeder Ordner, den der Server hat —, ebenso die Mailordner eines Outlook-Kontos. Das sind
Orte, keine Markierungen: Eine Nachricht liegt in einem davon, und **Verschieben nach** in einen davon
oder eine Konversation darauf zu ziehen verschiebt die Mail auf dem Server dorthin. **Label vergeben**
bietet nur die Labels an, die auf dem Konto Markierungen sind, ein Label zu setzen verschiebt Mail also
nie. Der Bereich LABELS enthält diese Markierungen; schalte **Ordner unter Labels** unter
**Einstellungen → Labels** ein, um dort auch Ordner aufzulisten, die dann statt eines Punkts einen
Ordner tragen. Ordner legst du in der eigenen Ordnerliste des Kontos an, benennst sie dort um und
löschst sie dort, nie dadurch, dass du ein Label anlegst oder umbenennst; siehe
[Ordner](accounts.md#ordner).

### Labels aus mehreren Postfächern

Jedes Postfach hat seine eigenen Labels, zwei Konten mit einem Label „Rechnungen“ haben also zwei
Labels. Der Bereich LABELS listet sie trotzdem einmal: eine Zeile je Name, über deine eigenen Konten
und die geteilten Postfächer, die du in deinen Posteingang gelegt hast. Die Zeile zeigt die Mail aller,
und ihre Zahl zählt alle. Namen, die sich nur in der Groß- und Kleinschreibung unterscheiden, sind
dieselbe Zeile.

- **Einstellungen → Labels → Labels in der Seitenleiste** legt fest, wie Labels aufgelistet werden:
  **Zusammen**, eine Zeile je Name; **Getrennt**, die Labels jedes Postfachs in LABELS mit dem Namen
  des Postfachs daneben; oder **Nach Konto**, unter jedem Konto (siehe unten).
- Der Stift neben einer Zeile öffnet die Zeile, wie du sie siehst: eine eigene Farbe für sie und **In
  meiner Liste ausblenden**. Beides gilt nur für dich; die Labels der Postfächer behalten ihre Farben
  und bleiben für alle anderen sichtbar. Eine ausgeblendete Zeile steht unter **Labels in der
  Seitenleiste**, mit **Einblenden**, um sie zurückzuholen. Derselbe Dialog nennt die Postfächer, in
  denen das Label ist, mit **Bearbeiten** für jedes, das du ändern darfst; das ändert das Label dieses
  Postfachs für alle, die es lesen.
- **Label vergeben** und das Ziehen von Mail auf eine Zeile setzen auf die Mail jedes Postfachs dessen
  eigenes Label. Ein Postfach ohne dieses Label bekommt eines, mit demselben Namen und derselben
  Farbe, sofern du es organisieren darfst; ein Label von dir, das noch auf keiner Mail ist, funktioniert
  genauso und bleibt in deiner Liste. **Verschieben nach** einer Zeile verschiebt die Mail jedes
  Postfachs zu dessen eigenem Label oder Ordner mit dem Namen. Hat ein Gmail-Postfach keines, wird
  das Label angelegt. Hat ein reines IMAP- oder Outlook-Postfach keinen, fragt plMail zuerst, denn das
  heißt ein neuer Ordner auf dem Mailserver, den auch andere Mail-Apps sehen: **Ordner anlegen und
  verschieben** oder **Nur verschieben, wo es ihn gibt**; dann bleibt die Mail dieses Postfachs, wo sie
  ist. Beim Verschieben einer ganzen Liste wird nicht gefragt, und sie bleibt, wo sie ist. Um IMAP-Mail
  nur zu markieren, ohne sie zu verschieben, nimm **Label vergeben**.
- Bei einem mit dir geteilten Postfach entscheidet **Seine Labels bei deinen zeigen**, neben dem
  Posteingang, in dem es liegt, unter **Einstellungen → Konten → Mit dir geteilt**, ob seine Labels
  zu deinen Zeilen kommen. Ausgeschaltet bleibt seine Mail in deinem Posteingang und seine Labels
  bleiben unter dem Postfach.

### Labels nach Konto

Wähle **Nach Konto** unter **Einstellungen → Labels → Labels in der Seitenleiste**, um Labels
stattdessen unter ihrem Konto aufzulisten. Jedes Konto in der Seitenleiste zeigt dann alle seine Labels neben seinen Ordnern,
verschachtelt wie auf dem Konto selbst; ein Label trägt seinen Farbpunkt, ein Ordner keinen. Der
Bereich LABELS behält nur Labels, die noch auf keinem Konto sind, und fehlt, solange es keine gibt.

- Ein Label unter einem Konto zeigt die Mail dieses Kontos mit dem Label, und seine Zahl ungelesener
  Mails ist die dieses Kontos.
- Ein Label, das auch auf anderen Konten ist, trägt ein Verknüpfungszeichen; fährst du mit der Maus
  darüber, nennt es die anderen. Umbenennen oder Löschen unter **Einstellungen → Labels** betrifft
  alle davon.
- Der Stift neben einem Label benennt es **nur für dieses Konto** um. Das Label dieses Kontos und seine
  Mail wandern zu einem Label mit dem neuen Namen, und das Label wird auf dem Mailserver umbenannt;
  die anderen Konten behalten den alten Namen. Darunter verschachtelte Labels dieses Kontos gehen mit.
  Ein Filter, der nur auf diesem Konto läuft und das Label vergibt, vergibt jetzt das neue, und wenn
  du für das Label Benachrichtigungen bekommst, bekommst du sie auch für das neue. Eine Farbe, die du
  dort ohne neuen Namen änderst, gilt für das Label auf allen Konten.
- Benennst du ein Label so wie ein anderes Label, schließt es sich diesem an, sofern das andere noch
  nicht auf diesem Konto ist. Ein Label, das du für ein Konto umbenannt hast, ist nach dem
  Zurückbenennen wieder ein einziges Label; das geht auch unter **Einstellungen → Labels**.
- **Neues Label…** am Ende der Liste eines Kontos legt ein Label nur auf diesem Konto an. Gmail und
  Outlook bekommen es sofort, nicht erst, wenn es zum ersten Mal auf Mail gesetzt wird.

Eine Konversation auf ein Label unter einem Konto zu ziehen vergibt das Label, wie unter LABELS; auf
einen Ordner verschiebt sie. Beides nimmt nur Konversationen dieses Kontos an.

In der Seitenleiste können mehrere Konten gleichzeitig aufgeklappt sein, und jedes bleibt offen, bis
du es zuklappst. Die Schaltfläche neben **Konto hinzufügen** in der Überschrift KONTEN klappt alle auf,
oder alle zu, sobald jedes offen ist.

In einer geöffneten Konversation zeigt jede Nachricht ihre Labels. Ein Ordner, in dem sie liegt,
trägt einen Ordner und hat kein ×, denn Mail aus einem Ordner zu nehmen ist ein Verschieben; ein Label
hat ein ×, das es von dieser Nachricht nimmt.

Ein Label zu löschen entfernt es aus **jedem** Konto und nimmt untergeordnete Labels mit.
Nachrichten werden nicht gelöscht; sie behalten ihre übrigen Labels. Löschen kannst du eines aus dem
Label-Dialog der Seitenleiste ebenso wie aus **Einstellungen → Labels**, und der Dialog sagt klar,
dass das Label aus jedem Konto verschwindet und wie viele untergeordnete Labels mitgehen — statt
dich etwas bestätigen zu lassen, dessen Reichweite er verschwiegen hat.

Ist das Label ein Ordner auf deinem Mailserver — jeder Ordner eines reinen IMAP-Kontos oder ein
Mailordner bei Outlook —, wird der Ordner dort ebenfalls gelöscht, damit die nächste Synchronisierung
das Label nicht zurückbringt. Ein Ordner lässt sich nicht löschen, solange Mail darin liegt; liegt
welche darin, fragt der Dialog deshalb zuerst, wohin sie soll: **Posteingang**, **Archiv**,
**Papierkorb** oder einer deiner anderen Ordner. Die Mail wird verschoben, der Ordner wird gelöscht,
sobald der Server ihn leer meldet, und erst dann verschwindet das Label. Das läuft im Hintergrund und
erscheint in der Aktivitätsanzeige, die auch sagt, auf welchen Ordner sie wartet. Liegt auf dem
Server noch Mail, die plMail nie importiert hat, wird nichts gelöscht: Ordner und Label bleiben, und
die Anzeige nennt den Ordner. Lehnt der Server das Löschen des Ordners ab, endet der Vorgang sofort
mit der Begründung des Servers, und das Label bleibt. Einen Ordner, dessen Mail plMail noch
importiert, kannst du erst löschen, wenn der Import fertig ist; der Dialog sagt dir das. Ein Gmail-Label
oder eine Outlook-Kategorie ist eine Markierung und kein Ort, deshalb fragt das Löschen dort nichts
und verschiebt nichts.

Um ein Label auf einem Konto zum Ordner zu machen, öffne das Label und wähle unter **Wo dieses Label liegt** erst **Pro Konto ändern** und dann **Zum Ordner machen**. Das geht auf einfachen IMAP- und auf Outlook-Konten.
Auf IMAP fragt der Dialog, wohin der Ordner kommt, **Oberste Ebene** oder in einen beliebigen Ordner des Kontos, und startet mit dem Ort, den du dort zuletzt gewählt hast; ein Label unter einem, das dort schon Ordner ist, kommt in diesen Ordner, und der Dialog sagt das.
Nachrichten mit diesem Label auf diesem Konto werden in den neuen Ordner verschoben, außer denen in Papierkorb, Spam, Gesendet und Entwürfe; der Dialog nennt vorher die Anzahl. Auf Outlook wird die gleichnamige Kategorie entfernt.

**Zum Label machen** tut das Gegenteil, bei einem Ordner ohne Unterordner. Wähle, wohin seine Nachrichten sollen; plMail verschiebt sie, löscht den Ordner auf dem Server und setzt das Label wieder als Markierung an diese Nachrichten.
Behält der Server Nachrichten im Ordner, schlägt der Auftrag mit einem Hinweis fehl: Der Ordner bleibt, und bereits verschobene Nachrichten bleiben ohne das Label dort, wohin sie verschoben wurden.

### Verschieben nach

Der Ordner-Knopf — neben **Löschen** in der Leiste über einer Auswahl und neben dem Label-Knopf in
einer geöffneten Konversation — verschiebt Mail in einem Schritt an einen Ort. Was ein Ort ist, hängt
vom Konto ab:

| Konto | **Verschieben nach** bietet | Dorthin verschieben |
|---|---|---|
| Reines IMAP, Microsoft | seine Ordner, dazu **Posteingang**, **Spam** und **Papierkorb** | Verschiebt die Mail auf dem Server in den Ordner |
| Gmail | **Posteingang**, **Spam** und **Papierkorb**; mit **„Verschieben nach“ bietet Labels an** auch seine Labels | Setzt das Label und nimmt die Mail aus dem Posteingang, wie in Gmail |
| JMAP | jedes Label | Verschiebt die Mail in dieses Postfach |

**„Verschieben nach“ bietet Labels an** ist ein Schalter in der Zeile eines Gmail-Kontos unter
**Einstellungen → Konten**, aus, bis du ihn einschaltest. Solange er aus ist, endet die Auswahl mit einer Zeile, die sagt, wessen
Labels fehlen, und zu dieser Seite führt. In einer Liste, deren Auswahl mehrere
Konten umfasst, bietet die Auswahl an, was auf irgendeinem davon ein Ort ist, und jede Konversation
wird so verschoben, wie ihr eigenes Konto es tut: in den Ordner, wo das Label einer ist, und mit dem
Label versehen und aus dem Posteingang genommen, wo es eine Markierung ist. Ein Verschieben legt nie
einen Ordner an.

Welche Kopie verschoben wird, hängt davon ab, wo du bist:

| Wo du bist | Was „Verschieben nach *Belege*“ tut |
|---|---|
| **Posteingang** | Verschiebt die Konversation aus dem Posteingang nach *Belege* |
| Ein Ordner | Verschiebt die Kopie in diesem Ordner nach *Belege*; Kopien anderswo bleiben, wo sie sind |
| **Papierkorb** oder **Spam** | Verschiebt die Konversation nach *Belege*, aus Papierkorb und Spam heraus, ohne sie zurück in den Posteingang zu legen |
| Sonst überall — Suche, **Markiert** | Verschiebt die Kopie der Konversation im Posteingang, oder ihre Hauptkopie, nach *Belege* |

Listet die Auswahl Ordner auf, steht darüber ein Filterfeld. Tippe einen Teil des Namens: Groß- und
Kleinschreibung und Akzente spielen keine Rolle, und der Name eines Ordners bringt die Ordner darin
mit. **Enter** verschiebt in den ersten, der übrig ist, der Pfeil nach unten geht in die Liste, und
**Escape** schließt die Auswahl.

Deine eigenen Antworten in **Gesendet** bleiben in Gesendet. Ein Klick wendet die Wahl sofort an; es
gibt nichts zu bestätigen. **Posteingang** holt eine Konversation zurück; **Spam** und **Papierkorb**
tun, was ihre eigenen Knöpfe tun. Die Liste, in der du schon bist, ein Ordner, in dem die
Konversation schon liegt, und **Papierkorb** oder **Spam** für Mail, die schon dort liegt, fehlen in
der Auswahl.

Eine Konversation auf einen Ordner unter einem Konto zu ziehen tut dasselbe wie **Verschieben nach**
in diesen Ordner. Sie auf ein Label im Bereich LABELS zu ziehen setzt das Label und lässt die Mail,
wo sie ist, wie **Label vergeben**.

Verschieben, Labeln und Archivieren zeigen für ein paar Sekunden **Rückgängig**. Es stellt genau
die Labels wieder her, die jede Konversation vorher hatte — bei einer gemischten Auswahl ist das
nicht dasselbe wie die Aktion umzukehren: Eine schon archivierte Konversation, die mit angehakt
war, bleibt archiviert. Für eine Aktion, die im Hintergrund über eine ganze Ansicht lief, gibt es
kein Rückgängig. Der Ring um das Symbol der Meldung zeigt, wie lange sie noch bleibt; zeigst du mit
der Maus auf die Meldung, wartet sie, bis du sie wieder verlässt.

Archivieren, Löschen, Verschieben, Wiederherstellen und Zurückstellen nehmen die Konversation aus der
Liste, sobald du sie wählst, ohne auf den Server zu warten. Lehnt der Server ab oder ist er nicht
erreichbar, kommt die Konversation an ihren Platz zurück, angehakt, wenn sie es war, und eine
Meldung sagt, was schiefging. Ausgenommen ist eine Aktion über eine ganze Ansicht: Diese Zeilen
bleiben, bis der Hintergrundjob sie verschoben hat.

## Suche

Das Suchfeld steht auf jeder Seite oben und antwortet unter `/mail/search`. Freier Text läuft
als echte Volltextabfrage gegen Postgres — mit Stammformen und Rangfolge, nicht als Suche nach
Teilzeichenketten — und lässt sich mit allen Operatoren kombinieren, die du eintippst. Hostnamen
und Adressen werden nach ihren Bestandteilen indiziert: `wirhub` findet also auch eine Mail, in
deren Text nur `help.wirhub.de` steht.

| Operator | Nimmt | Trifft |
|---|---|---|
| `from:` | einen Namen oder eine Adresse | Absenderadresse oder Anzeigename |
| `to:` | eine Adresse | die An-Liste |
| `cc:` | eine Adresse | die Cc-Liste |
| `subject:` | Wörter | die Betreffzeile |
| `label:` | einen Labelnamen | ein Label, das du angelegt hast |
| `has:attachment` | — | akzeptiert auch `has:attachments` |
| `is:unread`, `is:read`, `is:starred` | — | Lesestatus und Markierungen |
| `in:` | einen Postfachnamen | siehe unten |
| `after:` | ein Datum | empfangen am oder nach |
| `before:` | ein Datum | empfangen vor |

`in:` nimmt `inbox`, `sent`, `drafts` (oder `draft`), `trash` (oder `deleted`, oder `bin`),
`junk` (oder `spam`), `archive` (oder `archived`) und `snoozed`. Werte in Anführungszeichen
bleiben zusammen, `from:"Ada Lovelace"` funktioniert also.

Die Suche lässt Spam und Papierkorb aus, solange du sie nicht mit `in:spam` oder `in:trash`
verlangst, so wie die Listen auch. Die Vorschläge beim Tippen lassen beide aus. Klickst du im Spam
oder im Papierkorb in das Suchfeld, steht dort schon `in:spam` oder `in:trash`, und die Suche
durchsucht diesen Ordner. Löschst du es, suchst du stattdessen überall sonst.

Vorschläge erscheinen beim Tippen — und **echte Treffer** ebenfalls: die zehn neuesten passenden
Konversationen, unter den Operator-Vorschlägen, etwa ab dem dritten Zeichen. Sie sind eine Vorschau
und nicht die Antwort: Es laufen nur die Durchgänge, die schnell genug für jeden Tastendruck sind.
Ein Treffer, den es nur als Bruchstück mitten in einem Wort in einem langen Text gibt, ist deshalb
nicht dabei. Die Eingabetaste startet die vollständige Suche — dort steckt er.

Sobald deine Anfrage einen Operator trägt, tritt die Vorschau ganz zurück. Sie kann `is:unread`
oder `label:` nicht einlösen, und zehn ungefilterte Zeilen unter einer gefilterten Anfrage sehen
aus wie zehn eingelöste — das wäre schlimmer, als gar nichts zu zeigen.

Operatoren werden aus der Liste oben vervollständigt;
`from:`, `to:` und `cc:` vervollständigen gegen deine gesammelten Kontakte, denn sich nicht zu
erinnern, wie ein Absender sich schreibt, ist meistens der Grund, warum du das Suchfeld
geöffnet hast. Die Eingabetaste übernimmt den hervorgehobenen Vorschlag, solange die Liste
offen ist, und schickt die Suche sonst ab; die Tabulatortaste übernimmt ihn, die Pfeiltasten
bewegen sich darin, und das erste Escape schließt die Liste, während ein zweites das Feld
leert. Die letzten acht Suchen bleiben im Browser und werden angeboten, sobald das Feld leer
und aktiv ist.

Ein Operator, den plMail nicht erfüllen kann — `is:important`, `in:nowhere`, ein Datum, das
keines ist — wird zu gewöhnlichem Text, statt weggeworfen zu werden. Das ist Absicht: ein
verworfener Filter ist ein Filter, den du verlangt und nicht bekommen hast, und heraus käme
eine Seite mit allem, was sich liest, als wäre die Suche ignoriert worden. Als freier Text
findet er wenig bis nichts, und das ist immerhin die Wahrheit.

Eine Abfrage, die aus nichts als einem halb getippten Operator besteht — `from:` ohne Wert —
liefert eine leere Seite und nicht das ganze Postfach.

**Eine Trefferzeile zeigt dir, warum sie da ist.** Jedes Vorkommen deiner Wörter ist im Betreff und
in der Vorschau markiert, und die Vorschau ist ein Ausschnitt der Nachricht rund um den Treffer
statt ihrer ersten Zeile — die steht meist ganz woanders, und genau sie hat die Zeile früher
gezeigt. Markiert wird mit derselben Stammformbildung, mit der auch gesucht wird: Eine Suche nach
`running` markiert `run`.

Eine Zeile, die über etwas gefunden wurde, das die Vorschau nicht zeigen kann — den Absendernamen,
ein Wort nur im Betreff, oder eine Bedeutungssuche ohne eines deiner Wörter darin — behält die
gewohnte Vorschau. Genauso jede Zeile, wenn deine Abfrage nur aus Operatoren besteht: `is:unread`
hat kein Wort zum Markieren.

Ergebnisse kommen **Neueste zuerst**. Der Schalter neben der Seitenblätterung stellt auf
**Relevanteste zuerst** um, also auf den Volltext-Rang — der beste Treffer führt, wann immer er
angekommen ist. Was du wählst, wird für deine nächste Suche gemerkt, und das Blättern behält es
bei. Ein Wechsel der Reihenfolge beginnt wieder auf der ersten Seite, denn Seite vier der einen
Reihenfolge ist Seite vier von nichts in der anderen.

### Nach Bedeutung suchen

Wenn eine Administratorin **Nach Bedeutung suchen** eingeschaltet hat, läuft neben den Wörtern noch
ein Durchgang mit: deine Abfrage wird in einen Vektor umgewandelt und mit der Mail verglichen, die
indexiert wurde. Er **ergänzt** immer nur — die normale Suche bleibt unverändert, und nichts, was er
findet, verdrängt etwas, das die Wörter gefunden haben.

Zeilen, die er allein hereingeholt hat, tragen ein kleines **Bedeutung**-Zeichen. Das ist die
Antwort auf „warum steht das in meinen Ergebnissen, obwohl nichts davon drinsteht, was ich getippt
habe“ — eine Zeile, die die Wörter gefunden haben, bekommt das Zeichen nie, auch dann nicht, wenn
die Bedeutung sie ebenfalls gefunden hätte.

Unter dem Suchfeld sagt eine ruhige Zeile, was dieser Durchgang tatsächlich getan hat, und die lohnt
sich, bevor du die Ergebnisse beurteilst:

| Was dort steht | Was es heißt |
|---|---|
| *Bedeutung wird über 4.120 von 48.900 Nachrichten durchsucht — zu 8% fertig* | Der Index wird noch aufgebaut. Was er noch nicht erreicht hat, ist über die Bedeutung noch nicht auffindbar — die Antwort wird also von allein besser. |
| *Das Such-Modell hat sich geändert …* | Jeder Vektor, der vor der Änderung gespeichert wurde, gehört zu einem anderen Modell und ist mit dem neuen nicht vergleichbar. Bis das Postfach neu indexiert ist, wird nichts nach Bedeutung durchsucht. |
| *Das Modell hat zu lange gebraucht …* / *der Modell-Host hat nicht geantwortet …* / *hat das Such-Modell nicht …* / *kein Modell-Host eingerichtet …* | Der Durchgang hat nie einen Vektor bekommen, und der Satz sagt, woran es lag. Alle vier drehen sich um den **Modell-Host**; die Suche selbst wurde nie danach gefragt. |
| *Die Suche nach Bedeutung hat hier zu lange gebraucht …* | Der Vektor war da, und die **Datenbank** hat es innerhalb ihrer fünf Sekunden nicht geschafft, ihn zu verrechnen. Am Modell-Host liegt es nicht — hier ist das Postfach größer oder die Maschine beschäftigter, als das Zeitbudget erlaubt. |
| *Die Suche nach Bedeutung konnte nicht abgeschlossen werden …* | Die Abfrage ist nicht in der Zeit gescheitert, sondern überhaupt — sie wird bei jeder Suche scheitern, bis jemand nachsieht. Der Grund steht im Server-Log, als Fehler, mit seinem SQLSTATE. |
| *… deshalb wurde nur nach Wörtern gesucht* (bei allen oben) | Woran es auch lag: deine Ergebnisse sind die der normalen Suche, vollständig und richtig. Es fehlt nur der zusätzliche Durchgang. |
| *hat nichts gefunden, was die Wörter nicht schon hatten* | Er lief, über einen fertigen Index, und hatte nichts hinzuzufügen. |

Der Unterschied zwischen der ersten und der letzten Zeile ist der, auf den es ankommt: „noch nicht“
und „da war nichts“ ergeben dieselbe Liste und bedeuten das Gegenteil voneinander. Solange die
Funktion aus ist, steht dort gar nichts — dann fehlt der normalen Suche ja auch nichts.

Diesen Index aufzubauen ist ein Durchlauf über das Postfach, den eine Administratorin startet —
siehe [Administration](admin.md).

Die Suche erfasst nur Mail, die synchronisiert wurde. plMail synchronisiert alles, was ein Konto
hält, und es gibt keine Einstellung, die das begrenzt — ein großes Postfach ist also erst einige
Läufe nach dem Hinzufügen vollständig durchsuchbar und nicht sofort; siehe
[Konten und Aliase](accounts.md).

## Mail bearbeiten

Die Knöpfe in der Zeile und die Werkzeugleiste tun dasselbe, die Werkzeugleiste über alles
Ausgewählte. Über einer Auswahl zeigt die Leiste **Archivieren**, **Löschen** und
**Verschieben nach**; Markieren, als gelesen oder ungelesen markieren, Zurückstellen, Label und
Spam stehen daneben unter **Mehr**. Neben der Auswahl aller Konversationen steht ein Menü mit **Alle**, **Keine**,
**Gelesene**, **Ungelesene** und **Markierte**.

Eine Auswahl gehört zur Liste, nicht zur Seite: Was du anhakst, bleibt angehakt, wenn du
weiterblätterst, und die Zahl neben den Aktionen zählt alles mit. In einer Liste, die länger als
eine Seite ist, bietet das Menü außerdem **Alle … in dieser Ansicht** an — das wählt jede
Unterhaltung darin aus. In Suchergebnissen ist das jede Unterhaltung, die die Wörter der Suche
gefunden haben; eine, die nur wegen ähnlicher Bedeutung dabei ist, bleibt außen vor. Der eigene
Posteingang eines einzelnen Kontos bietet es nicht an. Die Auswahl bleibt auch auf den anderen
Seiten bestehen, und **Label vergeben**, **Verschieben nach**, **Archivieren**, **Löschen**, als
gelesen oder ungelesen markieren und Zurückstellen laufen dann im Hintergrund über alles.
**Markieren** und **Anheften** wirken nur auf angehakte Unterhaltungen und sind solange
ausgegraut. **Keine** leert jede Seite, und in einer anderen Liste beginnst du wieder ohne Auswahl.

Um mehrere Konversationen am Stück auszuwählen, klickst du einen Avatar an, hältst dann Umschalt
gedrückt und klickst einen anderen: Beide und jede Konversation dazwischen auf der Seite sind
ausgewählt. Die Reihe beginnt immer bei dem Avatar, den du zuletzt ohne Umschalt angeklickt hast.
Ein weiterer Umschalt-Klick macht sie also länger oder kürzer, und was sie nicht mehr umfasst,
bekommt seinen vorherigen Zustand zurück. Ein erneuter Umschalt-Klick auf den Avatar, bei dem die
Reihe endet, entfernt alle Haken der Reihe, ein weiterer setzt sie wieder. Das geht in beide Richtungen und lässt,
was du auf anderen Seiten ausgewählt hast, wie es ist. Umschalt auf dem Rest der Zeile öffnet die
Mail wie bisher.

Markieren, **Archivieren**, **Löschen**, **Label vergeben**, **Als gelesen markieren** /
**Als ungelesen markieren** und **Zurückstellen** gelten für eine ganze Konversation oder für
eine einzelne Nachricht, und alle wandern zusätzlich nach außen zum Anbieter, statt nur zu
ändern, was du hier siehst. Archivieren ist als Entfernen des Posteingangs-Labels modelliert
und als sonst nichts — wo die Nachricht danach landet, ist Sache des Anbieters.

**Aktualisieren** in der Werkzeugleiste reiht für jedes deiner aktiven Konten eine
Synchronisierung ein und dreht sich, bis diese Aufträge abgearbeitet sind.

Auf dem Telefon ist dieselbe Synchronisierung ein Ziehen: Zieh die Liste vom oberen Rand nach
unten, über den Hinweis *Loslassen zum Synchronisieren* hinaus, und lass los. Der Synchronisieren-
Knopf oben auf dem Bildschirm dreht sich, solange er läuft, und der Hinweis dreht sich mit. Ohne
Berührung ist der Knopf der Ersatz: ein benannter Knopf für Tastatur und Bildschirmleser, und die
Meldung zur Synchronisierung sagt, wann ein Lauf beginnt und endet.

Auf dem Telefon lässt sich eine Zeile auch wischen. Zieh sie nach rechts, und geschieht, was die
Richtung rechts eingestellt hat; standardmäßig wird sie als gelesen markiert, oder als ungelesen,
wenn sie schon gelesen ist. Zieh sie nach links, und standardmäßig wird sie archiviert. Was jede Richtung
tut, stellst du unter **Einstellungen → Allgemein → Layout & Bedienung** ein (siehe unten). Über ein Drittel der Zeilenbreite wartet die Aktion hinter der Zeile, und Drücken führt
sie aus. Über zwei Drittel, oder ein schneller Wisch über das erste Drittel, geschieht sie beim
Loslassen. Ein Tippen irgendwo anders schließt eine offene Zeile, und dieses Tippen tut sonst nichts.
Gelesen / ungelesen und Archivieren gibt es nur bei normalen Mails: nie bei einem Entwurf und nie im
Archiv, im Papierkorb oder bei Spam. Löschen gibt es dort, wo der Löschen-Knopf der Zeile ist: nie im
Archiv, im Papierkorb oder bei Spam, aber auch bei einem Entwurf. Stern gibt es bei jeder Zeile, auch bei Entwürfen. Ohne Berührung erledigen das
Kontrollkästchen der Zeile (ihr Avatar) und die Leiste dieselbe Arbeit, **Archivieren** und **Mehr**
für eine Auswahl eingeschlossen.

Jede Richtung hat ihre eigene Einstellung unter **Einstellungen → Allgemein → Layout & Bedienung**, je eine
Auswahl für rechts und für links. Zur Wahl stehen Gelesen / ungelesen, Archivieren, Stern, Löschen und
Nichts. Beide Richtungen dürfen auf dasselbe gesetzt sein. Löschen verschiebt die Unterhaltung in den
Papierkorb, endgültig gelöscht wird dabei nichts, und seine Fläche ist auf beiden Seiten rot. Ein Stern
ist auf der Zeile ein Schalter: Ein zweiter Wisch nimmt ihn wieder weg, wie bei Gelesen / ungelesen;
Archivieren und Löschen bieten ihr **Rückgängig** an.

Auf dem Telefon öffnet auch ein längeres Drücken einer Zeile ihre Aktionen. Halte eine Zeile etwa eine
halbe Sekunde still, und von unten erscheint ein Aktionsblatt mit allem, was die Zeile anbietet:
auswählen, als gelesen oder ungelesen markieren, archivieren, markieren, verschieben (nur eine
Unterhaltung, nicht eine einzelne Nachricht), mit Labels versehen, auf später legen, als Spam markieren, löschen und, im Papierkorb oder im Spam, in den
Posteingang zurückholen und, wenn du unter **Einstellungen → Posteingang → Entsorgen → Knöpfe zum sofortigen
Löschen** eingeschaltet hast, endgültig löschen. Die Einträge sind die, die auch die eigenen Knöpfe der
Zeile anbieten, an denselben Stellen, und jeder tut, was sein Knopf tut. **Verschieben**, **Labels** und
**Später** öffnen ihre Auswahl über dem Blatt, wie in der Leiste. Das Blatt schließt sich bei einem
Tippen auf die abgedunkelte Seite, mit Escape oder nach einer Aktion; die Seite dahinter reagiert,
solange es offen ist, nicht. Eine Aktualisierung im Hintergrund lässt es in Ruhe, und eine Aktualisierung,
die die Zeile aus der Liste nimmt, schließt es. Wo der Browser vibrieren kann (Android Chrome), gibt es
beim Öffnen einen kurzen Impuls; iOS kennt für Webseiten keine Vibration, dort gibt es keinen. Bei
reduzierter Bewegung erscheint das Blatt ohne Gleiten. Ohne Berührung erledigen die Knöpfe der Zeile und
die Leiste dieselbe Arbeit.

### Tastenkürzel

Die einzelnen Tasten, die Gmail benutzt, funktionieren auch hier. Mit **?** bekommst du überall die
ganze Liste, ebenso über den Tastatur-Knopf über einer Mail-Liste; diese lohnt es sich zuerst zu
kennen:

| Taste | Wirkung |
|---|---|
| `j` / `k` | In einer Liste nach unten und nach oben. Ist eine Unterhaltung geöffnet: die nächste oder vorherige öffnen. |
| `↓` / `↑` | Ebenfalls in einer Liste nach unten und nach oben, aber nur, solange die Liste die Tastatur hat: Eine Zeile ist per Klick oder `Tab` hervorgehoben, oder sonst ist nichts geöffnet. In einer geöffneten Unterhaltung scrollen sie diese, wie überall sonst auch. |
| `o` oder `Enter` | Die hervorgehobene Unterhaltung öffnen. `u` führt zurück zur Liste. |
| `x` | Die hervorgehobene Unterhaltung auswählen. `*` dann `a` wählt die Seite aus, `*` dann `n` hebt die Auswahl auf. |
| `e` · `#` · `!` | Archivieren · löschen · als Spam markieren. |
| `s` · `Shift`+`i` · `Shift`+`u` | Markieren · als gelesen markieren · als ungelesen markieren. |
| `p` | Anheften oder lösen. |
| `t` | Zwischen Konversationen und einzelnen E-Mails wechseln. |
| `l` · `v` · `b` | Label vergeben · verschieben nach · zurückstellen. |
| `r` · `a` · `f` | Antworten · allen antworten · weiterleiten, in einer geöffneten Unterhaltung. |
| `c` · `/` | Neue Nachricht schreiben · suchen. |
| `g` dann `i` `s` `t` `d` `a` | Zum Posteingang, zu Markiert, Gesendet, den Entwürfen, zum Archiv. |
| `z` | Die letzte Aktion rückgängig machen, solange ihr Hinweis noch zu sehen ist. |

**Worauf eine Taste wirkt:** auf das, was ausgewählt ist; ist nichts ausgewählt, auf die geöffnete
Unterhaltung; ist keine geöffnet, auf die hervorgehobene Zeile. `e` mit drei angehakten
Unterhaltungen archiviert also diese drei, egal wo die Hervorhebung gerade steht.

Eine Taste tut genau das, was der Knopf tut, für den sie steht — samt dem Rückgängig danach —, und
nichts, wo es diesen Knopf nicht gibt: Im Papierkorb gibt es kein Archivieren, also bleibt `e` dort
stumm. Tasten werden in Ruhe gelassen, solange du irgendwo tippst, solange ein Dialog oder ein Menü
offen ist und immer dann, wenn Strg, Alt oder ⌘ gedrückt ist.

Sie sind für alle eingeschaltet. Unter **Einstellungen → Allgemein → Layout & Bedienung** schaltest du sie
für dich aus.

**Eigene Tasten wählen.** In derselben Karte listet **Tasten wählen** jede Aktion mit ihrer Taste.
Klick in ein Feld und drück die Taste, die du willst, oder zwei Tasten nacheinander für eine Folge
wie `g`, dann `i`. Die Rücktaste lässt eine Aktion ohne Taste. Eine Taste, die schon eine andere
Aktion hat, wird abgelehnt, mit einem Satz, der diese Aktion nennt; ebenso eine einzelne Taste, die
zugleich eine Folge beginnen würde, etwa `g` allein. **Standard nehmen** setzt eine Aktion zurück,
**Alle Tasten auf den Standard** alle. Die Liste unter **?** zeigt immer deine eigenen Tasten. Nur
`↓`/`↑`, `Enter` und `Escape` lassen sich nicht ändern. Deine Tasten gelten in jedem Browser, und eine
Konfigurationssicherung nimmt sie mit.

Die Tasten, die man mit Alt oder ⌘ hält, stehen in derselben Liste: die Tasten der Bereiche und
Arbeitsbereiche, **Einstellungen durchsuchen** (⌘K) und **Nachricht senden** (⌘ Enter beim
Schreiben). Halt die Zusatztaste und drück die Taste im Feld. Das Feld zeigt sie so, wie deine
Tastatur sie beschriftet — ⌥1 oder ⌘ Enter auf dem Mac, Alt 1 oder Strg Enter unter Windows und
Linux —, und eine mit ⌘ gewählte Taste geht auf dem anderen mit Strg, so gilt sie auf beiden.
Eine Taste mit Alt ist ihr Platz auf der Tastatur, nicht das Zeichen, das ⌥ auf dem Mac damit tippt.
Tasten, die dein Browser oder System für sich behält, etwa ⌘W, ⌘T, ⌘R und Tab, werden abgelehnt.
Diese Tasten gehen, ob die Einzeltasten-Kürzel an oder aus sind.

Zwei Aktionen haben keine Taste, bis du ihnen eine gibst: **Archivieren und die nächste öffnen** und
**Archivieren und die vorherige öffnen**. Sie archivieren die geöffnete Unterhaltung und öffnen die
darunter oder darüber, egal was unter **Einstellungen → Lesen & Schreiben → Lesen → Automatisch
weiter** für die Knöpfe eingestellt ist. Gib einer davon zum Beispiel `n`, dann bleibt `e` ein
einfaches Archivieren, das die Liste zeigt. Ist keine Unterhaltung offen, archivieren sie wie `e`.

### Als Spam markieren

Der Spam-Knopf steht neben **Löschen**: unter den Knöpfen einer Zeile, in der Werkzeugleiste
einer geöffneten Konversation und unter **Mehr** über einer Auswahl. Bei einer einzelnen
Konversation öffnet er ein kurzes Menü:

| Auswahl | Was sie tut |
|---|---|
| **In den Spam verschieben** | Verschiebt diese Konversation in den Spam-Ordner des Kontos, und sonst nichts |
| **Diesen Absender immer in den Spam** | Dasselbe, und legt einen Filter für die Adresse des Absenders an |
| **Diese ganze Domain immer in den Spam** | Dasselbe, und legt einen Filter für alles hinter dem `@` an |

Die ersten beiden wirken sofort. Der Domain-Filter fragt noch einmal nach, bevor er etwas tut,
weil er auch Adressen trifft, die dir nie geschrieben haben. Gehört die Domain einem
Mail-Anbieter — gmail.com, gmx.de, outlook.com und ähnliche —, steht diese Auswahl erst im Menü,
wenn du **Weitere Optionen** drückst, und fragt dann trotzdem nach: Ein Filter auf so eine Domain
schickt einen guten Teil jedes Adressbuchs in den Spam.

Der Absender ist, wer außer dir zuletzt in der Konversation geschrieben hat; deine eigenen
Antworten werden übersprungen. Eine Konversation, die nur deine eigene Mail enthält, bietet das
Verschieben an und keinen Filter.

Der Filter ist ein gewöhnlicher. Er steht unter **Einstellungen → Filter**, benannt nach dem,
worauf er passt, und lässt sich dort bearbeiten, abschalten oder löschen wie jeder andere — siehe
[Filter](filters.md). Er gilt für Mail, die ab jetzt ankommt, in jedem Konto; den Knopf noch
einmal beim selben Absender zu drücken, legt keinen zweiten an. **Rückgängig** in der Meldung
holt die Konversation zurück und nimmt einen Filter wieder weg, den derselbe Klick angelegt hat.

Über einer Auswahl verschiebt der Knopf alles Ausgewählte in den Spam und bietet keinen Filter
an: Eine Auswahl hat nicht den einen Absender. Für Mail, die schon im Spam oder im Papierkorb
liegt, wird der Knopf nicht gezeigt.

Eine geöffnete Konversation im Spam hat stattdessen einen Knopf **Kein Spam** in ihrer
Werkzeugleiste. Er verschiebt sie zurück in den Posteingang, wie **Verschieben nach → Posteingang**.

Mail in den Spam zu verschieben sagt plMail nichts über die nächste Nachricht. plMail hat keinen
eigenen Spamfilter, der lernt; ob dein Anbieter das Verschieben als Signal wertet, entscheidet
der Anbieter. Ein Filter ist der Weg, es hier dauerhaft zu machen.

### Spam endgültig löschen

Mail im Spam und im Papierkorb lässt sich endgültig löschen — das einzige Löschen in plMail, das
kein Verschieben ist. Es gibt kein Rückgängig, deshalb sind die Knöpfe dafür **aus, bis du sie
einschaltest**: **Einstellungen → Posteingang → Entsorgen**, **Knöpfe zum sofortigen Löschen**. Das ist
eine Entscheidung für dein eigenes Konto, und eine Konfigurationssicherung enthält sie.

Ist sie an, hat jede Zeile im Spam und im Papierkorb neben **In den Posteingang** einen Knopf
**Endgültig löschen** (die Flamme), und er fragt vorher nach. Sonst lässt sich nichts endgültig
löschen: Eine Konversation im Posteingang oder im Archiv muss erst einmal weggeworfen worden sein,
bevor das angeboten wird, denn es gibt kein Rückgängig, das einen Fehlklick auffängt. Bei einer
Konversation, von der nur ein Teil im Papierkorb liegt, löscht er diesen Teil, und der Rest der
Konversation bleibt, wo er ist.

Im **Spam** und im Papierkorb hat die Werkzeugleiste über einer Auswahl dasselbe **Endgültig
löschen** anstelle von **Löschen**. Im Spam ist eine Seite voll Spam so ein Klick und eine Frage
statt eines Umwegs über den Papierkorb und eines zweiten Löschens dort; im Papierkorb konnte ein
Löschen nur Mail wegwerfen, die schon weggeworfen war, und hätte die Zeilen aus der Liste genommen,
während die Mail liegen blieb. Die Frage nennt, um wie viele Konversationen es geht. Die
Mail wird auch vom Mailserver entfernt, nicht nur aus plMail, und lässt sich nicht zurückholen —
**In den Posteingang** ist der Ausweg davor.

Ist sie aus, behält der Spam sein gewöhnliches **Löschen**, das die Mail in den Papierkorb
verschiebt, und der Papierkorb hat über einer Auswahl gar kein **Löschen**: Mail, die schon im
Papierkorb liegt, lässt sich nicht noch einmal wegwerfen, und **In den Posteingang** ist der Weg
hinaus. Schaltest du sie wieder aus, verschwinden die Knöpfe sofort. Der Server lehnt eine Anfrage
zum endgültigen Löschen auch ab, solange sie aus ist; es entscheidet also deine Wahl, nicht nur,
was gezeichnet wird.

Um Spam oder den Papierkorb zu leeren, hake **Alle** an, nimm das angebotene **Alle N auswählen**
und drücke **Endgültig löschen**. Die Rückfrage nennt dann die gesamte Anzahl, nicht die Zeilen auf
der Seite. Ein Ordner wird im Hintergrund geleert, mit derselben Fortschrittsanzeige wie jede andere
Aktion über eine ganze Ansicht, und eine Unterhaltung, die vorher zurück in den Posteingang
verschoben wurde, bleibt unangetastet. Nur Spam und der Papierkorb lassen sich so leeren, eine Suche
oder ein Label nicht.

`#` drückt **Löschen**. Ist die Einstellung an, gibt es das über einer Auswahl im Spam und im
Papierkorb nicht, und `#` tut dort nichts; die Flamme mit ihrer Frage ist der einzige Weg, dort
eine Auswahl zu löschen. Ist sie aus, funktioniert `#` im Spam wie überall sonst und tut im
Papierkorb nichts, der kein **Löschen** hat.

## Wann Öffnen als gelesen markiert

Standardmäßig wird eine Konversation in dem Moment als gelesen markiert, in dem sie sich öffnet.
**Einstellungen → Lesen & Schreiben → Lesen → Als gelesen markieren** bietet zwei andere
Möglichkeiten, damit du ungelesene Mail durchgehen kannst, ohne über alles auf einmal zu entscheiden:

- **Nach einigen Sekunden** markiert sie erst, wenn sie so lange offen war — fünf, solange du nichts
  anderes einstellst, höchstens 300. Schließt du sie vorher oder öffnest die nächste, bleibt sie
  ungelesen, steht weiter in einer Liste **Nur ungelesene** und zählt weiter mit.
- **Nie** überlässt gelesen und ungelesen dir: den Schaltflächen, `Shift`+`i` und `Shift`+`u`,
  einem Wisch.

Schaltflächen und Tasten funktionieren gleich, egal was du wählst. Die Einstellung gilt für diese
Seite; die Android- und die iOS-App entscheiden selbst.

Archivieren lässt ungelesene Mail ungelesen; was du aus der Liste ablegst, ohne es zu öffnen, zählt
also neben **Archiv** weiter mit. **Beim Archivieren → Als gelesen markieren** auf derselben Karte
markiert sie dabei als gelesen: über die Schaltflächen, `e`, einen Wisch, das Ziehen auf Archiv,
**Alle auswählen** und **Senden & archivieren**. **Rückgängig** macht sie wieder ungelesen. Das
gilt auch für die Android- und die iOS-App. Filter, die archivieren, und Zurückstellen lassen sie, wie sie war, und es geht keine
[Lesebestätigung](#lesebestätigungen) hinaus, denn geöffnet hast du die Nachricht nicht.

## Die Nachricht neben der Liste

Wohin eine geöffnete Unterhaltung kommt, hängt von deinem Arbeitsbereich ab (siehe
[Arbeitsbereiche](workspaces.md)). Ist ein Bereich **Nachricht** darin, öffnet sie sich dort, neben
oder unter der Liste, sodass du eine Unterhaltung lesen und gleichzeitig den Rest des Postfachs sehen
kannst. Ohne ihn wechseln sich die Liste und die geöffnete Nachricht auf demselben Platz ab, und der
Zurück-Pfeil bringt dich zur Liste zurück — so, wie plMail immer funktioniert hat, und so, wie es ein
Telefon oder ein Fenster unter 1024 Pixeln Breite unabhängig vom Arbeitsbereich macht.

Mit einem Bereich Nachricht bleibt die Liste beim Öffnen stehen, wo sie ist. Die geöffnete Zeile ist
mit einem Farbton und einem Balken an der vorderen Kante markiert, und der Bereich Nachricht sagt
*Wähle eine Unterhaltung aus, um sie hier zu lesen*, bis du eine öffnest. Der Zurück-Pfeil schließt
die Nachricht und lässt die Liste, wie sie war.

Die geöffnete Nachricht bleibt auch stehen, während du dich in der Liste bewegst. Wählst du einen
anderen Ordner, wechselst du den Kategorie-Tab, blätterst um, sortierst oder suchst, ändert sich,
was die Liste zeigt, und die Konversation, die du gerade liest, bleibt, wo sie ist, sodass du nach
der nächsten suchen kannst, ohne diese zu verlieren. Solange die Liste einen Ordner zeigt, in dem die
Nachricht nicht liegt, ist keine Zeile markiert, und die Markierung kommt zurück, wenn du in ihren
Ordner zurückkehrst. Der Zurück-Pfeil schließt die Nachricht dann und lässt dich in dem Ordner, zu dem
du gewechselt hast. Bei einem Bereich nach dem anderen hat die Nachricht die Liste verdeckt, deshalb
schließt die Wahl eines Ordners sie und zeigt die neue Liste, wie es immer war.

Öffnest du eine Unterhaltung über ihre eigene Adresse — ein Lesezeichen, einen Link —, während ein
Bereich Nachricht im Arbeitsbereich ist, steht der Posteingang daneben, mit der Unterhaltung
markiert, wenn sie auf dieser Seite ist.

**Wenn eine Konversation die Liste verlässt.** Archivieren, Löschen, Verschieben nach,
Zurückstellen und Spam nehmen eine geöffnete Konversation aus der Liste, aus der du sie geöffnet
hast. Was der Bereich danach zeigt, entscheidest du unter **Einstellungen → Lesen & Schreiben →
Lesen → Automatisch weiter**: **Die Liste**, so wie plMail es immer gemacht hat und voreingestellt,
**Nächste**, die Konversation darunter in der Liste, oder **Vorherige**, die darüber. Darunter ist
die Richtung, in die `j` geht, und in einer Liste mit der neuesten Mail oben ist es die ältere.
Gibt es in dieser Richtung keine Konversation mehr, oder steht die, die du gelesen hast, nicht in
der Liste daneben (du hast sie über ihre Adresse geöffnet oder seitdem einen anderen Ordner
gewählt), kommt die Liste zurück. Als ungelesen markieren führt immer zur Liste: die Konversation
bleibt darin, und sie dort zu sehen ist meist der Sinn. Die Tasten, die diese Schaltflächen drücken
(`e`, `#`, `!`, `b`, `v`), folgen derselben Wahl. Die Schaltflächen an einer Zeile und die Leiste
über einer Auswahl öffnen nichts.

**Tasten und angehakte Zeilen.** Neben der Liste können eine Auswahl und eine geöffnete
Unterhaltung gleichzeitig zu sehen sein. Eine Taste gilt trotzdem zuerst der Auswahl: `e` mit zwei
angehakten Zeilen archiviert diese zwei und lässt die Unterhaltung offen, die du gerade liest.

## Von wem eine Mail kommt

Den Absendernamen kann jeder frei eintippen, also kann eine Mail mit **PayPal** von überall
kommen. Was der Absender nicht wählen kann, ist seine Adresse. In einer geöffneten Mail steht sie
deshalb so groß und so dunkel wie der Name und bricht um, statt am Ende abgeschnitten zu werden,
denn dort steht die Domain.

**Antworten gehen an …** erscheint unter dem Absender, wenn das Reply-To der Mail auf eine andere
Organisation zeigt als ihre Absenderadresse — die Adresse, an die deine Antwort tatsächlich ginge.
Das ist eine sachliche Zeile, keine Warnung: Newsletter und Ticketsysteme antworten ständig von
woanders, und eine Warnung bei gewöhnlicher Mail bringt dir bei, genau die eine zu übergehen, auf
die es ankommt. Hält plMail einen Namen tatsächlich für vorgetäuscht, sagt es das wie bisher in
einem Banner über der Nachricht.

Eine Einstellung gibt es nicht; das gilt für alle.

## Externe Bilder

Bilder, die eine Mail von den Servern des Absenders lädt, bleiben blockiert, bis du sie anforderst:
Ein Bild, das beim Öffnen geladen wird, verrät dem Absender, dass und wann du seine Mail gelesen
hast. Eine Zeile über der Mail bietet **Bilder anzeigen** an, nur für diese Mail; halte den Zeiger
darüber, um zu sehen, wie viele zurückgehalten wurden. Der Pfeil daneben öffnet ein Menü mit **Bilder
von … immer anzeigen**, das sich den Absender für dein Konto merkt. Eine Mail, deren Bilder du
angezeigt hast, zeigt sie beim nächsten Öffnen wieder, und der Knopf heißt dann **Bilder blockieren**;
auch das bleibt so, selbst bei einem Absender, den du immer anzeigst. Bei einem solchen Absender steht
im Menü **Bilder nicht mehr immer anzeigen**. Scrollst du nach unten, rückt der Knopf neben das Datum
der Mail. All das gilt nur für dich: In einem geteilten Postfach entscheiden die anderen Mitglieder
selbst. Mail, die du selbst gesendet hast, zeigt ihre Bilder ohne Nachfrage.

Manche Absender verwenden nie zweimal dieselbe Adresse: Stripes Belege kommen von
`invoice+statements+acct_…@stripe.com`, jedes Mal einer anderen. Für solche bietet das Menü auch
**Bilder von allen bei** der Domain des Absenders **immer anzeigen** an. Bei gmail.com, outlook.com
und den anderen Anbietern, bei denen jeder eine Adresse haben kann, fehlt das Angebot, denn alle bei
diesen Domains sind alle.

**Einstellungen → Lesen & Schreiben → Lesen** listet unter **Absender, deren Bilder immer angezeigt
werden** jeden Absender auf, dem du vertraut hast, jeden mit eigenem Entfernen-Knopf und **Alle
entfernen** darüber. Das Feld über der Liste trägt Einträge von Hand ein, auch mehrere auf einmal,
getrennt durch Kommas oder Leerzeichen. Die Liste ist hinter ihrer Anzahl eingeklappt, bis du sie
öffnest, und bleibt so, wie du sie verlässt. Ein Eintrag kann sein:

- eine Adresse, `news@example.com`;
- eine ganze Domain, `*@example.com` (oder einfach `example.com`), und zwar genau diese Domain,
  nicht ihre Subdomains;
- ein Muster, `invoice+*@stripe.com`, in dem jedes `*` vor dem `@` für beliebige Zeichen steht. Es
  vertraut Stripes Belegen, ohne allem anderen zu vertrauen, was Stripe schickt. Der Teil hinter
  dem `@` ist nie ein Muster.

Vertrauen mehrere Einträge einem Absender, entfernt **Bilder nicht mehr immer anzeigen** alle, damit
die Bilder wirklich wegbleiben; ist die ganze Domain des Absenders darunter, steht das dabei.

Angezeigte Bilder kommen immer über plMail, und nur über eine verschlüsselte Verbindung: Ein Bild,
das die Mail mit `http://` verlinkt, wird mit `https://` geholt. Der seltene Server, der so nicht
antwortet, hinterlässt ein leeres Feld.

**Einstellungen → Lesen & Schreiben → Lesen**, **Externe Bilder immer anzeigen**, schaltet die Nachfrage für
alle Absender ab. Es ist aus, bis du es einschaltest. Absender können dann sehen, dass du ihre Mail
geöffnet hast, aber nicht deine Adresse: Die Bilder holt plMail und reicht sie an dich weiter, nie
dein Browser. Die Absender, denen du einzeln vertraut hast, bleiben so oder so erhalten; schaltest
du es wieder aus, gilt genau die Liste, die du hattest. Eine Konfigurationssicherung enthält die
Einstellung.

Mail im **Spam** bleibt blockiert, egal was du wählst, auch von vertrauten Absendern: Eine als Spam
abgelegte Mail ist dein Anbieter, der bezweifelt, dass sie von dem kommt, der sie zu sein vorgibt.
**Bilder anzeigen** ist dort trotzdem da, um die Bilder einer Mail von Hand zu laden.

## Absenderbilder

Der Kreis neben jedem Absender zeigt ein Bild, wenn plMail eins hat, und sonst den Anfangsbuchstaben.
In der Reihenfolge, in der plMail sucht:

1. **Jemand auf diesem Server** zeigt das Bild, das er dem Konto gegeben hat, falls es eins hat (siehe
   [Bild](accounts.md#bild)), und sonst das Profilbild, das er sich selbst ausgesucht hat.
2. **Einer deiner Kontakte** zeigt das Foto auf seiner Karte, egal ob du es hier hinzugefügt hast
   oder ob es aus deinem CardDAV-, Google- oder Outlook-Adressbuch kam.
3. **Das Logo einer Firma** (BIMI), das ihre Domain für ihre Mails veröffentlicht. Nur an einer Mail,
   von der dein Mailserver gesagt hat, dass sie wirklich von dieser Domain kommt, damit ein
   gefälschter Absender es nie trägt, und nur für Domains, deren DMARC-Richtlinie Server anweist,
   Fälschungen abzulehnen. plMail prüft das Markenzertifikat nicht, das Gmail und Apple Mail
   verlangen, deshalb erscheinen hier manche Logos, die dort nicht erscheinen würden.
4. **Gravatar oder Libravatar**, das Bild, das jemand bei einem dieser Dienste ausgesucht hat. Eine
   Domain mit eigenem Libravatar-Server wird zuerst gefragt.
5. **Das Symbol der Website** des Absenders, das größte Symbol, das seine Seite angibt. Nie für
   Adressen bei Mailanbietern wie Gmail, deren Symbol nichts über die Person sagt.

Die ersten beiden liegen schon auf dem Server und werden immer gezeigt. Die anderen drei werden im
Internet nachgeschlagen, und nur, wenn die Administration das unter **Admin → Absenderbilder**
erlaubt. Dann hat **Einstellungen → Lesen & Schreiben → Lesen → Absenderbilder** für jedes einen
Schalter. Firmenlogos und Website-Symbole sind zu Beginn an, weil sie von der Domain des Absenders
kommen, die ohnehin weiß, dass sie dir geschrieben hat. Gravatar ist zu Beginn aus: Es würde einen
Hash jeder Adresse, von der du Mail bekommst, an eine Firma schicken, die weder du noch der Absender
ist.

Beim Lesen wird nichts geladen. Das Nachschlagen läuft im Hintergrund, einmal pro Absender für alle
auf dem Server, und ein gefundenes Bild ersetzt den Anfangsbuchstaben auf dem Bildschirm, sobald es
da ist. Was gefunden wurde, wird etwa einmal im Monat neu geprüft, und Absender, die ein halbes Jahr
nicht geschrieben haben, werden vergessen. Dein Browser spricht nie mit diesen Diensten; die Bilder
kommen von plMail.

Dein eigenes Bild kann auch den umgekehrten Weg gehen. Wenn die Administration Libravatar
ausliefert, hat **Einstellungen → Profil** einen Schalter **Mein Bild über Libravatar teilen**, aus,
bis du ihn einschaltest. Eingeschaltet zeigen Mailprogramme und Websites, die Libravatar nutzen, das
Bild, das du hier ausgesucht hast, neben deinen Adressen. Wer eine deiner Adressen kennt, kann es dann
abrufen.

Mail in **Spam** oder im **Papierkorb** löst nie ein Nachschlagen aus. Die Domain eines Spammers nach
ihrem Logo zu fragen, würde ihr verraten, dass die Adresse gelesen wird, genau wie ein externes Bild.

## Zurückstellen

Zurückstellen ist Archivieren mit Wecker. Die Konversation verlässt den Posteingang sofort —
auch beim Anbieter, nicht nur in plMails Sicht darauf —, bekommt das Label Zurückgestellt und
kommt zurück, wenn ihre Zeit um ist. Den Uhr-Knopf gibt es in jeder Zeile und in der Leiste einer
geöffneten Unterhaltung; über einer Auswahl steht er unter **Mehr**.

Das Menü bietet **Später heute**, **Morgen**, **Dieses Wochenende**, **Nächste Woche**, **Datum
und Uhrzeit wählen** und, bei bereits Zurückgestelltem, **Zurückholen**. Später heute ist 18:00
Uhr und wird nur angeboten, solange das noch bevorsteht; die anderen drei landen um 08:00 Uhr
am nächsten Tag, am kommenden Samstag und am kommenden Montag. Alle vier werden in deinem
Browser berechnet, denn der Server sieht für die Sitzung nie eine Zeitzone und würde „morgen
früh“ sonst dort auflösen, wo der Container sich vermutet.

`app:mail:wake-snoozed` läuft jede Minute und ist das, was Konversationen zurückbringt. Eine
geweckte Konversation wird als **ungelesen** markiert — das ist der Sinn der Funktion, denn
eine Konversation, die in dem Zustand wiederkommt, in dem du sie verlassen hast, hast du
bereits zu überscrollen gelernt. Der Lesestatus, den sie hatte, ist tatsächlich verloren.

Ist die [Konversationsansicht aus](#einzelne-e-mails-statt-konversationen), stellt Zurückstellen
diese eine E-Mail zurück: Sie verlässt den Posteingang mit ihrer eigenen Weckzeit, und der Rest ihrer
Konversation bleibt. In der Konversationsliste zurückstellen stellt jede E-Mail darin zurück.
**Zurückholen** nimmt alles zurück, was die E-Mail weggelegt hat; eine E-Mail, die zurückgestellt ist,
weil ihre ganze Konversation es ist, holt also die ganze Konversation zurück.

Eine geöffnete zurückgestellte Konversation sagt es unter ihrem Betreff: **Zurückgestellt bis**
und Tag und Uhrzeit, an denen sie wiederkommt, dazu **Ändern**, das das Zurückstellen-Menü öffnet,
und **Zurückholen**. Der Uhr-Knopf in ihrer Leiste ist gedrückt dargestellt. Eine einzeln
zurückgestellte E-Mail zeigt ihre eigene Weckzeit.

Die Zeile **Zurückgestellt** in der Seitenleiste erscheint mit dem ersten Zurückstellen und
verschwindet, wenn das letzte geweckt wird — in jedem offenen Tab und ohne Neuladen, ob das
Zurückstellen hier, in einem anderen Tab oder auf dem Handy geschah und ob es eine ganze
Konversation oder eine einzelne E-Mail ist.

Die Liste Zurückgestellt ist nach der letzten Nachricht der Konversation sortiert, wie jede
andere Liste auch, und nicht nach der Weckzeit.

## Anheften

Eine angeheftete Konversation bleibt oben in jeder Ordner- oder Labelliste, in der sie steht,
über einer dünnen Linie, egal wie die Liste sortiert ist. Du heftest sie mit der Reißzwecke
neben dem Stern in ihrer Zeile an, mit demselben Knopf in der Leiste einer geöffneten
Konversation, mit `p`, mit einer Wischgeste (wenn du unter **Einstellungen → Allgemein → Layout &
Bedienung** Anheften für eine wählst) oder über einer Auswahl unter **Mehr** mit **Anheften**.
Derselbe Klick löst sie wieder.

Beim Anheften rückt die Zeile sofort nach oben, und der Rest der Liste bleibt, wo er war, damit
du bei der Zeile weitermachen kannst, bei der du warst.

Ist die [Konversationsansicht aus](#einzelne-e-mails-statt-konversationen), gehört die Anheftung der
E-Mail: Nur diese E-Mail rückt nach oben. Jede Ansicht zeigt die Anheftungen der anderen. Eine
Konversation mit einer angehefteten E-Mail ist in der Konversationsliste angeheftet, und eine
angeheftete Konversation setzt ihre neueste empfangene E-Mail (nicht deine Antwort) oben in die
E-Mail-Liste. Lösen löst alles, was diese Zeile angeheftet hat: Eine Konversation zu lösen löst ihre
E-Mails, und eine E-Mail zu lösen, die wegen ihrer Konversation oben steht, löst die Konversation.

**Einstellungen → Posteingang → Nachrichtenliste → Angeheftete Konversationen** bietet drei
Einstellungen:

- **Erinnern ab**, 20, solange du es nicht änderst, über alle deine Konten gezählt. Darüber
  fragt dich das Anheften, ob du wirklich noch eine anheften willst, mit einem Link zu dieser
  Einstellung. Es verweigert nie. 0 schaltet die Erinnerung ab.
- **Anheften gilt**: für immer oder eine Zahl von Tagen. Eine abgelaufene Anheftung verlässt die
  Spitze von selbst. Eine Änderung gilt nur für neue Anheftungen.
- **Angeheftet lassen, wenn eine Konversation verschoben wird**, an, solange du es nicht
  ausschaltest. Archivieren zählt als Verschieben. In den Papierkorb oder in Spam verschieben
  löst die Anheftung immer, und Rückgängig stellt sie wieder her.

Eine Anheftung gehört plMail und wird nie auf den Mailserver geschrieben: IMAP, Gmail und Outlook
haben nichts, worin sie gespeichert werden könnte. Verschieben in einem anderen Mailprogramm löst
nie eine Anheftung. `app:mail:unpin-ended` räumt alle 15 Minuten abgelaufene Anheftungen ab, so
erfahren die Apps davon; die Listen im Web zeigen sie ab dem Moment nicht mehr oben, in dem sie
ablaufen.

## Anhänge

Anhänge erscheinen als Chips unter der Nachricht, bei Bildern mit einer Vorschau. Ein Klick
lädt sie herunter; nur Bilder werden je eingebettet ausgeliefert, damit per E-Mail geliefertes
HTML niemals auf plMails eigener Herkunft laufen kann.

**Eine Datei ist ein Anhang, außer die Nachricht zeigt sie an Ort und Stelle.** Ein Bild, das das
HTML der Nachricht über seine `cid:` einbettet, bleibt im Text; jeder andere Teil erscheint als Chip,
egal, wie das Mailprogramm des Absenders ihn markiert hat. Apple Mail markiert angehängte Dateien
als „inline“, und vor #753 wurden sie nirgends angezeigt.

**Ein PDF öffnet sich in einem Leser**, statt heruntergeladen zu werden — Seiten, Zoom, und der
Download-Knopf bleibt in der Werkzeugleiste. Gezeichnet wird das Dokument von plMails eigenem Code
in deinem Browser, nicht vom PDF-Plugin des Browsers; genau das hält die Regel oben aufrecht: die
Datei wird weiterhin als Anhang ausgeliefert, und nichts darin darf auf plMails Herkunft laufen.
Dafür wird nichts irgendwohin geschickt — gelesen wird auf deinem Rechner.

**Fenster füllen** in der Werkzeugleiste des Lesers lässt ihn das ganze Browserfenster einnehmen —
nicht den Bildschirm, deine Tabs und die Leiste des Browsers bleiben, wo sie sind. Die Titelzeile
des Dialogs verschwindet, und die Werkzeugleiste des Lesers, die den Dateinamen ohnehin zeigt, ist
der einzige Kopf, mit einem eigenen Schließen-Knopf. Ein zweiter Klick stellt es zurück. Der Leser
merkt sich die Wahl auf diesem Gerät. Auf dem Handy füllt der Leser den Bildschirm schon, und der
Knopf erscheint nicht.

**Ein PDF mit Passwort fragt danach.** Gehaltsabrechnungen und Kontoauszüge kommen oft verschlossen
an; der Leser zeigt dann ein Passwortfeld, wo die Seiten wären, und **Öffnen** zeichnet sie. Ein
falsches Passwort sagt das und fragt noch einmal; **Abbrechen** lässt das Dokument zu, der
Download-Knopf bleibt da. Das Passwort öffnet die Datei in deinem Browser und geht nirgendwohin —
es wird nicht an den Server geschickt. Solange der Leser offen ist, behält er es, damit du das
Dokument unterschreiben oder entsperren kannst, ohne es noch einmal einzugeben; schließt du den
Leser, ist es vergessen, und dasselbe PDF fragt beim nächsten Öffnen wieder. Ein PDF, das nur
Drucken oder Kopieren verbietet, öffnet sich ohne Frage.

**Entsperrt herunterladen** (das offene Schloss in der Werkzeugleiste) speichert dieselbe Datei
ohne ihren Schutz: kein Passwort zum Öffnen, und nichts, was sie verbietet. Der Knopf erscheint bei
jedem geschützten PDF, auch bei einem, das sich ohne Passwort öffnet, aber Drucken oder Kopieren
verbietet — plMail ignoriert solche Beschränkungen, du kannst also immer drucken, was man dir
geschickt hat. Die Kopie entsteht in deinem Browser.

### Ein PDF unterschreiben

**Unterschreiben** in der Werkzeugleiste des Lesers öffnet ein Feld zum Zeichnen. Zeichne deine
Unterschrift mit Maus, Trackpad oder Finger – am Griff oben am Feld ziehst du es größer, wenn ein
Strich auf dem Trackpad immer wieder darüber hinausläuft – und klick auf **Auf die Seite setzen**: Die Unterschrift
folgt dann dem Zeiger über die Seiten, und ein Klick setzt sie dort ab, mittig auf den Klick. Esc
legt sie zurück, ohne sie zu setzen, und Enter setzt sie in die Mitte der Seite, die du gerade
liest. Einmal gesetzt, lässt sie sich weiter verschieben, der Griff in der Ecke ändert die Größe,
und das × entfernt sie. Danach entweder **Mit unterschriebener Kopie antworten**, was eine Antwort
mit der fertigen Datei im Anhang öffnet, oder **Unterschriebene Kopie herunterladen**.

**Text** in derselben Werkzeugleiste setzt eine Zeile getippten Text auf dieselbe Weise — ein Datum
neben die Unterschrift, einen Ort, einen Namen in Druckbuchstaben. **Heutiges Datum** fügt das Datum
im Format der Sprache ein, in der plMail angezeigt wird. Text landet etwa in der Größe der Schrift
eines Formulars. Jedes Setzen kommt auf der Seite hinzu, statt zu ersetzen, was schon dort ist, also
können Unterschrift und Datum nebeneinander stehen, und die unterschriebene Kopie trägt alle. Wie die
Unterschrift wird der Text als Bild in die Seite gezeichnet: Er liest und druckt sich wie Text, lässt
sich in der unterschriebenen Kopie aber nicht markieren oder durchsuchen.

Zwei Dinge gehören klar gesagt.

**Das ist eine sichtbare Unterschrift.** Es ist ein Bild deines Namens auf der Seite — genau so, als
hättest du das Dokument ausgedruckt, unterschrieben und wieder eingescannt, und es ist genau so viel
wert wie das. Es ist *keine* digitale Signatur im kryptografischen Sinn: es gibt kein Zertifikat,
nichts wird irgendwo registriert, und es beweist nicht, dass das Dokument danach unverändert
geblieben ist. Wenn von dir eine *qualifizierte* elektronische Signatur verlangt wird, ist das hier
nicht die richtige.

**Zum Unterschreiben verlässt das Dokument deinen Browser nicht.** Gestempelt wird auf deinem
Rechner, und plMails Server sieht das Ergebnis nur, wenn du damit antwortest. Nichts geht an einen
Signaturdienst, weil es keinen gibt.

**Einmal speichern statt jedes Mal neu zeichnen.** Unter Einstellungen → Profil gibt es neben deinem
Bild ein Feld zum Zeichnen; zeichne deine Unterschrift dort, und der Leser bekommt einen Knopf
**Gespeicherte Unterschrift verwenden**, der sie setzt, ohne dass du sie neu zeichnen musst. Sie
wird als Bild gespeichert, gehört dir, wird nur an dich ausgeliefert, und du kannst sie an derselben
Stelle wieder entfernen. Was die Unterschrift *bedeutet*, ändert das nicht — es ist so oder so
dasselbe Bild eines Namens.

**Ein PDF mit Passwort lässt sich unterschreiben, sobald es offen ist.** Der Leser hat das
Passwort, das du eingegeben hast, schon und benutzt es. **Passwort auf der unterschriebenen Kopie
behalten**, neben den beiden Knöpfen, ist zu Beginn angehakt: Die Kopie, mit der du antwortest oder
die du herunterlädst, öffnet sich dann mit demselben Passwort, das der Absender selbst
ausgesucht hat und also kennt. Nimm den Haken weg, um stattdessen ein einfaches PDF zu schicken. So oder so ist in
der unterschriebenen Kopie nichts beschränkt. Ein PDF, das nur Drucken oder Kopieren verbietet,
wird wie jedes andere unterschrieben, und die unterschriebene Kopie ist ein einfaches PDF: Solche
Beschränkungen werden ignoriert. Bevor das Passwort eingegeben ist, geht Unterschreiben nicht — der
Leser bittet dich, das PDF zuerst zu öffnen.

**Speichern in** auf einem Anhang schiebt ihn hinaus in einen verbundenen Dienst — siehe
[Dateien und Integrationen](integrations.md). Das funktioniert auch für Gmail- und
Microsoft-Nachrichten, deren Anhang nie plMails Platte berührt hat; er wird beim ersten Zugriff
materialisiert.

### Dokumente, Tabellen, Präsentationen und Archive

**Word-, Excel-, OpenDocument-, RTF-, CSV- und Textdateien öffnen sich ebenfalls in einem
Betrachter**: `.docx`, `.xlsx`, `.odt`, `.ods`, `.rtf`, `.csv` und `.tsv`, dazu reiner Text jeder Art
— `.txt`, ein Protokoll, Markdown, JSON, eine Kalender- oder Kontaktdatei als Quelltext. Ein Dokument
erscheint als Seite, mit Überschriften, Fett und Kursiv, Farben, Listen, Tabellen, Links und
Bildern; eine Tabelle als Raster mit Spaltenbuchstaben und Zeilennummern, die Werte so, wie die
Tabelle sie zeigte — Daten als Daten, Beträge mit Währung, Prozente — und unten ein Reiter für jedes
Blatt. Eine Formel zeigt ihr Ergebnis, wie in der Tabelle selbst. **Fenster füllen** funktioniert wie
beim PDF, was bei einem breiten Blatt hilft.

Gelesen wird die Datei von plMail auf deinem Server, nicht in deinem Browser, und sie wird nirgends
sonst hingeschickt. In deinem Browser kommt eine Seite an, die plMail geschrieben hat, mit jedem
Wort der Datei als reinem Text — nichts in einem Dokument, kein Makro, kein Skript, kein Link, der
keine Web- oder Mailadresse ist, kann etwas tun. Schriften und Schriftgrößen werden nicht
übernommen: die Seite steht in plMails eigener Schrift und liest sich gleich, egal welche Schriften
der Absender hatte. Kopf- und Fußzeilen, Fußnoten, Kommentare, Diagramme und Bilder in Tabellen
fehlen.

**Was der Betrachter nicht zeigen kann, sagt er**, und der Download-Knopf bleibt da. So ist es bei
den alten Word- und Excel-Formaten (`.doc`, `.xls`), die Downloads bleiben, bei einer Datei, die
nicht ist, was ihr Name sagt, und bei einer über 32 MB. Ein langes Dokument zeigt seine ersten
5.000 Absätze, ein Blatt seine ersten 1.000 Zeilen und 100 Spalten, mit einer Zeile darüber, dass
es der Anfang ist; den Rest hat der Download.

**Präsentationen** (`.pptx`, `.odp`) öffnen sich als Text ihrer Folien, eine Karte je Folie: Titel,
Aufzählungspunkte, Textfelder, Tabellen und Bilder, darunter die Notizen. Gezeigt wird, was auf den
Folien steht, nicht wie sie aussehen — keine Layouts, Hintergründe oder Animationen. Ausgeblendete
Folien fehlen, die anderen behalten ihre Nummern. Diagramme und SmartArt werden nicht angezeigt.

**Ein Archiv zeigt, was drin ist** — `.zip`, `.rar`, `.tar`, `.tar.gz` und `.tgz`: seine Ordner und
Dateien als Baum, mit Größe und Datum jeder Datei, dazu wie viele Dateien es sind und wie viel sie
entpackt fassen. Entpackt wird dafür nichts — die Liste stammt aus dem Inhaltsverzeichnis oder den
Dateiköpfen des Archivs —, deshalb lässt sich auch ein Archiv mit Passwort auflisten, mit einem
Schloss an den geschützten Dateien. Nur ein RAR-Archiv mit „Dateinamen verschlüsseln“ zeigt nichts
außer dem Hinweis, dass es passwortgeschützt ist. Ein `.tar.gz` hat kein Inhaltsverzeichnis und muss
zum Auflisten entpackt werden; ein sehr großes wird bis zu einer Grenze gelistet und schreibt
„mindestens“ vor seine Summen. Den zusätzlichen Ordner `__MACOSX` und die `.DS_Store`-Dateien, die
ein Mac anlegt, blendet die Liste aus. Einzelne Dateien lassen sich aus der Liste nicht öffnen; dafür
lädst du das Archiv herunter. `.7z`-, `.tar.bz2`- und `.tar.xz`-Archive und das alte PowerPoint-Format
(`.ppt`) bleiben Downloads.

Ein Dateiname, der zu lang für seinen Chip ist, wird gekürzt; halte den Zeiger darüber, um ihn ganz
zu lesen. Ein Chip nutzt die Breite, die die Zeile hat, bevor er etwas kürzt.

## Verfassen

**Schreiben** öffnet ein Fenster, das unten rechts angedockt ist. Antwortest du aus einer
Konversation heraus, öffnet sich der Editor auf einem breiten Bildschirm stattdessen am Fuß der
Konversation; darunter fällt er auf das angedockte Fenster zurück. So oder so bietet das
Fenster formatierten Text, Kontakt-Vervollständigung in den Adressfeldern und eine
**From**-Auswahl, die jedes aktive Konto und jede Absendeadresse darauf auflistet. Eine Antwort
öffnet sich mit der Adresse, an die die Mail gerichtet war; siehe
[Konten und Aliase](accounts.md).

**Zieh an der linken oberen Ecke**, um das angedockte Fenster größer oder kleiner zu machen; ein
Doppelklick auf die Ecke stellt die Standardgröße wieder her. Die Größe bleibt **auf diesem Gerät** gespeichert, im Browser, sodass der
Laptop und der große Bildschirm daneben jeweils ihre eigene haben. Auf dem Handy füllt das Fenster
immer den ganzen Bildschirm.

Die Vervollständigung bietet ausschließlich **deine eigenen** gesammelten Kontakte an. Auf einer
Installation mit mehreren Personen sind die Korrespondenten der einen für die andere unsichtbar, und
eine Adresse, die zu einem anderen Konto gehört, lässt sich auf keinem Weg auf deinen Entwurf
setzen.

**Doppelklicke einen Empfänger**, um ihn zu korrigieren: Die Adresse kommt zurück ins Feld, Enter
setzt die korrigierte an die Stelle der alten. Verlässt du das Feld ohne Enter, kommt sie
unverändert zurück.

**Empfänger kopieren**: Wähle ihre Chips aus (ein Klick, Umschalt+Klick oder Strg+A in einem leeren
Feld) und drücke Strg+C. Sie landen als `Name <Adresse>; Adresse` in der Zwischenablage, was andere
Mailprogramme lesen. Strg+X tut dasselbe und entfernt sie, so wandert eine Liste mit Ausschneiden
und Einfügen von An nach Bcc.

**Zieh einen Empfänger** von An, Cc oder Bcc auf ein anderes dieser Felder, um ihn dorthin zu
verschieben; ein Kontakt behält seinen Namen. Mit Maus oder Stift: Auf einem Touchscreen schneidest
du die Adresse stattdessen aus und fügst sie ein.

Eine Liste von Adressen, die du in **An**, **Cc** oder **Bcc** einfügst, wird zu einem Empfänger
je Adresse, ob durch Semikolon, Komma, Zeilenumbruch oder Leerzeichen getrennt, mit oder ohne
Namen (`jo@jo.fr; Ann <ann@example.org>`, `jo@jo.fr jo2@jo.fr`). Ein Leerzeichen in einem Namen
trennt ihn nicht. Eine Adresse, die schon im Feld steht, kommt nicht doppelt
hinzu, und was keine Adresse ist, bleibt mit einem Hinweis im Feld stehen, damit du es korrigieren
kannst.

**Mail nur an Bcc** — An und Cc leer, alle in Bcc — geht mit `To: undisclosed-recipients:;` hinaus,
so wie andere Mailprogramme sie senden: Die Empfänger sehen, dass die Liste verborgen ist, statt
eines leeren An, und Spamfilter, die ein fehlendes To gegen eine Mail zählen, haben nichts zu
zählen. Deine eigene Adresse musst du dafür nicht in An setzen.

**Dateien anhängen** nimmt Dateien von deinem Rechner, bis zu **150 MB je Datei**; wie groß die
ganze Nachricht sein darf, sagt das sendende Konto (siehe unten). **Aus
einem Dienst anhängen** öffnet die Dateiauswahl für jeden verbundenen Dienst, aus dem plMail
herunterladen kann.

Dateien, die du von deinem Rechner auf das Schreibfenster ziehst, werden genauso angehängt. Ein Bild,
das du auf dem Text ablegst, kommt in den Text; überall sonst im Fenster wird es angehängt.

Entwürfe speichern sich zwei Sekunden nach dem letzten Tastendruck selbst, und ein Entwurf
entsteht, sobald es mindestens fünf Zeichen Text **oder** einen Betreff gibt — ein allein
getippter Betreff ist es wert, behalten zu werden. Das Fenster zu schließen, es herauszulösen oder
eine Datei anzuhängen erzwingt jeweils vorher ein Speichern. Unterhalb dieser Schwelle fragt das
Verlassen der Seite nach, statt das Getippte zu verlieren. Der Papierkorbknopf im Schreibfenster
löscht den Entwurf tatsächlich, statt das Fenster darüber zuzuklappen.

Löschst du einen Entwurf, der hier offen ist, an anderer Stelle, in einem anderen Browser oder am
Telefon, schließt sich auch das Fenster hier, mit einem Hinweis. Steht darin noch nicht gespeicherter
Text, bleibt es offen und der Text wird als neuer Entwurf gespeichert; Dateien, die am alten Entwurf
hingen, sind mit ihm weg.

**Senden** fragt vorher im Fenster nach, wenn die Nachricht keinen Betreff, keinen Text oder einen
offenen Vorlagen-Platzhalter hat, oder wenn sie **einen Anhang erwähnt, der fehlt**: „Anbei“,
„Anhang“, „attached“, „ci-joint“, „附件“ und Verwandte im Betreff oder in dem, was du geschrieben
hast, ohne angehängte Datei. Das zitierte Original wird nicht gelesen, eine Antwort auf eine Mail
mit Anhang fragt also nicht. Alle Gründe kommen als eine Frage, und **Trotzdem senden** sendet.

Auf dem Telefon bricht die Werkzeugleiste um, statt aus dem Bild zu scrollen, und die Sendepille
wandert hinauf in die Kopfzeile des Fensters, dorthin, wo früher der Knopf saß.

### Wie groß eine Nachricht sein darf

Wie viel eine Nachricht tragen darf, bestimmt das Konto, von dem sie gesendet wird, nicht eine Zahl
von plMail. plMail fragt jedes Konto einmal pro Woche im Hintergrund und merkt sich die Antwort:

| Konto | Woher die Grenze kommt |
|---|---|
| Dein eigener Mailserver (IMAP oder POP3 mit SMTP) | das `SIZE`, das sein SMTP-Server ankündigt, gelesen vor der Anmeldung |
| Gmail | das `SIZE`, das Gmails SMTP-Server ankündigt, etwa 35 MB |
| Outlook, über **Über SMTP senden** | das `SIZE`, das Outlooks SMTP-Server ankündigt |
| Outlook, über Microsoft Graph (die Vorgabe) | **4 MB**, Microsofts Grenze für eine auf diesem Weg gesendete Nachricht |
| JMAP | der größte Upload, den der Server annimmt (`maxSizeUpload`) |

Die Grenze zählt die Nachricht so, wie sie hinausgeht. Anhänge reisen kodiert, das macht eine Datei
etwa ein Drittel größer, 25 MB an Dateien sind also eine Nachricht von etwa 34 MB.

**Kommt eine Nachricht in die Nähe, sagt das Fenster es**: unter dem Text, „Etwa 30 von 35 MB“.
Über der Grenze sagt die Zeile, um wie viel, und **Senden** lehnt mit denselben Worten ab, statt
etwas zu senden, das der Server zurückweisen würde. Bei Outlook über Graph verweist sie außerdem auf
**Über SMTP senden** unter **Einstellungen → Konten**, das weit größere Mails annimmt.

Ein Server, der keine Zahl nennt oder nicht erreichbar ist, hält dich an keine: Die Nachricht wird
gesendet, und lehnt der Server sie doch ab, steht in der Unterhaltung **Nicht gesendet: zu groß für
dieses Konto**. Ein Server kann eine Person auch an weniger halten, als er für alle ankündigt; auch
das zeigt sich erst, wenn er ablehnt.

Eine einzelne Datei darf bis zu **150 MB** groß sein — das Größte, was Exchange Online nimmt —, damit
keine Datei, die ein Konto senden könnte, schon vor dem Hochladen abgelehnt wird.

### Antworten und Allen antworten

**Antworten** geht an den Absender, oder an die **Reply-To**-Adresse, wenn die Mail eine nennt.
**Allen antworten** geht an dieselbe Person und setzt alle anderen, an die die Mail ging, in **An**
und **Cc**, in **Cc**. Deine eigenen Adressen bleiben draußen: deine Aliasse und die Adresse, unter
der die Mail dich erreicht hat.

**Allen antworten gibt es nur, wo es jemanden hinzufügt.** Bei einer Mail nur an dich, oder an dich
zweimal unter zwei deiner eigenen Adressen, würde es dieselbe Antwort bauen wie **Antworten**, also
steht es nicht da. Wo es angeboten wird, öffnet eine Antwort in der Unterhaltung mit ausgeklappten
Adressfeldern, damit du siehst, wer in Kopie steht, bevor du sendest.

Welche der beiden zuerst kommt, wählst du unter **Einstellungen → Lesen & Schreiben → Verfassen →
Standardantwort**: **Antworten**, der Standard, oder **Allen antworten**. Das ändert die Reihenfolge,
am Ende der Unterhaltung und im **⋮**-Menü einer Nachricht; die andere Antwort steht immer daneben.
Die Tasten bleiben, was sie sagen: `r` antwortet, `a` antwortet allen.

### Text einfügen

Beim Einfügen bleibt, was du kopiert hast, und die Seite, von der es kommt, bleibt draußen. Fett,
kursiv, unterstrichen, durchgestrichen, hoch- und tiefgestellt, Textfarbe, Hervorhebung, Schriftart
und -größe kommen mit, ob die Quelle sie mit Tags, mit Inline-Styles oder mit einem eigenen
Stylesheet auszeichnet (Google Docs, Word, Pages und TextEdit machen es jeweils anders). Das Layout
der Quelle kommt nicht mit: Abstände, Zeilenabstand, Breiten, ihr Stylesheet und ihre Klassennamen,
und schlicht schwarzer Text oder ein weißer Hintergrund, die auf einem dunklen Bildschirm schwarz
blieben. Zeilen, die in der Quelle direkt untereinander standen, tun das auch hier, und eine leere
Zeile bleibt eine leere Zeile.

Manche Apps legen zusätzlich ein Bild des Kopierten in die Zwischenablage. Ist Text da, wird der Text
eingefügt; das Bild nur dann, wenn sonst nichts da ist, etwa bei einem Bildschirmfoto, und es landet
dann wie jedes andere Bild in der Nachricht.

**Als reinen Text einfügen** in der Formatierungsleiste fügt nur die Wörter ein, Zeile für Zeile, in
der Formatierung an der Cursorposition. Auf einer Tastatur macht Strg+Umschalt+V (⌘⇧V auf dem Mac)
dasselbe.

### Selbst etwas zitieren

**Als Zitat absetzen** in der Formatierungsleiste setzt die gewählten Zeilen mit einem Balken links
ab: fremde Worte oder einen Text, den du weitergibst. Ohne Auswahl gilt es für die Zeile, in der der
Cursor steht. Ein zweiter Klick im Zitat nimmt den Balken weg, und Enter in einer leeren letzten
Zeile führt darunter weiter. Auf einer Tastatur ist es Strg+Umschalt+9 (⌘⇧9 auf dem Mac). In der
Nur-Text-Fassung der Mail beginnen diese Zeilen mit `>`.

### Emoji

Der Smiley öffnet den vollständigen Unicode-Satz, mit Kategorien, Suche, Hauttönen und den zuletzt
verwendeten. Eine Auswahl fügt das Zeichen dort ein, wo der Cursor stand.

Eingefügt wird **ausschließlich** bei einer Auswahl. Tippst du `:)` oder `:smile:`, bleiben `:)`
und `:smile:` Zeichen für Zeichen in der Nachricht stehen — plMail schreibt Getipptes nicht in
Bildchen um.

Die Suche läuft in der Sprache des Fensters, denn die Emoji-Daten werden je Sprache mitgeliefert
statt nachgeladen. Sowohl diese Daten als auch die Schrift für die farbigen Emoji liefert plMail
selbst aus; zur Laufzeit wird nichts von einem CDN geholt, sodass die Auswahl auch auf einer
Installation ganz ohne Weg nach draußen funktioniert.

### Bilder in der Nachricht

Der Bildknopf, ein Einfügen aus der Zwischenablage und ein Ziehen-und-Ablegen auf den Editor tun
alle dasselbe: Das Bild kommt **in den Text**, an die Stelle, an der du es abgelegt hast, und nicht
als Anhang daneben. Dieselbe Obergrenze von 150 MB wie bei einem Anhang, und nur Bilder — alles
andere wird mit einer Begründung in der Statuszeile abgelehnt.

Eingebettete Bilder reisen als `cid:`-Teile der Nachricht, was jedes Mailprogramm auflösen kann;
die Empfängerin sieht also das Bild und keinen kaputten Verweis zurück auf plMail. Sie sind keine
Anhänge und werden auch nicht als solche gezählt: Eine Nachricht, deren einziges Bild du in den
Text gesetzt hast, trägt keine Büroklammer.

### Bilder kleiner senden

Fotos vom Handy sind jeweils mehrere Megabyte groß, und schon ein paar davon machen eine Nachricht
größer, als die meisten sie verschicken wollten. Sobald der Entwurf ein Bild enthält, angehängt oder
im Text, erscheint über den Anhängen die Zeile **Bildgröße**: **Original**, **Groß** (2048 Pixel an
der längsten Seite), **Mittel** (1280) und **Klein** (800), daneben die Größe der ganzen Nachricht.

Sie steht zu Beginn auf Original, es wird also nichts kleiner, solange du keine Größe wählst. Die
gewählte Größe gilt für jedes Bild im Entwurf und auch für Bilder, die du danach hinzufügst. Dateien,
die keine Bilder sind, bleiben, wie sie sind, ebenso ein Bild, das schon kleiner ist als die gewählte
Größe, ein GIF, ein SVG oder ein HEIC-Foto. Du kannst die Größe ändern oder zu Original zurück, bis du
sendest: plMail behält jedes Bild so, wie du es hochgeladen hast, und verkleinert jedes Mal von dort
aus.

Das Verkleinern erledigt dein Browser, auch in einem verschlüsselten Entwurf. Er dreht ein Handyfoto
zuerst richtig herum, und die kleinere Kopie behält keine Metadaten des Fotos, sein GPS-Standort geht
also nicht mit hinaus. Original sendet die Datei genau so, wie du sie hochgeladen hast.

Sobald etwas kleiner ist, zeigt die Zeile, um wie viel: die Größe der Nachricht vorher und nachher,
zum Beispiel „14,5 MB → 1,7 MB“.

**Anpassen** (der Knopf mit den Reglern neben den Größen) stellt Größe und Qualität getrennt ein.
**Längste Seite** reicht von 640 bis 4096 Pixel, oder **Jedes Foto in seiner Größe lassen**
komprimiert die Fotos, ohne sie zu verkleinern. **Qualität** reicht von 40 bis 100 %, darunter
steht, wie das aussieht. Die festen Größen verwenden 85 %. Während du die Regler bewegst, schätzt
das Feld, was die Fotos ergeben; die genauen Größen siehst du nach **Auf alle Bilder anwenden**.
Werte, die einer festen Größe entsprechen, wählen diese; alles andere erscheint als eigene Wahl
**Eigene** in der Zeile, die Werte daneben („1600 px · 70 %“), und gilt genauso für Bilder, die du
später hinzufügst. Die Qualität gilt für JPEG und WebP; PNG-Bilder sind verlustfrei und werden nur
mit ihrer Pixelgröße kleiner.

### Bilder verkleinern, zuschneiden und drehen

Klicke ein Bild an, das du in den Text gesetzt hast, um es auszuwählen. Es bekommt einen Rahmen mit
vier Griffen und darunter eine Leiste:

- Ziehst du an einem Eckgriff, stellst du ein, wie breit das Bild angezeigt wird, und es behält
  seine Form. Mehr tut das nicht: Das Bild behält seine Pixel.
- **Klein**, **Mittel** und **Groß** legen fest, mit wie vielen Pixeln dieses eine Bild
  hinausgeht – 800, 1280 oder 2048 an der längsten Seite, wie dieselben Stufen in der Zeile
  **Bildgröße** –, und **Originalgröße** schickt es so, wie du es hochgeladen hast. Sie ändern die
  Datei, nicht wie groß das Bild angezeigt wird. Ein Bild ohne eigene Größe geht mit der Größe aus
  der Zeile hinaus; wählst du danach eine Größe in der Zeile, gilt sie wieder für alle Bilder.
- Die beiden Pfeile drehen das Bild um eine Vierteldrehung nach links oder rechts.
- **Zuschneiden** öffnet das ganze Bild in einem eigenen Fenster. Zieh den Rahmen oder seine Ecken
  über den Teil, den du behalten willst, und drück **Zuschneiden**. **Ganzes Bild** nimmt den
  Zuschnitt wieder zurück.

Die Empfängerin sieht das Bild in der Breite, die du gewählt hast, und bekommt nur, was du behalten
hast: Ein zugeschnittenes oder gedrehtes Bild ist ein neues Bild und nicht das alte mit einem
versteckten Teil. Die Breite legt nur fest, wie groß das Bild angezeigt wird; wie viele Pixel
hinausgehen, bestimmt die eigene Größe des Bildes, sonst die Zeile **Bildgröße**. plMail behält das
Bild so, wie du es hochgeladen hast, bis du sendest, und macht jede Änderung von dort aus. Ein
Zuschnitt lässt sich also wieder erweitern, und ein auf Klein gestelltes Bild wird ohne
Schärfeverlust wieder zur Originalgröße. Strg+Z (⌘Z auf dem Mac) nimmt eine Änderung zurück wie
jede andere.

Mit Escape oder einem Klick irgendwo anders lässt du das Bild wieder los. Bilder in einer zitierten
Nachricht und in deiner Signatur bearbeitest du hier nicht, ebenso wenig GIF-, SVG- und HEIC-Bilder.

### Links

Der Linkknopf öffnet ein kleines Feld für die **URL** und eines für den **Text**, wobei der Text
mit dem gefüllt ist, was du markiert hattest. Ein bloßes `example.com` wird verstanden und als
`https://` gespeichert — es ist kein Pfad innerhalb von plMail. Verlinken lassen sich nur Web-,
Mail- und Telefonadressen; alles andere wird gleich dort abgelehnt, statt beim Speichern
stillschweigend zu verschwinden.

Klickst du einen Link an, der schon im Editor steht, zeigt dasselbe Feld sein anderes Gesicht: die
Adresse sowie **Öffnen**, **Ändern** und **Entfernen**. Es schließt sich mit Escape, bei einem
Klick daneben und sobald der Cursor den Link verlässt.

### E-Mail-Links

Ein `mailto:`-Link öffnet das Verfassen-Fenster von plMail, mit allem, was der Link mitbringt: die
Empfänger in **An**, **Cc** und **Bcc**, den **Betreff** und den **Text** über deiner Signatur.
Gespeichert wird erst, wenn du tippst, wie bei jeder neuen Nachricht, also hinterlässt ein
versehentlich geöffneter Link keinen Entwurf. Will ein Link etwas anderes festlegen, etwa den
Absender oder die Unterhaltung, auf die er antwortet, wird er ohne das geöffnet.

- **In einer Mail, die du liest**, öffnet ein Klick auf einen `mailto:`-Link das Fenster unten
  rechts statt des Mailprogramms deines Rechners. Strg- oder ⌘-Klick oder das Menü des Links tun
  weiterhin, was der Browser tut.
- **Auf anderen Websites** landen Links bei plMail, sobald dieser Browser sie dorthin schicken soll:
  **Einstellungen → Lesen & Schreiben → Verfassen → E-Mail-Links → plMail verwenden**. Der Browser fragt an
  der Adresszeile nach; **Zulassen** macht plMail dort auch gleich zum Standard, und plMail erfährt
  nicht, ob du zugestimmt hast. Jeder Browser und jedes Gerät wird für sich eingestellt, und ändern
  oder rückgängig machen kannst du es in den Einstellungen des Browsers (in Chrome unter
  `chrome://settings/handlers`, in Firefox unter **Einstellungen → Anwendungen → mailto**). Jeder
  Link öffnet plMail in einem neuen Tab: Eine Website kann keinen schon offenen Tab nach vorne holen,
  auch keinen angepinnten.
- **Als App installiert** bietet sich plMail in Chrome oder Edge ohne diesen Knopf für E-Mail-Links
  an. Ein Link öffnet sich dann im plMail-Fenster, das schon offen ist, unten rechts, statt in einem
  neuen Fenster. Links aus anderen Programmen erreichen die App erst, wenn sie das
  Standard-Mailprogramm des Systems ist, und darum bitten kann eine Web-App das System nicht; in der
  App zeigt **E-Mail-Links** statt des Knopfs die Schritte für dein System (auf dem Mac: Mail →
  **Einstellungen → Allgemein → Standard-E-Mail-Programm** → plMail; unter Windows:
  **Einstellungen → Apps → Standard-Apps** → MAILTO → plMail).
- **Die Apps für Android und iOS** nehmen E-Mail-Links an wie jede Mail-App; siehe
  [Clients](clients.md).

Bist du abgemeldet, führt der Link über die Anmeldung, und das Fenster öffnet sich danach.

### Signatur

Signaturen wohnen unter **Einstellungen → Signaturen**. Jedes Konto hat eine, und jede seiner
Absendeadressen kann sie überschreiben. Drei Zustände sind wichtig, und sie sind nicht dasselbe:

| Zustand | Womit diese Adresse unterschreibt |
|---|---|
| **Erbt** | Mit der Signatur des Kontos. Das tut eine Adresse, solange du nichts anderes sagst. |
| **Eigene** | Mit dem, was du für diese Adresse geschrieben hast, statt mit der des Kontos. |
| **Bewusst ohne** | Mit einer eigenen Signatur, die leer gelassen wurde. Die Adresse unterschreibt mit nichts, obwohl das Konto eine Signatur hat. |

Die letzten beiden sind beide „eine eigene Signatur“; der Unterschied ist, ob sie leer ist. Genau
deshalb wird ein leeres Feld nicht als „erben“ gelesen — eine private Adresse, die ohne Signatur
sendet, auf einem dienstlichen Postfach, das mit einem Block unterschreibt, ist der ganze Grund für
diese Einstellung.

**Eine andere Signatur für Antworten.** Unter der Signatur des Kontos hat **Signatur für Antworten**
dieselben drei Zustände: Antworten unterschreiben wie neue Mails, bis du **Eine andere verwenden**
wählst; das öffnet einen Editor mit einer Kopie der Kontosignatur zum Kürzen. Bleibt er leer,
unterschreiben Antworten mit nichts. **Wie neue Mails unterschreiben** führt zurück. Sie tritt in
Antworten an die Stelle der Kontosignatur, sodass eine Adresse mit eigener Signatur auch in Antworten
bei ihrer bleibt. Wechselst du in einer Antwort den **Absender**, kommt die Antwortsignatur der neuen
Adresse hinein, und **Signatur einfügen** fügt sie ein.

**Die Signatur deiner Organisation.** Sind die Team-Funktionen an, kann die Administration eine
Signaturvorlage für alle oder für eine Gruppe festlegen, in der du bist, ausgefüllt mit deinem
Namen, der Absendeadresse und Position und Telefonnummer aus **Einstellungen → Profil**. Wo du keine
eigene Signatur gesetzt hast, unterschreibst du mit ihr. Ist die Richtlinie **Signatur bearbeiten**
für dich aus, unterschreibst du immer mit ihr, und das Schreibfenster zeigt **Signatur von der
Administration festgelegt**. Siehe [Admin](admin.md#vorlagen--signaturen).

Im Schreibfenster wird die Signatur für dich eingesetzt, oberhalb des zitierten Textes, bei einer
neuen Nachricht ebenso wie bei einer Antwort, mit einem leeren Absatz davor — damit der Cursor im
Schreibraum steht und nicht mitten im Gruß. Eine **Weiterleitung** bleibt bewusst ohne Signatur —
ihr Inhalt ist die Mail, die du weitergibst, und der Cursor startet in der **An**-Zeile, denn ohne
Empfängerin geht eine Weiterleitung nirgendwohin; **Signatur einfügen** holt den Block, wenn du ihn
willst. Dieser Knopf ersetzt den Block an Ort und Stelle, statt einen zweiten anzuhängen, und
dasselbe tut ein Wechsel des Kontos in der **From**-Auswahl: Der Signaturblock wird getauscht, ein
bereits getippter Absatz überlebt den Wechsel.

**Eine Signatur, die du schon als HTML hast** — aus einem Generator, einem Markenhandbuch, einem
anderen Mailprogramm — kommt über die **HTML**-Ansicht des Editors hinein. **Darstellung** und
**HTML** über dem Feld wechseln zwischen beiden: HTML ist die Signatur als Quelltext, zum Einfügen
oder Bearbeiten; Darstellung ist die Signatur so, wie sie gespeichert wird. Der Wechsel zur
Darstellung ist nicht der Browser, der zeichnet, was du eingefügt hast. Der Quelltext geht an den
Server, durch dieselbe Bereinigung, durch die jede Signatur gespeichert wird, und was zurückkommt,
ist das, was du siehst — die Darstellung kann also nicht besser aussehen als das, was Empfänger
bekommen. Eine Zeile unter dem Editor nennt alles, was entfernt wurde: typischerweise einen
`<style>`-Block und die `class`-Attribute, die darauf verwiesen, denn die meisten Mailprogramme
ignorieren beides. Schreib die Gestaltung an die Elemente selbst (`style="…"`), das bleibt
erhalten. Speichern aus beiden Ansichten legt dasselbe ab.

**Ein eigenes Bild** — ein Logo, ein Foto — kommt über die Bild-Schaltfläche in der Leiste des
Editors hinein, durch Ziehen auf den Editor oder durch Einfügen. PNG, JPEG, GIF und WebP gehen. Es
ist anfangs 240 px breit (schmaler, wenn es kleiner ist). Klick es an, dann hast du dieselben
Werkzeuge wie im Verfassen-Fenster
([Bilder verkleinern, zuschneiden und drehen](#bilder-verkleinern-zuschneiden-und-drehen)): zieh an
einer Ecke, um es größer oder kleiner zu machen, dreh es um eine Vierteldrehung in jede Richtung
oder **Zuschneiden**. Eines ist anders als im Verfassen-Fenster: Es gibt keine Schaltflächen
**Klein … Originalgröße**, denn in einer Signatur richtet sich die Datei nach der Breite, die du dem
Bild gibst. Gespeichert wird es in doppelter Breite, für scharfe Bildschirme, und nie größer, als es
kam. Eine Signatur geht mit jeder Mail hinaus, also wiegt ein Logo, das du klein machst, auch wenig.
Jede Änderung geht vom Bild aus, wie du es eingefügt hast, also lässt sich ein Zuschnitt bis zum
Speichern wieder erweitern; nach dem Speichern ist das gespeicherte Bild der Ausgangspunkt. Ein GIF
kommt unverändert hinein und lässt sich nicht bearbeiten.

Ein Bild wird unter 256 KB gehalten, erst mit geringerer Qualität und dann kleiner, wenn es sein
muss, und alle Bilder einer Signatur zusammen unter 768 KB. Eines, das sich nicht darunter bringen
lässt, wird nicht eingefügt, und eine Meldung sagt das.

**Bilder in einer Signatur werden in der Signatur gespeichert.** Ein Bild, auf das per Adresse
verwiesen wird (`<img src="https://…">`), wird geholt, wenn du darstellst oder speicherst, und in
der Signatur selbst abgelegt. Es reist dann mit jeder Mail als eingebettetes Bild mit — die
Empfängerin sieht dein Logo, ohne externe Inhalte laden zu müssen, und es funktioniert auch dann
noch, wenn die Webadresse verschwindet. Ein Bild bleibt stattdessen ein bloßer Verweis, wenn es
sich nicht über https holen lässt, kein PNG, JPEG, GIF oder WebP ist oder größer als 256 KB ist
(768 KB für eine Signatur insgesamt); die Zeile unter dem Editor zählt diese, und im Editor
erscheinen sie nicht, weil er keine Bilder von anderswo lädt.

Schreibst du direkt in der Konversation, bekommst du eine **verkürzte Kopfzeile**: das
**An**-Feld selbst, tippbar, und dahinter — hinter dem Pfeil daneben — eingeklappt Absender, Cc,
Bcc und Betreff. Bei einer Antwort änderst du die Empfängerin selten, bei einer Weiterleitung
immer, und genau sie fehlt einer Weiterleitung ja noch. Also steht dort das Feld und nicht eine
Zeile, die davon erzählt.

Eine Weiterleitung nimmt die Anhänge des Originals mit, schon angehängt und wie jeder andere
entfernbar. Bilder, die zum Text gehören, bleiben im Zitat, bei einer Weiterleitung wie bei einer
Antwort; die Anhänge nimmt eine Antwort nicht mit.

Eine Weiterleitung öffnet mit dem Original hinter der Kapsel **Zitierten Text anzeigen**. Wenn du
es lieber gleich ausgeklappt siehst: Der Schalter steht unter **Einstellungen → Lesen & Schreiben →
Verfassen** — eingeklappt bleibt die Vorgabe. So oder so zählt das Zitat als Inhalt der Nachricht:
Eine Weiterleitung ohne ein eigenes Wort darüber wird nicht als leere Mail hinterfragt.

Das eingeklappte Zitat ist ein Block: Der Cursor bleibt außerhalb, und darüber steht immer eine
Zeile zum Schreiben, egal wie viel du löschst. Um das Zitat zu entfernen, klick auf das **×** in der Kapsel
**Zitierten Text anzeigen** (Strg+Z holt es zurück), oder klapp es aus und lösch, was darin steht.

### Immer Bcc an

Wenn jede Mail zusätzlich in einem anderen Postfach von dir landen soll (als Sicherung oder als
Beleg, dass sie raus ist), stell **Immer Bcc an** unter **Einstellungen → Lesen & Schreiben →
Verfassen → Standards fürs Verfassen** ein. Jedes Konto ist dort eine Zeile mit einer kurzen
Zusammenfassung; klapp sie auf, um seine Liste einzustellen. Adressen kommen als Chips hinzu, mit
denselben Kontaktvorschlägen wie im Schreibfenster, bis zu zehn je Liste, und jede Änderung ist
sofort gespeichert.

Darunter listet **Adressen, die abweichen** nur die Absendeadressen, die ihrem Konto nicht folgen.
**Ausnahme hinzufügen für…** wählt eine aus. Ihr „Immer Bcc an“ ist dann **Wie das Konto** oder
**Eigene Liste**, die auch leer sein kann, dann wird Mail von dieser Adresse gar nicht kopiert.
**Ausnahme entfernen** lässt die Adresse wieder in allem ihrem Konto folgen.

Die Adressen stehen im **Bcc**, sobald das Schreibfenster aufgeht: bei einer neuen Nachricht, einer
Antwort, „Allen antworten“ und beim Weiterleiten. Du siehst sie dort und kannst eine für eine
einzelne Nachricht herausnehmen. Eine Adresse, an die die Nachricht schon über An oder Cc geht, kommt
nicht noch einmal dazu, und keine Adresse bekommt eine Kopie an sich selbst. Wechselst du **Von**,
werden die Kopien der alten Adresse gegen die der neuen getauscht. Was du selbst ins Bcc getippt
hast, bleibt. Ein Entwurf, den du wieder öffnest, behält das Bcc, mit dem er gespeichert wurde.

Die JMAP-Identitäten tragen dieselbe Liste als `bcc`, damit die Apps Mail an dieselben Stellen
kopieren können.

### Antwort an

Sollen Antworten woanders ankommen als bei der Adresse, von der du sendest, klick auf **Antwort an**
am Ende der **Von**-Zeile. Unter Von geht eine Zeile auf, in die du eine oder mehrere Adressen
einträgst, genauso wie bei An. Die Mail geht mit ihnen als Reply-To raus. Über diese Zeile bekommt
niemand etwas zugeschickt. Solange sie leer ist, steht dort in Grau die Von-Adresse: Dorthin gehen
Antworten dann.

Für eine Adresse, die das immer tun soll, etwa eine gemeinsame Adresse, deren Antworten in dein
eigenes Postfach gehören, stell **Antwort an** unter **Einstellungen → Lesen & Schreiben →
Verfassen → Standards fürs Verfassen** ein. Das funktioniert wie [Immer Bcc an](#immer-bcc-an):
eine Liste je Konto, und unter **Adressen, die abweichen** kann eine Adresse die Liste des Kontos,
eine eigene oder keine nehmen. Die Zeile ist dann bei einer neuen Nachricht, einer Antwort und beim
Weiterleiten schon ausgefüllt. Du kannst sie für eine einzelne Nachricht ändern oder leeren, und
wechselst du **Von**, kommt das „Antwort an“ der neuen Adresse hinein. Eine Antwort übernimmt nie
das Reply-To der Mail, auf die du antwortest.

Die JMAP-Identitäten tragen dieselbe Liste als `replyTo`.

### Senden & archivieren

Wenn du auf eine Konversation antwortest, bietet der Pfeil neben **Senden** auch **Senden &
archivieren** an: Die Antwort geht raus, und die Konversation wandert aus dem Posteingang ins
**Archiv**. Eine Weiterleitung bietet es auch an, wenn du sie aus einer Konversation geöffnet hast,
und archiviert dann die weitergeleitete Konversation. Eine neue Mail hat nichts zu archivieren und
bietet es nicht an.

Archiviert wird die Konversation **erst, wenn die Mail wirklich raus ist**, nicht beim Klick. Solange
**Senden rückgängig machen** sie zurückhält, liegt sie noch im Posteingang; nimmst du das Senden
zurück, bleibt sie dort, und ein Senden, das scheitert, archiviert nichts. Eine neue Mail, die in der
Zwischenzeit in der Konversation ankommt, bleibt im Posteingang. In einem mit dir geteilten Postfach
gibt es das, wenn du seine Mail organisieren darfst.

Wenn du nach den meisten Antworten archivierst, mach es zum Knopf selbst, unter **Einstellungen →
Lesen & Schreiben → Verfassen → Senden-Knopf bei Antworten**. Der Knopf heißt dann **Senden &
archivieren**, und das einfache **Senden** steht im Menü des Pfeils, so ist beides immer einen
Klick entfernt. Auf der Tastatur tut Strg+Enter (⌘+Enter auf dem Mac), was der Knopf tut, und
Strg+Umschalt+Enter (⌘+Umschalt+Enter) das andere; auf jedem Knopf steht
seine Taste, und zwar deine, wenn du sie geändert hast. Ein **geplantes** Senden archiviert nie.

### Später senden

Der Pfeil neben **Senden** öffnet **Später senden**: *Morgen früh* (08:00), *Morgen Nachmittag*
(13:00), *Montagmorgen* und **Datum & Uhrzeit wählen** für alles andere. Ist morgen bereits Montag,
entfällt der dritte Eintrag, denn ein Menü, das denselben Zeitpunkt unter zwei Namen anbietet, ist
ein Menü, bei dem man nachsehen muss.

Jede Zeit wird auf **deiner** Uhr gelesen — Zeitzone und 12- oder 24-Stunden-Format aus
**Einstellungen → Allgemein → Sprache & Region**, nicht aus dem Browser — und das Menü sagt, welche Zone es meint. Ein
Laptop, der noch auf der Zeit eines anderen Kontinents steht, verschiebt deinen Morgen nicht.

Die Untergrenze ist **eine Minute**: Darunter ist „planen“ nur „senden“ mit schlechterem
Rückgängig, und die Auswahl lehnt es schon im Fenster ab, ohne den Server zu fragen. Die
Obergrenze sind **30 Tage**, dieselbe Grenze, die JMAP-Clients genannt bekommen — Webfenster und
Telefon können sich also nicht darüber uneinig sein, was erlaubt war.

Eine geplante Nachricht ist ein Entwurf, der zurückgehalten wird. Das steht in ihrer Zeile unter
**Entwürfe** und in der Entwurfszeile innerhalb einer Konversation — *Geplant …* —, und **Geplanten
Versand abbrechen** steht im Menü dieser Zeile. Die Einblendung ist längst verblasst, wenn jemand
nachsehen geht, und genau darum steht es dort. Ein Abbruch ist auch auf jedem anderen Gerät
sichtbar, nicht nur auf dem, das ihn ausgelöst hat.

### Weitere Optionen

**Weitere Optionen** — die **⋮** neben der Werkzeugleiste — trägt die drei Dinge, die ändern, was
die Nachricht *ist*, statt wie sie aussieht:

- **Priorität** — *Keine Priorität*, *Niedrig*, *Normal* oder *Hoch*. „Keine Priorität“ ist etwas
  anderes als „Normal“: Eine unangetastete Nachricht sagt nichts über ihre Dringlichkeit und trägt
  überhaupt keine Prioritäts-Header.
- **Lesebestätigung anfordern** — siehe unten.
- **Nur-Text-Modus** — wirft die Formatierung weg und sendet eine reine Textnachricht. Er warnt
  vorher, und zwar nur dann, wenn es Formatierung zu verlieren gibt. Solange das Fenster offen ist,
  lässt sich das zurücknehmen; sobald der Entwurf als Nur-Text gespeichert wurde, ist die
  Formatierung endgültig fort.

**Verschlüsseln** sitzt im selben Menü, ausgegraut, und sagt warum: Es gibt noch keine
Verschlüsselung. Der Knopf wird benannt statt versteckt, denn ein Schloss, das nichts tut, ist die
eine Lüge, die ein Mailprogramm nicht erzählen darf.

### Die Knöpfe anordnen

Die Knöpfe hinter **Senden** können in jeder Reihenfolge stehen. **Weitere Optionen → Knöpfe
anordnen** zeigt sie alle, auf so vielen Zeilen wie nötig, mit gestricheltem Rand: Zieh einen an die
Stelle, an der du ihn haben willst, oder gib einem den Fokus und verschieb ihn mit den Pfeiltasten.
**Fertig** behält die Reihenfolge, **Zurücksetzen** stellt die ursprüngliche wieder her, und Escape
lässt alles, wie es war. Solange du anordnest, verschiebt ein Druck auf einen Knopf ihn, statt zu
tun, was er sonst tut. Die Reihenfolge gilt für dich, in jedem Schreibfenster und auf jedem Gerät,
auf dem du dich anmeldest, und Knöpfe, die nicht passen, wandern weiterhin vom rechten Ende deiner
Reihenfolge in die **⋮**.

## Lesebestätigungen

Eine Lesebestätigung ist eine Nachricht, die an den Absender zurückgeht und sagt, dass seine Mail
angezeigt wurde. plMail beherrscht beide Richtungen, und die empfangende ist die, die man genau
lesen sollte — sie ist eine Datenschutzeinstellung und keine Bequemlichkeit.

### Eine anfordern

**Lesebestätigung anfordern** im Menü „Weitere Optionen“ des Schreibfensters. Die Anforderung nennt
die Adresse, aus der du **sendest**, Alias eingeschlossen, und nicht das Konto: Eine Bestätigung
muss an die Adresse zurückkommen, die gefragt hat, sonst kann sie auf dem Rückweg nichts der
Nachricht zuordnen.

Kommt eine an, trägt die Nachricht unter **Gesendet** ein **Gelesen am …**. Die Bestätigung selbst
wird als gelesen markiert und aus dem Posteingang genommen, statt gelöscht zu werden — sie ist also
da, wenn du sie willst, und nicht im Weg, wenn nicht.

### Um eine gebeten werden

**Einstellungen → Lesen & Schreiben → Verfassen → Standards fürs Verfassen**, je Konto und für jede Adresse unter **Adressen, die abweichen**. Drei Betriebsarten:

| Betriebsart | Was dein Postfach tut |
|---|---|
| **Nie senden** | Es wird nichts gesendet, und der Absender erfährt nichts. **Das ist die Vorgabe.** |
| **Jedes Mal fragen** | Die Nachricht zeigt *… möchte erfahren, wann du diese Nachricht liest*, mit **Bestätigung senden** und **Nein danke**. |
| **Immer senden** | Eine Bestätigung geht automatisch hinaus, sobald du die Nachricht als gelesen markierst. |

Nie ist die Vorgabe und bleibt sie, bis du sie änderst — mit Absicht. Eine Bestätigung belegt, dass
eine bestimmte Adresse aktiv ist, gelesen wird und zu einer bestimmten Minute gelesen wurde, und
genau das bekommt, wer danach fischt, indem er einen einzigen Header setzt. Wer diese Einstellung
nie öffnet, sendet nichts.

Zwei Dinge engen das weiter ein, beide in dieselbe Richtung:

- **Eine Bestätigung geht nur hinaus, wenn du eine Nachricht selbst als gelesen markierst.** Stellt
  eine Synchronisierung fest, dass die Nachricht anderswo längst gelesen wurde, geht nichts hinaus:
  Eine Bestätigung behauptet, dass ein Mensch die Nachricht angezeigt hat, und ein
  Synchronisierungslauf, der von letztem Dienstag erfährt, kann das nicht behaupten.
- **Eine Anforderung, die woandershin zeigt als zum Absender, wird auf „fragen“ zurückgestuft**,
  wie die Adresse auch eingestellt ist. Widerspricht die Rückadresse dem, von wem die Mail kam,
  beantwortet plMail sie nicht automatisch — es fragt dich und nennt den Widerspruch. Nicht
  Schweigen, denn die legitime Fassung dieser Form ist ein Massenversender, der an seiner
  Bounce-Adresse sammelt.

## Reaktionen

In Gmail kann man auf eine Nachricht mit einem einzelnen Emoji antworten. Für alle anderen ist diese
Antwort eine gewöhnliche Mail – ein großes Emoji und eine Zeile wie *Elena reacted via Gmail* –, sie
trägt das Emoji aber zusätzlich in einer Form, die sagt, auf welche Nachricht es antwortet. plMail
liest diese Form.

**Reaktionen, die du bekommst,** erscheinen unter der Nachricht, auf die sie antworten, als kleine
Chips: das Emoji, wie viele es gewählt haben, und ihre Namen, wenn du darauf zeigst. Die Mail der
Reaktion selbst wird nicht als eigene Nachricht gezeigt. Eine Reaktion, deren Nachricht nicht in der
Unterhaltung ist – du hast sie gelöscht, oder sie war nie in diesem Postfach –, bleibt eine Mail,
denn sie zu verstecken hieße, sie zu verlieren. Das ist immer an.

**Reaktionen senden** ist eine Einstellung, **Einstellungen → Lesen & Schreiben → Lesen → Reaktionen
→ Reaktionen senden**, und sie ist **standardmäßig aus**. Aus gibt es keinen Weg, eine zu senden:
keinen Knopf im Web und keinen in den Apps. An bekommt jede Nachricht, auf die du reagieren darfst,
darunter einen Smiley-Knopf mit sechs häufigen Emoji und **Weitere Emoji** für die ganze Auswahl; ein
Klick auf einen Chip, den jemand anderes gewählt hat, sendet dasselbe Emoji.

Eine Reaktion ist eine echte Mail. Sie geht an alle, an die die Nachricht ging, von der Adresse, an
die die Nachricht kam, und wird vorher so lange zurückgehalten, wie du es unter
[Senden rückgängig machen](#senden-rückgängig-machen) eingestellt hast, mit **Rückgängig** in der
Einblendung, wie eine geschriebene Mail; steht das auf **Aus**, geht sie sofort. Gmail zeigt
sie als Reaktion, jedes andere Programm die Ersatz-Mail. plMail hält Gmails eigene Grenzen ein, der
Knopf fehlt also:

- bei Mail von einer Mailingliste,
- bei Mail mit mehr als 20 Leuten in An und Cc,
- bei Mail, die du nur in Bcc oder über eine Weiterleitung bekommen hast,
- sobald du 20 Reaktionen auf dieselbe Nachricht gesendet hast,
- bei verschlüsselter Mail, bei Entwürfen und bei Reaktionen selbst,
- in einem geteilten Postfach, aus dem du nicht senden darfst.

Reaktionen aus Outlook werden noch nicht gelesen, und eine Reaktion lässt sich nicht zurücknehmen.

## Wenn Mail nicht ankommt

Eine abgelehnte Nachricht kommt als **Delivery Status Notification** zurück — eine maschinell
erzeugte Mail von `MAILER-DAEMON`, deren Text ein SMTP-Protokoll ist. Für sich genommen übersieht
man sie leicht und liest sie schwer, und die Nachricht, um die es geht, steht weiter in **Gesendet**,
als hätte alles geklappt.

plMail hängt den Bericht an die Nachricht, um die es geht. Die fehlgeschlagene Nachricht bekommt ein
rotes Feld **Nicht zugestellt** mit der Adresse, die fehlgeschlagen ist, dem Wortlaut des meldenden
Servers sowie Zeit und Statuscode:

> **Nicht zugestellt an versand@nordwind-logistik.exmaple.**
> smtp; 550 5.4.4 [Host not found] the domain nordwind-logistik.exmaple does not exist
> 26. Aug, 14:12 · 5.4.4

Drei Dinge passieren bewusst nicht:

- **Der Bounce wird nicht weggeräumt.** Anders als eine Lesebestätigung bleibt er ungelesen im
  Posteingang. Sein Text ist oft die einzige lesbare Auskunft darüber, was schiefging, und einen
  Fehler, auf den du reagieren musst, räumt dir niemand ungefragt weg.
- **Es wird nichts erneut versucht und keine Adresse abgeschaltet.** plMail hält fest, was ein Server
  zu einem Zustellversuch gesagt hat. Ob die Adresse ein Tippfehler war, ein volles Postfach oder ein
  Server mit einem schlechten Vormittag, geht aus dem Bericht nicht hervor — also zeigt plMail dir
  den Bericht und überlässt dir die Entscheidung.
- **Eine Verzögerungsmeldung ist kein Bounce.** Mailserver schicken so etwas nach ein paar Stunden
  und versuchen es tagelang weiter. Eine Nachricht, die noch unterwegs ist, wird nicht als
  gescheitert markiert — das Feld wäre genau dann falsch, wenn es darauf ankommt, und nichts würde
  es zurücknehmen, sobald die Mail doch durchgeht.

Ein Bounce zu einer Nachricht, die dieses Postfach nie gesendet hat, wird ignoriert — so etwas kommt
ständig an, weil gefälschte Mail an die Adresse zurückprallt, in deren Namen sie verschickt wurde.
Der Bericht muss eine Nachricht nennen, die du wirklich gesendet hast, bevor irgendetwas verknüpft
wird.

## Senden rückgängig machen

Auf Senden zu drücken hält die Nachricht einen Moment zurück, bevor sie rausgeht, damit ein falscher
Empfänger, ein vergessener Anhang oder ein Tippfehler noch auffallen kann. Wie lange, wählst du unter
**Einstellungen → Lesen & Schreiben → Verfassen → Senden rückgängig machen**: **Aus**, **5 s**,
**10 s** (die Vorgabe), **20 s** oder **30 s**. **Rückgängig** wird zwei Sekunden kürzer angeboten,
damit ein Klick im letzten Moment nicht mit der Mail um die Wette läuft; bei **Aus** geht die Mail
sofort, und es gibt nichts rückgängig zu machen. Für längeres Zurückhalten ist
[Später senden](#später-senden) da. Dieselbe Zeit gilt für eine [Reaktion](#reaktionen), und die
Apps lesen sie auch.

Was das Fenster währenddessen tut, wählst du ebenfalls, unter **Einstellungen → Lesen & Schreiben →
Verfassen → Beim Senden**:

- **Schließen**, die Vorgabe. Das Fenster schließt sich, sobald der Server die Nachricht hat, und
  eine Einblendung **Wird gesendet…** mit einem Knopf **Rückgängig** zählt den Abbruch herunter, als
  Ring um ihr Symbol, der sich leert. Sie läuft auch weiter, wenn du mit der Maus darauf zeigst, denn
  die Mail wartet auch nicht.
  Solange der Server die Nachricht noch entgegennimmt, sagt der Senden-Knopf nur **Wird
  gesendet…**: Er ist beschäftigt, kein zweiter Weg zurück, und ein Doppelklick kann die Mail, die
  du gerade gesendet hast, nicht absagen.
- **Offen lassen.** Das Fenster bleibt genau dort, wo es ist, und der Senden-Knopf wird selbst zum
  Weg zurück: Er liest sich **Wird gesendet…** mit *zum Abbrechen klicken* darunter, und ein
  zweiter Klick auf denselben Knopf sagt das Senden ab. Das geht im schwebenden Fenster genauso wie
  in einer Antwort, die du direkt in der Konversation schreibst.

Solange ein offen gelassenes Senden läuft, ist die Nachricht selbst nicht mehr erreichbar: Das
Fenster zeigt eine Kopie von Post, die schon weg ist, die Felder sind also eingefroren statt
bearbeitbar. Läuft das Zeitfenster ab, schließt sich das Fenster von allein. So oder so nimmt die
Nachricht danach ihren Platz in der Konversation ein — außer es war eine **Weiterleitung**: Die
beginnt eine eigene Konversation und steht darum unter **Gesendet** und nicht unter der Mail, aus
der du sie weitergeleitet hast —, und ein Entwurf, den du aus der Liste **Entwürfe** sendest,
verschwindet aus dieser Liste.

Bis die Rückhaltung vorbei ist, steht die Nachricht noch in den **Entwürfen**, mit **Wird gesendet …**
in ihrer Zeile. Öffnest du sie dort, erscheint ein Hinweis statt des Editors. Ein Fenster, das in
einem anderen Tab schon auf diesem Entwurf offen war, schließt sich, sobald die Mail weg ist; hattest
du seitdem etwas geschrieben, bleibt der Text als neuer Entwurf erhalten, ohne die angehängten
Dateien. Liegt in einer Konversation mehr als ein Entwurf, nennt ihre Zeile die Anzahl.

Ein Abbruch sagt nichts. Der Entwurf, der mit allem darin zurückkommt — Empfänger, Betreff, Text,
Anhänge —, ist die Bestätigung, und das ist in beiden Fenstern gleich.

Rückgängig rennt der Mail in dem Sinne nicht hinterher, auf den es ankommt: Der Abbruch und der
Sendeauftrag machen es in einem Schritt unter sich aus, die Datenbank entscheidet also, wer gewonnen
hat, und nur einer von beiden macht weiter. Gewinnst du, wird die Nachricht wieder zu dem Entwurf,
der sie war, und der Editor öffnet sich dort wieder, wo er stand.

Verlierst du — drückst du Rückgängig in den letzten Momenten, nachdem der Auftrag die Nachricht
bereits an sich genommen hat —, wird dir das klar gesagt: *Zu spät — diese Nachricht war schon
gesendet.* Du bekommst keine bearbeitbare Kopie von Post, die schon draußen ist. Weil das angebotene
Fenster zwei Sekunden vor der Rückhaltung endet, ist Verlieren selten und nicht die Regel.

## Wenn das Senden scheitert

Scheitert ein Senden aus einem vorübergehenden Grund, versucht plMail es von selbst noch einmal, bis
zu **zwei Minuten** lang: bei einem Limit (Gmail und Outlook sagen, wie lange zu warten ist, und daran
wird sich gehalten), bei einem Fehler auf der Seite des Anbieters, bei einem Mailserver, der gerade
ausgelastet ist oder per Greylisting vertröstet, oder bei einer Verbindung, die gar nicht erst
zustande kam. Solange es noch versucht wird, wird nichts gemeldet. Geht es durch, bestätigt der Toast
**Nachricht gesendet** das wie immer.

Ein Senden, das so nicht klappen kann, wird nicht wiederholt: ein Empfänger, den der Server nicht
kennt, eine zu große Nachricht, ein Passwort, das der Server nicht mehr annimmt. Das wird sofort
gemeldet.

**Wenn die Antwort auf ein Senden verloren geht** — die Verbindung brach ab oder lief in eine
Zeitüberschreitung, nachdem der Anbieter die Mail schon hatte —, ist die Mail vielleicht schon
unterwegs. Sie wird dann nie ungeprüft noch einmal gesendet. Bei Gmail- und Outlook-Konten schaut
plMail ein paar Sekunden später unter Gesendet nach: Ist sie da, gilt sie als gesendet; ist sie nicht
da, wird sie noch einmal gesendet. Bei anderen Konten (SMTP) gibt es nichts, wo man nachschauen
könnte, deshalb wird sofort gemeldet, dass sie vielleicht gesendet wurde: Schau unter **Gesendet**
nach, bevor du sie noch einmal sendest.

Scheitert ein Senden endgültig, sagt ein Toast, warum, und der Entwurf wird markiert: mit einem
**roten Warndreieck** an seiner Zeile unter **Entwürfe**, das den Grund zeigt, wenn du darauf zeigst,
und mit demselben Dreieck an **Entwürfe** in der Seitenleiste, solange ein Entwurf eins trägt. Das ist
es, was zu finden bleibt, wenn niemand den Toast gesehen hat — ein geplanter Versand scheitert, ohne
dass jemand zuschaut. Die Markierung verschwindet, wenn der Entwurf gesendet oder noch einmal
gesendet oder gelöscht wird. Bearbeiten allein nimmt sie nicht weg, denn die Mail ist ja immer noch
nicht raus.

## Wo du weiterliest

- [Mail-Ingest](../internals/mail-ingest.md) — der Weg vom Anbieter in die Datenbank, Zuordnung
  zu Konversationen und Kategorisierung.
- [Konten und Aliase](accounts.md) — Postfächer verbinden, sofortige Zustellung,
  Absendeadressen.
- [Zustand der Konten](health.md) — wenn keine Mail mehr ankommt, und die Reparatur, die das
  Postfach behält.
- [Filter](filters.md) — Mail beim Eintreffen sortieren, und eine Regel auf vorhandene Mail
  anwenden.
- [JMAP](../internals/jmap.md) — dieselben Operationen, wie ein Client sie sieht.

## Fallstricke

**Eine Reaktion ist eine Mail an alle in der Nachricht.** Sie fühlt sich an wie ein Klick, aber wer
ein Programm ohne Reaktionen nutzt, bekommt eine Mail mit einem großen Emoji darin. Deshalb ist das
Senden aus, bis du es einschaltest.

**Eine Adresse unter „Immer Bcc an“ kann verhindern, dass eine Mail verschlüsselt wird.** Das
Schreibfenster verschlüsselt von selbst nur, wenn jeder Empfänger einen Schlüssel hat, und S/MIME
nur, wenn es gar kein Bcc gibt. Eine Sicherungsadresse im Bcc ist ein Empfänger wie jeder andere.
Gib ihr einen Schlüssel oder nimm sie bei Mails, die du verschlüsselst, aus dem Bcc.

**„plMail verwenden“ für E-Mail-Links braucht HTTPS und einen Browser, der es erlaubt.** Browser
lassen eine Web-App `mailto:`-Links nur über HTTPS (oder auf `localhost`) übernehmen, also ist der
Knopf bei einer Installation über einfaches HTTP ausgeschaltet und sagt, warum. Safari und jeder
Browser unter iOS können E-Mail-Links gar nicht an eine Web-App geben; die plMail-App für iOS kann
es. Hat der Browser gefragt und du hast „Nein“ gesagt, sieht plMail das nicht.

**Links landen nach „plMail verwenden“ trotzdem nirgends.** Chrome fragt nur einmal. Steht plMail
schon in seiner Liste, ist aber nicht der Standard, zeigt ein weiterer Druck auf den Knopf keine
Nachfrage, und ein Link aus einem anderen Programm holt Chrome nach vorne und bleibt dort stehen.
Öffne `chrome://settings/handlers` und wähle im ⋮-Menü von plMail **Als Standard festlegen**. Ein
Link aus einem anderen Programm geht außerdem an das zuletzt benutzte Chrome-Profil, und das muss
das sein, in dem plMail eingerichtet ist.

**Der Abbruch verschwindet zwei Sekunden vor der Nachricht.** Der Sendeauftrag wird zehn Sekunden
zurückgehalten, das Fenster bietet *zum Abbrechen klicken* aber nur acht Sekunden lang an und
schließt sich dann. Es ist nichts kaputt, wenn eine Nachricht hinausgeht, nachdem das Angebot weg
ist — das Zeitfenster war wirklich zu.

**Das Fenster in diesen Sekunden zu schließen hält das Senden nicht auf.** Der Senden-Knopf ist der
Abbruch; der Schließen-Knopf bleibt bloß ein Schließen. Machst du das Fenster oder den Tab zu, geht
die Mail hinaus.

**Ein Rückgängig kann verlieren, und das Verlieren wird dir gesagt.** Klickst du den Abbruch ganz am
Rand des Fensters, kann die Antwort *Zu spät — diese Nachricht war schon gesendet* lauten. Das ist das
ehrliche Ergebnis und kein Fehlschlag: Die Alternative wäre, dir einen bearbeitbaren Entwurf von Post
zurückzugeben, die bereits unterwegs ist, und das liest sich wie ein Abbruch, der funktioniert hat.

**Ein Label aus der Seitenleiste zu löschen ist dasselbe Löschen wie das in den Einstellungen.** Es
ist kein „aus dieser Ansicht entfernen“ — der Dialog ist eine Abkürzung zu genau derselben Operation,
über alle Konten hinweg, untergeordnete Labels eingeschlossen.

**Ein Bild in der Signatur muss klein sein, um mit der Mail zu reisen.** Ein Bild in einer
*Signatur* wird in ihr gespeichert und als eingebetteter Teil verschickt, bis 256 KB je Bild und
768 KB je Signatur; siehe den Abschnitt *Signatur* weiter oben. Alles Größere, ein SVG oder ein
Bild, das sich nicht holen ließ, bleibt ein Verweis auf seine Webadresse, den Empfänger
möglicherweise erst erlauben müssen.

**„Neu“ ist nicht „ungelesen“, und das Fähnchen zu verlieren heißt nicht, etwas gelesen zu
haben.** An einer Zeile im Posteingang vorbeizuscrollen räumt ihr „Neu“ ab, denn die Zeile wurde
dir vorgelegt. Die Konversation bleibt ungelesen, bis du sie öffnest. Ungelesen und nicht neu ist
der Normalzustand von allem, was du dir noch vorgenommen hast.

**Ein „Neu“, das du nie gesehen hast, läuft trotzdem ab.** Nichts ist länger als 24 Stunden nach
seiner letzten Nachricht neu. Nach zwei Wochen Abwesenheit kommst du also in einen Posteingang ganz
ohne „Neu“ zurück — das ist die Markierung, die funktioniert, und keine, die ausgeblieben ist.

**Der Nur-Text-Modus lässt sich nur zurücknehmen, solange der Entwurf nicht gespeichert ist.** Die
Warnung sagt das vor dem Umschalten. Ist der Entwurf einmal als Nur-Text abgelegt, gibt es
nirgends mehr eine Formatierung, zu der man zurückkehren könnte.

**Ein Warndreieck an einem Entwurf heißt, dass sein Senden gescheitert ist, nicht dass der Entwurf
kaputt ist.** Öffne ihn und sende ihn noch einmal; die Markierung verschwindet, sobald der neue
Versuch beginnt. Vorsicht nur bei *Vielleicht gesendet*: Schau erst unter Gesendet nach, sonst
bekommt der Empfänger die Mail womöglich doppelt.

**Ein geplanter Versand kann nicht näher als eine Minute liegen.** Die nächste volle Minute
einzutippen ist genau die Zeit, die man zum Ausprobieren wählt, und sie wird abgelehnt — mit
Begründung, im Fenster, ohne Weg zum Server. Alles von einer Minute bis dreißig Tagen wird
angenommen.

**Eine zurückgestellte Konversation zu wecken markiert sie als ungelesen, und der alte
Lesestatus ist weg.** Das ist gewollt und kein Versehen, heißt aber, dass du nach dem
Zurückstellen einer bereits gelesenen Konversation eine ungelesene vorfindest.

**Ein Zurückstellzeitpunkt in der Vergangenheit wird angenommen.** Er bedeutet, dass der
nächste Durchlauf eine Minute später die Konversation sofort zurückbringt. Das ist eine
harmlose Art, „bring das jetzt zurück“ zu sagen, und kein Fehler.

**Ein Label zu löschen löscht es überall.** Die Label-Liste der Seitenleiste gilt über alle
Konten, also gilt das Löschen es auch — untergeordnete Labels eingeschlossen. Das `destroy`
eines `Mailbox/set` in einem JMAP-Client ist die Operation pro Konto; die Weboberfläche hat
kein Gegenstück dazu.

**Ein dünnes Ergebnis der Suche nach Bedeutung ist meistens ein Index, der noch nicht fertig ist.**
Die Zeile unter dem Suchfeld sagt, wie weit er gekommen ist, und solange dort überhaupt etwas steht,
heißt „die Bedeutung hat nichts gefunden“ nur „die Bedeutung ist noch nicht so weit“. Es ist kein
Urteil über deine Mail.

**Die Suche erfasst nur Mail, die schon angekommen ist.** plMail synchronisiert alles, was ein
Konto hält, aber ein großes Postfach braucht mehrere Läufe, bis es vollständig herüber ist, und
was noch nicht da ist, ist nicht durchsuchbar — so sicher du auch bist, dass es das gibt. Das
braucht Zeit, keine Einstellung.

**Ein zu großer Anhang kann ohne Grund je Datei scheitern.** PHP verwirft den gesamten
Request-Body, sobald er `post_max_size` überschreitet — es kommt also nichts an, worüber sich
ein Fehler melden ließe. plMail antwortet für den gesamten Upload mit „Upload too large“, statt
zu schweigen, kann dir aber nicht sagen, welche Datei schuld war.

**Eine Nachricht in einem anderen Client als gelesen zu markieren kommt nicht zurück.**
Statusänderungen wandern nur nach außen; ein eingehender Abgleich der IMAP-Flags über den
IDLE-Strom ist nicht umgesetzt.

**Eine Mail zu melden gibt eine Kopie von ihr weiter.** *Fehlendes Insight melden* ist keine Stimme
und kein Daumen nach unten: Absender, Betreff und der Anfang des Nachrichtentextes werden dort
abgelegt, wo eine Administration sie lesen und herunterladen kann. Genau das macht einen neuen
Extraktor schreibbar, und deshalb sagt der Dialog es, bevor du abschickst. Auf einer Installation,
die du nicht selbst betreibst, melde die Mail, deren Form erkannt werden soll — nicht eine, deren
Inhalt du lieber behältst.

**Ein Einmalcode ohne genannte Gültigkeit bekommt keinen Ablauf.** Die Karte zeigt den Code und
keine Zeit. Auf dem Radar wird sie fünfzehn Minuten nach Eingang der Mail angeboten und verschwindet
dann, damit ein Code von letzter Woche nicht lesbar dort stehen bleibt; die Karte über der Mail
selbst behält ihn. plMail erfindet keine zehn Minuten, also kann die Karte dir nicht sagen, ob der
Code noch geht — das kann nur die Mail, aus der er stammt.

**Ziehen zum Aktualisieren gibt es nur mit dem Finger, und nur ganz oben in der Liste.** Maus,
Trackpad und jedes Fenster ab der Tablet-Breite ziehen nie. Ein Ziehen beginnt nur, wenn die Liste
ganz oben steht, und nicht bei offener Seitenleiste, offener Zeile oder offenem Aktionsblatt; von weiter
unten scrollt dieselbe Bewegung nur.
Reduzierte Bewegung nimmt dem Hinweis das Gleiten und sonst nichts, der Auslösepunkt bleibt gleich.

**Ein Wisch ist eine Fingergeste auf dem Telefon, und seine Richtungen sind echte Richtungen.** Eine
Maus wischt nie, in keiner Breite, und ab der Tablet-Breite wischt nichts. Rechts heißt zum rechten
Bildschirmrand, unabhängig von der Sprache, denn eine Sprache von rechts nach links wird nicht
mitgeliefert. Wer eine ergänzt, muss entscheiden, wie sich die beiden Seiten spiegeln.

**Eine Aktualisierung lässt eine Zeile, die du wischst oder offen hast, wo sie ist.** Eine solche Zeile
behält ihren Zustand, während eine Synchronisierung oder eine Aktualisierung die Liste neu zeichnet.
Die Änderung an dieser Zeile kommt, wenn du sie schließt. Eine Zeile, die nur gedrückt wird, oder die
ein langes Drücken in das Aktionsblatt geöffnet hat, wird wie gewohnt neu gezeichnet. Eine
Aktualisierung, die die Zeile entfernt, nimmt sie von der Liste und schließt das Blatt mit ihr.

**Ein Wisch kann Mail in den Papierkorb legen, aber nie endgültig löschen.** Ein voller Zug hat kein
Tippen davor, also geht ein Wisch, der auf Löschen gestellt ist, nur bis in den Papierkorb, und die
Meldung danach bietet **Rückgängig** an, wie der Löschen-Knopf der Zeile und das Aktionsblatt auch.
Endgültig löschen bleibt bei den Knöpfen im Papierkorb, wo zuerst getippt werden muss. Löschen ist
nie der Standard einer Richtung: Unter **Einstellungen → Allgemein → Layout & Bedienung** ist es eine Wahl, und
niemand bekommt es, ohne es auszuwählen.

**Ein längeres Drücken öffnet das Blatt, und Zeilen werden auf dem Telefon nicht gezogen.** Unterhalb des
Tablet-Breakpunkts ist eine Unterhaltung kein natives Ziehen: Ziehen per HTML5 hat mit dem Finger nie
funktioniert, und das Abschalten verhindert, dass iOS eine Zeile während der halben Sekunde anhebt. Mit der
Maus lässt sich eine Zeile wie bisher ziehen. Das Blatt bietet Löschen an einer Zeile im Posteingang an, wie
es der eigene Knopf der Zeile tut, und bietet Rückgängig an, so wie dieser Knopf.

