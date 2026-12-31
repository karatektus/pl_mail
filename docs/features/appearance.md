# Appearance

**Settings → Appearance** decides what plMail looks like for you and nobody else. Every control
applies as you touch it and saves itself — there is no Save button on this page.

![Dark mode](../screenshots/inbox-dark.png)

## The two axes

The theme picks the palette; the layout picks how it is painted. They are independent, which is why
they are two controls rather than one long list.

**Theme** offers **System**, **Light**, **Paper**, **Dark**, **Nord**, **Dusk** and **Solar**, each
shown as a swatch of its own colours. A new account starts on **Paper** rather than System: "follow
the OS" resolves to whichever of plain white or plain dark the machine happens to prefer, which are
the two least considered palettes here. Picking System is still there for anyone who wants the
operating system to decide, and it is resolved in the browser so the page never flashes the wrong
one on load.

**Dark reading pane**, under the theme tiles, says what a dark theme does to the sheet mail is read
on. **Follow theme**, the default, makes it dark too: a message with no colours of its own gets the
theme's text on the theme's sheet, and a designed one (a newsletter, say) has each of its colours
redrawn to fit that sheet: its page becomes the sheet, a white card on a grey page stays as slightly
lighter than it as it was sent, a tinted box becomes a dark tint of the same colour, and text is
lightened as far as reading needs. Pictures, brand-coloured buttons and parts that were dark already
stay as they were sent. A button above every adapted message, **Show as sent**, shows that
message as it was sent, on white, and it keeps opening that way for you until you press **Show
dark** on it. **Always light** keeps the light sheet in every theme. A light theme never changes
anyone's mail.

The arrow beside that button opens a menu with **Always show** the sender **as sent** and **Always
show everyone at** the sender's domain **as sent** (not offered for gmail.com and the like, nor in
Spam). Their mail then opens as sent from the start, and the same menu has **Stop showing as sent**;
**Show dark** still turns one message dark, and it stays dark. The list is under **Settings →
Reading & writing → Reading → Shown as sent**, where entries can also be typed in: addresses,
patterns such as `news+*@example.com`, or a whole domain as `*@example.com`. It is folded behind its
count until you open it, and stays the way you left it. All of this is yours alone: in a shared
mailbox it changes nothing for the other members.

**Layout** is **Flat** or **Boxed**. Flat puts the top bar and sidebar straight on the background
and keeps only the main pane boxed; Boxed floats every panel as a card. Choosing one moves the
sliders below it to that layout's own numbers, so the two never end up describing a state neither
layout would produce. Flat is the default.

An administrator can choose another look for new accounts to start with, theme and logo included; see
[Default look](admin.md#default-look).

## The logo

**Logo** is two choices: the icon, then its colour.

**Icon** offers the "pl" mark, **Classic**, and nine motifs beside it — **Blue Horn**, **@-Horn**,
**Love Letter**, **Airmail**, **Happy Mail**, **Snail Mail**, **Mailbox**, **pl Stamp** and **Wax
Seal**. Each tile shows its icon in the icon's own design. A new account starts on Classic.

**Colour** then decides what the icon wears:

- **Original** — the motif's own design, exactly as its tile shows it. Picking a motif selects this,
  so a new icon arrives looking the way it was drawn. It is offered for the nine motifs only: the
  pl mark's own design *is* a colourway, Berry.
- **Follow the theme** — the colourway named after your theme. Every one of the thirty-two
  colourways is also a theme, so picking one of those themes dresses the icon to match.
- **Choose independently** — any of the thirty-two colourways, from a grid showing your chosen icon
  in each of them: single colours, two-tone pairs, ink with one coloured flick, and gradients that
  sweep across the drawing.

A colourway repaints only what can change about an icon. What makes it that icon stays the same in
every colourway: the love letter's heart is red, the airmail stripes are red and blue, the snail is
green and the mailbox flag is red.

Your colourway is kept when you change the icon. Go from Classic to the horn and back, and the mark
wears what it wore before.

The choice follows you everywhere the logo appears: the top bar wears it at once, and the tab icon
changes with it, so the browser tab matches the page it opens. In the top bar every icon stands
bare, without the rounded tile it has on a phone. The exception is the @-Horn, whose cream @ needs
the coloured field behind it. On a dark theme the pl mark and the horn switch to each colourway's
dark-chrome colours, so an ink-dark icon never disappears into a dark top bar. The tab icon keeps
the tile for every icon but the pl mark, because a drawing with nothing behind it is hard to make
out at the size of a tab.

An app installed from the browser, or plMail added to an iPhone's Home Screen, wears it too. Your
browser draws that icon when you pick a logo, and it is kept for your account. After an update that
changes the drawing, the first page you open draws it again in the background. An app that is
already installed keeps its old icon until the browser refreshes it or you install it again.

### A logo of your own

**Upload your own…** under the icons takes an SVG file and wears it at once: in the top bar, as the
tab icon, and as the icon of the installed app and the iPhone Home Screen. It appears as one more
tile, **Your own**, so you can go to a motif and back without uploading it again; **Replace your
logo** swaps the file and **Remove your logo** forgets it and puts back the motif you had.

An uploaded logo is shown in its own colours. **Colour** is hidden while it is chosen, because
plMail cannot know which parts of somebody else's drawing are its livery. It appears as drawn in
the top bar on light and dark themes alike, so a logo with a transparent background should read on
both. For the installed app's icon your browser draws it into the same pictures it draws for a
motif: as it is, and centred on a white square for the shapes that cut their own corners, such as
iOS's.

The file is cleaned before it is kept: anything that could run or fetch something — scripts, links,
embedded pictures or web pages, styles that load from the internet — is removed, and what remains
is only the drawing. A file that is not an SVG, is larger than 256 KB, or has no size (no `viewBox`,
and no width and height to make one from) is refused with a message saying which. The phone apps go
on showing the motif you had before; only the web app and what it installs wear the upload.

## Seeing a change

Every control applies to the whole app the moment you change it — the sidebar, the top bar and the
settings page around you change with it — and is saved a moment later. To see what it does to the
mail list or a message, open the inbox in another tab; it picks the change up on its next load.

## What a list row shows

What a row in the mail list carries — the preview, attachments, labels, sender, date and the marks on
it — is set under **Settings → Inbox → Message list** now, described in
[Mail → What a list row shows](mail.md#what-a-list-row-shows). Those settings say what a row tells
you rather than how the app looks, so an exported theme no longer carries them.

## Typography

**Typeface** offers **System**, **Grotesque**, **Google Sans**, **Serif** and **Monospace**. System is
the default and is the one that looks native on whatever you are reading this on; the others are a
preference rather than an upgrade.

All but Google Sans are stacks of fonts the machine already has, and cost no download. Google Sans
comes with plMail and is served by your own install, so it works without outbound internet access too.
Browsers fetch it, about 90 KB for Latin text, only for people who choose it, and on this page, which
draws each choice in its own face. Scripts it does not cover here, such as Chinese, use the system's font.

### A font of your own

**Upload a font…** under Typeface takes a font file of your own: WOFF2, WOFF, TTF or OTF, up to 10 MB.
plMail checks the file itself rather than its name, and refuses anything that is not one font (a font
collection, say). Uploading it is choosing it: it becomes a sixth option, **Your own**, drawn in its own
face, with the file's name beside the buttons. **Replace your font** swaps the file and **Remove your
font** deletes it.

The face you had chosen before stays underneath. Characters your font has no letter for are drawn in
it, the phone apps go on using it, and picking any other face takes your font off without forgetting
it, so choosing **Your own** again needs no new upload. A variable font brings its own weights; a font
with only a regular cut gets a bold the browser draws from it.

Your install serves the file to you alone, and only your browser downloads it. A theme you export does
not carry it, the same as a background picture of your own.

**Text size** scales the whole interface between **0.875** and **1.25**. Both ends are where the app
was actually opened and looked at rather than where a round number fell — nothing clips at the small
end and nothing overflows at the large one, though the settings navigation wraps onto more lines near
the top.

**The compose window is deliberately outside it.** The editor keeps its own font and size whatever
you set here, because a size chosen in the compose window is per-message *formatting*: it is written
into the message's HTML and goes out to the recipient. Someone writing a message needs to see what
they are sending, not what they set on this page.

## Motion

**Motion** is **Full**, **Minimal** or **None**, and it decides how much the interface moves when
something appears — a message arriving in the list, the compose window opening, a menu dropping down.

- **Full** — things arrive from somewhere and settle. Almost everything is done inside a quarter of
  a second. The mail list is the exception, twice over, and the two sections below are about that.
- **Minimal** — the same cues, as a fade, with nothing moving and nothing displaced. Slightly faster
  than Full, because without travel there is less for the eye to follow and the same duration starts
  to read as a lag.
- **None** — exactly what plMail did before any of this existed.

Opening a folder, running a search or turning a page is the other one, and it is the opposite shape.
Each row drops into place in about two frames — far too fast to watch — but they do it one after
another, so what you see is a cascade running down the list rather than any single row moving. The
list itself does not animate: a grey rectangle fading tells you a rectangle changed. It is capped at
eight rows, so a list of fifty and a list of six both finish in about a sixth of a second.

### New mail is the exception

One thing takes noticeably longer than everything else, and it is deliberate: a conversation that has
genuinely just arrived drops into the list from above, the rows below it moving down to let it in.
The whole gesture runs about eight hundred milliseconds — several times anything else in plMail.

It is affordable because it is *rare*. The list is redrawn constantly, after every star, archive,
bulk action and sync, and none of that plays this. Only mail that has never been on your screen
before does, which on a normal mailbox is a handful of times an hour.

At **Minimal** it collapses to the same short fade as everything else: no drop, no travel, no wait.

### The one thing it costs

New mail takes about half a second to land, and something moving can be reached for and missed. The
row keeps its full width and stays on its own line the whole way, so clicking the middle of it does
what it looks like it does — but the select box at the far left and the hover actions at the far
right are travelling, and until it settles they are not quite where they will be.

Nothing is ever frozen and no click is ever thrown away. It is simply possible, in that half second,
to click a piece of empty list rather than the control on its way to that spot. Opening a folder does
not have this problem: that one is over before a hand has moved.

If it bothers you, the setting above is the answer, and it is why the setting exists: **Minimal**
keeps the cues and removes every pixel of travel, and **None** removes the animation.

**If your system asks for reduced motion, that wins** — whatever is set here, and without asking.
Somebody who has told their operating system that movement makes them ill has not asked plMail for
its opinion.

## Density, and giving a pane its own

**Density** is **Comfortable**, **Cosy**, **Compact** or **Dense**, and it sets row height and
spacing across the app. Under it, the **Sidebar** and the **Reading pane** can each **Follow**
that global choice — which is what they all do until you say otherwise — or take one of the four for
themselves. The message list can too, under **Settings → Inbox → Message list**, where a preview shows
the result.

Density is the only setting that works this way, and the reason is structural rather than a shortage
of controls: the message list and the reading pane are one painted surface, sharing a background, a
blur and a border, so opacity or corner radius cannot differ between them without splitting that pane
in two. Density can, because it is padding inside rows rather than a property of the surface they sit
on.

On a touch device each pane holds its own Comfortable row height whatever density you pick, so
choosing Compact or Dense on a phone never costs you tap-target area.

**Dense** is for reading a long list on a wide screen. Where a row of the message list is one line
(see [Mail → What a list row shows](mail.md#what-a-list-row-shows)) it is 28 pixels high, and the
sender disc shrinks with it. With **Sender discs** off, the row has a small square checkbox instead
of an empty circle. Labels set to a line of their own go in front of the subject there. Rows that
stack their lines look as they do at Compact.

## The rest of the controls

| Section | What it sets |
|---|---|
| **Main pane** | A background tint and opacity for the content area on its own, or **Match glass opacity** to follow the panels |
| **Glass** | **Panel opacity**, **Window and menu opacity**, **Blur**, **Corner radius** and **Background dimming** — how much of the background shows through your panels |
| **Text** | Text colour plus **Muted** and **Faint**, or **Auto-derive** to have those two worked out from the main one |
| **Accent colour** | The single highlight colour, as a hex value |
| **Background** | **Theme default**, a flat colour, one of eight supplied images, or **Upload image** |

### Two opacities, not one

**Panel opacity** is the layout: the sidebar, the top bar, the main pane and the calendar. **Window
and menu opacity** is everything that floats over that layout: the compose window, dialogs and
menus.

They are separate because a floating surface has one more layer behind it than a panel does. A menu
sits on a panel that is already letting the background through, and the two translucencies multiply
— at the same setting on both, a tenth of the picture behind them survives both layers and lands in
the middle of the text. So window and menu opacity starts fully solid and will not go below 0.5,
however far the panels are taken down. Menus and dropdowns have always been drawn solid for this
reason; the difference now is that it is a value you can change rather than a rule you cannot.

Each numeric control is bounded, so a value typed or imported from outside the sliders is clamped
rather than honoured: panel opacity between 0.15 and 1, window and menu opacity between 0.5 and 1,
blur between 0 and 60 pixels, corner radius between 0 and 2 rem, background dimming between 0 and
0.7, and the text scale between 0.875 and 1.25.

The accent colour has to be a six-digit hex value with a leading `#`. Anything else falls back to
the default rather than being stored, and the same is true of the three text colours and the main
pane tint, which become "unset".

## Backgrounds

Four kinds: the **theme's own**, a **flat colour** you pick, one of **eight supplied images**, or an
**upload** of your own.

**Upload image** accepts JPEG, PNG and WebP. The file is stored per user, and uploading a new one
deletes the previous one — there is no gallery of past backgrounds.

All four apply the moment you choose them, and apply exactly what a reload would apply. There is no
step where the setting has saved and the screen has not caught up.

Choosing anything but the theme's own raises the panel opacity floor to 0.45 whatever the slider
says, in both the panels and the main pane. Below that, text on top of a photograph stops being
readable, and a legible interface is worth more than the last of the transparency. That floor travels
with the background too: going back to the theme default releases it there and then rather than on
the next reload.

## Export and import

**Export theme** downloads `plmail-theme.json`. **Import theme** takes one back. **Reset to
defaults** puts everything back where a new account starts.

The export carries the version, the theme, the layout, the logo (icon and colour), the accent, all
five glass numbers, the density and the three per-surface density overrides, the typeface and text scale, the background choice, the text colours and the main pane
settings. It deliberately does
**not** carry your uploaded background image: a filename on someone else's install means nothing, so
a custom background exports as **Theme default**. The same goes for a logo or a font of your own: the
export names the motif or the typeface underneath it.

Import checks the version and refuses a file that is not version 1. Anything in the payload that is
not a value plMail recognises is ignored rather than stored, and a layout in the file is applied
before the individual numbers, so an export written before a control existed still lands somewhere
sensible.

**Reset to defaults** gives you the look an administrator chose for new accounts, if they chose one
([Default look](admin.md#default-look)). It leaves your [custom CSS](#custom-css) alone.

## Custom CSS

**Settings → General → Custom CSS** takes CSS of your own, for the things no setting covers. It is
loaded after plMail's, on every page you see while signed in, and nobody else sees it: not the
people you share a mailbox with, and not visitors of your booking page or shared calendars. The
text of a mail is in a frame of its own and is not affected.

**The way back.** This page is always drawn without your CSS. If a rule hides something you need,
open `/settings/custom-css` and take it out.

**Copy for AI** puts what an AI needs to write the CSS on your clipboard: how plMail's CSS works,
your theme's variables and settings, the CSS you have now, and links to plMail's code on GitHub, at the
version you run. Paste it into an AI that can open links, say at the end what you would like changed,
and paste the answer back. Nothing from your mail or accounts is in it.

CSS here cannot load anything: `@import` and `url()` are refused, except `url(data:…)`. Your own
background picture is `var(--app-bg)`. The limit is 64 KB.

plMail's class names are not a promise. An update can rename one, and a rule that used it then does
nothing. Variables and `data-` attributes change least.

Exporting a theme leaves the CSS out, so nobody gets CSS they have not read with a theme. A config
backup carries it.

## Finding a setting

Settings is a tree of eight areas — Account, General, Mail accounts, Inbox, Reading & writing,
Calendar & contacts, Assistant & automation and Integrations — each with a few pages. The area of
the page you are on is open; the others fold away until you open them.

The field above the tree searches every page and every card on it. It matches headings and also
the words people use for a thing without knowing its name: **dark** finds **Theme**, **2fa** finds
two-factor authentication, **imap** finds app passwords and accounts. Case and accents do not
matter. A card found by such a word says which word it was.

**⌘K** on a Mac, **Ctrl+K** elsewhere, opens the same search from anywhere in plMail, unless you
put it on another key under **Keyboard shortcuts → Choose the keys**. **↑** and
**↓** move through the results and **Enter** opens one: the page loads and the card is outlined
for a moment so you can see where it is. While you are typing in a mail or a text box the
shortcut is left to the editor and the browser, so press it from anywhere else.

On a phone the tree sits behind one button at the top of Settings, which names the page you are
on; tap it to open the tree and the search.

Every page has an address of its own, `/settings/<page>`, so a page can be bookmarked or sent to
someone. Links to the older `/settings?section=…` addresses open the first page of Settings.

## Language

**Settings → General → Language & region** sets the language the interface is shown in. Your mail is left
exactly as it was written — nothing is translated, and nothing is rewritten.

plMail ships **English**, **Deutsch**, **Français**, **简体中文** (Simplified Chinese), **日本語**
(Japanese), **한국어** (Korean), **Nederlands** (Dutch), **Português (Portugal)** (European
Portuguese), **Русский** (Russian) and **Pirate English**. Changing it reloads the page rather than
patching it, because every string on screen has to be re-rendered.

The same section carries **Time zone**, which decides the clock times and dates you are shown. It
too rewrites nothing — the same instant is simply read on your own clock — and it can be left on the
server default.

Under it, **Clock** decides whether those times are written on a twelve- or a twenty-four-hour
clock: `2:30 pm` or `14:30`. It applies everywhere a time appears — the mail list, a thread, a
calendar chip, the agenda, the day grid's hour axis — because a setting honoured in most places and
not in one reads as a bug rather than as an option.

Its default is **Follow your language**, which is what everyone is on until they change it: German,
French, Simplified Chinese, Japanese, Korean, Dutch, Portuguese and Russian read 14:30, English reads
2:30 pm. That is a real state and not a value in disguise — leave it there and switching language
switches the clock with it. Choosing one of the two explicitly pins it, whatever the language later
becomes.

Below that, **Show the time** puts the current time somewhere you can see it while reading mail:

- **On the Happening Soon button in the topbar** — the default. The button then shows the time on
  every page, not only when something is coming up, and the panel it opens starts with the time
  and today's date. On a phone the time is left off: the phone shows its own.
- **Under the plMail name** — a small second line under the wordmark with the weekday and the time.
- **At the bottom of the sidebar** — a larger time, the date and the next thing coming up, which
  opens Happening Soon. Hidden when the sidebar is collapsed to its rail.
- **Nowhere** — the topbar as it was: the Happening Soon button only when something is coming up.

The time moves on by itself each minute and follows the timezone and clock format above.

## The installed app's window

plMail installed as an app in Chrome or Edge can do without the browser's title bar. Chrome shows a
small arrow button in the app's title bar (**Hide title bar**); press it once and the choice is kept.
plMail's own top bar then takes the title bar's place: it runs along the window's top edge, the
window's buttons sit inside it (on the left on a Mac, on the right on Windows and Linux), and its
empty space moves the window as the title bar did. The margin around the panels goes, so the top
bar, the sidebar and the content reach the window's edges; each keeps its size and the gaps between
them stay, and a corner that would sit halfway along the window's edge is square. The strips behind the window buttons take the top bar's colour. The same arrow
brings the title bar back.

## Where to read further

- [Mail](mail.md) — the lists and panes these settings paint.
- [Other clients](clients.md) — a third-party app has its own appearance; this is the web UI only.
- [Client development](../CLIENT_DEVELOPMENT.md) — the two-axis model, its semantic colour tokens,
  and how to reproduce them, for anyone building a client that should look like plMail.

## Things that bite

**A custom background does not survive an export.** It is excluded on purpose, since the file lives
on this install and a filename would not resolve anywhere else. An import of your own export
therefore leaves you on the theme default until you upload the image again.

**The opacity slider stops mattering under a photograph.** Anything below 0.45 is silently raised
while a non-theme background is in use — including a flat colour. The slider still moves; the
rendering does not follow it all the way down.

**Text size does not reach the compose window.** The editor keeps its own font and size on purpose,
because that size is formatting that ends up in the sent HTML. Making the interface larger will not
make the message you are writing larger, and it should not.

**Only density can differ between panes.** The sidebar, the message list and the reading pane each
get their own row height; opacity, blur, radius and the rest stay global. The list and the reading
pane are one painted surface, so there is nowhere for those to differ.

**Compact does not shrink rows on a phone.** Every pane holds its Comfortable height on a touch
device, so the setting looks as though it did nothing there. It did — on every pointer device you
use the same account from.

**Follow the theme treats the logo themes and the classic themes differently.** On one of the
thirty-two logo themes the icon wears the colourway of the same name. The seven classic themes have
no colourway of their own: there the pl mark falls back to **Berry**, and a motif falls back to its
own design — the same picture as **Original**. Nothing is broken when switching between the two
changes nothing on a classic theme.

**Picking a motif resets its colour to Original.** Even when the icon you left was on a colourway
you had chosen: a new icon arrives in its own design. The colourway you chose is still stored, so
**Choose independently** brings it straight back.

**Picking a layout overwrites the glass sliders.** That is what the layout control is — a preset for
those numbers. Set the layout first, then the numbers, not the other way round.

**A hex value that is not six digits is not an error, it is a fallback.** The accent silently
returns to the default and the three text colours silently become unset, so a typo looks like the
control having no effect.

**Import refuses anything that is not version 1.** There is no migration of older or newer files;
the answer is a rejection rather than a partial apply.

**Appearance is per user, not per device.** There is no way to have the dark theme on the phone and
the light one on the desktop except by choosing **System** and letting each device decide.
