<?php

declare(strict_types=1);

namespace App\Domain\Enum\Integration;

/**
 * An external service plMail connects to on a user's behalf — a file store, a
 * photo library, or a calendar server.
 *
 * It began as "a file or photo service plMail can attach from and save to", and
 * the docblock said so until CalDav arrived. What decides where a provider is
 * offered is kind(), not this sentence: a CalDAV server has nothing to attach
 * and must never appear in "Save to…", which is what ServiceKind exists to say.
 *
 * Every case is listed in both the admin and the user UI, implemented or not.
 * isImplemented() returning false renders the provider greyed with its setup
 * tutorial still readable, so the four unfinished ones stay visible instead of
 * living in a backlog — flipping one on means writing its driver and returning
 * true here, and nothing else in the UI has to change.
 *
 * The folder carries the context, so this is Integration\Provider rather than
 * IntegrationProvider. Alias it on import where it would collide with
 * Account\MailProvider.
 */
enum Provider: string
{
    case Nextcloud = 'nextcloud';

    /**
     * OpenCloud, the fork of ownCloud Infinite Scale (#476).
     *
     * Its own case rather than "Nextcloud, pointed elsewhere", although both
     * speak the same WebDAV: the credential is an app token minted under
     * OpenCloud's own sign-in, search is a REPORT rather than SEARCH, previews
     * come from the DAV path itself, and there is no CalDAV or CardDAV behind
     * the same address. Choosing Nextcloud for an OpenCloud server would fail at
     * the first search and offer calendars that are not there.
     *
     * camelCase like the other two-word values; slug() makes it open_cloud for
     * the tutorial partial.
     */
    case OpenCloud = 'openCloud';
    case Immich = 'immich';

    /**
     * Paperless-ngx, the self-hosted document archive.
     *
     * The one file service with no folders at all — it replaced them with tags
     * on purpose — so PaperlessDriver browses its tags as the container layer.
     * That is a decision about this service and lives in the driver; nothing
     * here needs to know, which is the point of ids being opaque.
     *
     * Named for the product rather than for "documents": Paperless-ngx is the
     * fork everybody actually runs, and a case called Paperless that turned out
     * to mean the abandoned original would be a support ticket a month.
     */
    case Paperless = 'paperless';
    case GoogleDrive = 'googleDrive';
    case GooglePhotos = 'googlePhotos';
    case OneDrive = 'oneDrive';
    case Dropbox = 'dropbox';

    /**
     * Any WebDAV file server that is not Nextcloud or OpenCloud: FileBrowser
     * Quantum, a Synology box, `rclone serve webdav`, Apache mod_dav (#547).
     *
     * A protocol rather than a product, like CalDav, and for the same reason:
     * there is no layout to know. The address the user types is the DAV
     * collection itself — https://host/dav/files/ on FileBrowser Quantum —
     * where the two products above put their files under a tree plMail builds
     * from the username. That one difference is why choosing Nextcloud for a
     * plain WebDAV server cannot work, and why this is not "Nextcloud without
     * the share link".
     *
     * Lower-case 'webdav' like 'caldav', so slug() and transKey() answer the
     * spelling a template name or a support ticket reaches for.
     */
    case WebDav = 'webdav';

    /**
     * Any RFC 4791 calendar server: Nextcloud, Radicale, Baïkal, Fastmail,
     * iCloud, a Synology box.
     *
     * The one case that is a protocol rather than a product, and named for the
     * protocol on purpose. There is no "Radicale" case and there will not be
     * one — the driver asks the server what it can do (supported-report-set,
     * current-user-privilege-set) instead of asking an enum which server this
     * is, so a CalDAV implementation nobody here has heard of works the day it
     * is pointed at.
     *
     * The value is lower-case 'caldav' rather than the camelCase the file
     * providers use, so slug() and transKey() answer 'caldav' — the spelling
     * everyone writing documentation, a template name or a support ticket will
     * reach for first.
     */
    case CalDav = 'caldav';

    /**
     * A published iCalendar file at an address — a holiday feed, a sports
     * fixture list, the "secret address in iCal format" Google and Outlook
     * offer for a calendar they will not let plMail write to.
     *
     * The second case that is a format rather than a product, and the only one
     * that is read-only by nature: the far end is a static file, so there is no
     * protocol to ask for permission with and nothing to push to. That is not a
     * limitation of the driver, it is what an ICS URL is, and
     * IcsUrlCalendarDriver hard-codes isReadOnly rather than probing for it.
     *
     * `webcal://` is the same thing under the scheme Apple registered for it;
     * IcsUrlNormaliser turns one into https before anything else sees it.
     */
    case Ics = 'ics';

    /**
     * Any RFC 6352 address-book server: Nextcloud, Radicale, Baïkal, Fastmail,
     * iCloud — usually the same box as the CalDAV one, on the same app
     * password.
     *
     * A connection of its own rather than a second job for a CalDav one. Some
     * servers carry only one of the two, a person may keep their contacts and
     * their calendars in different places, and "which calendars does this
     * connection mirror" is a question the calendar screens answer without
     * having to filter out address books. Lower-case 'carddav' for the same
     * reason CalDav is lower-case.
     */
    case CardDav = 'carddav';

    public function label(): string
    {
        return match ($this) {
            self::Nextcloud    => 'Nextcloud',
            self::OpenCloud    => 'OpenCloud',
            self::Immich       => 'Immich',
            self::Paperless    => 'Paperless-ngx',
            self::GoogleDrive  => 'Google Drive',
            self::GooglePhotos => 'Google Photos',
            self::OneDrive     => 'OneDrive',
            self::Dropbox      => 'Dropbox',
            self::WebDav       => 'WebDAV',
            self::CalDav       => 'CalDAV',
            self::Ics          => 'Calendar feed',
            self::CardDav      => 'CardDAV',
        };
    }

    /** FontAwesome class for the provider's mark. */
    public function icon(): string
    {
        return match ($this) {
            self::Nextcloud    => 'fa-solid fa-cloud',
            // Not the same cloud as Nextcloud: someone moving from one to the
            // other may have both connected for a while, side by side.
            self::OpenCloud    => 'fa-solid fa-cloud-arrow-up',
            self::Immich       => 'fa-solid fa-images',
            // An archive box rather than a document glyph: the settings list
            // puts every service in one column, and a single sheet of paper
            // beside a cloud and a photo stack says "a file", which is what all
            // three hold. What distinguishes this one is that it is the filed,
            // sorted, searchable pile.
            self::Paperless    => 'fa-solid fa-box-archive',
            self::GoogleDrive  => 'fa-brands fa-google-drive',
            self::GooglePhotos => 'fa-solid fa-photo-film',
            self::OneDrive     => 'fa-brands fa-microsoft',
            self::Dropbox      => 'fa-brands fa-dropbox',
            // No brand mark for a protocol, as with CalDAV; a server is what
            // the user is pointing at, usually one in their own cupboard.
            self::WebDav       => 'fa-solid fa-server',
            // No brand mark exists for a protocol, so it takes the same
            // calendar glyph the calendar UI uses for a mirrored list.
            self::CalDav       => 'fa-solid fa-calendar-days',
            // Deliberately not the same glyph as CalDAV, although both are
            // calendars: the two sit in one list on the settings screen and a
            // shared mark would make "which of these can I edit?" unanswerable
            // at a glance. A feed is a subscription, so it takes the feed mark.
            self::Ics          => 'fa-solid fa-rss',
            self::CardDav      => 'fa-solid fa-address-book',
        };
    }

    /**
     * Which part of the application offers this service.
     *
     * Exhaustive, and every list that walks Provider::cases() filters on it.
     * Without that a calendar connection shows up in the file picker and in
     * "Save to…", which is how it would be found: by a user trying to attach
     * a photo from their CalDAV server.
     */
    public function kind(): ServiceKind
    {
        return match ($this) {
            self::Nextcloud,
            self::OpenCloud,
            self::Immich,
            self::Paperless,
            self::GoogleDrive,
            self::GooglePhotos,
            self::OneDrive,
            self::Dropbox,
            self::WebDav  => ServiceKind::Files,
            self::CalDav,
            self::Ics     => ServiceKind::Calendar,
            self::CardDav => ServiceKind::Contacts,
        };
    }

    /**
     * Whether Settings → Calendars lists this connection to find calendars on.
     *
     * Not the same question as kind(). Nextcloud is a file service — it stays
     * in the file picker and in "Save to…" — and the same connection, with the
     * same app password, also serves CalDAV under /remote.php/dav. One
     * connection gives a person their files and their calendars (#158), so a
     * calendar list built from kind() alone would ask for the address and the
     * password a second time.
     *
     * Exhaustive for the same reason as kind(): a provider added later must
     * say whether it carries calendars rather than inherit an answer.
     */
    public function offersCalendars(): bool
    {
        return match ($this) {
            self::Nextcloud,
            self::CalDav,
            self::Ics          => true,
            // OpenCloud serves files only: there is no CalDAV behind its DAV
            // root. An install that adds a calendar server beside it is a
            // CalDAV connection like any other.
            self::OpenCloud,
            self::Immich,
            self::Paperless,
            self::GoogleDrive,
            self::GooglePhotos,
            self::OneDrive,
            self::Dropbox,
            // A plain file server: whatever else runs on the same box is not
            // reachable through this address, and guessing at it would
            // offer calendars that are not there.
            self::WebDav,
            self::CardDav      => false,
        };
    }

    /**
     * Whether Settings → Contacts lists this connection to find address books
     * on: CardDAV, and Nextcloud for the same reason it offers calendars — one
     * app password reaches files, calendars and contacts (#158).
     */
    public function offersAddressBooks(): bool
    {
        return match ($this) {
            self::Nextcloud,
            self::CardDav      => true,
            self::OpenCloud,
            self::Immich,
            self::Paperless,
            self::GoogleDrive,
            self::GooglePhotos,
            self::OneDrive,
            self::Dropbox,
            self::WebDav,
            self::CalDav,
            self::Ics          => false,
        };
    }

    /**
     * Exhaustive, with no `default` arm — and that is the point rather than a
     * style preference. It used to fall through to OAuth2, so a provider added
     * later claimed an OAuth flow it had no endpoints for and failed at connect
     * time instead of at compile time.
     */
    public function authKind(): AuthKind
    {
        return match ($this) {
            self::Nextcloud,
            // An app token from OpenCloud's auth-app service, sent as HTTP
            // Basic with the username — the same shape as a Nextcloud app
            // password, minted under whatever sign-in OpenCloud uses (OIDC).
            self::OpenCloud,
            self::Immich,
            // Paperless mints per-user API tokens under the user's own profile,
            // the same shape as an Immich key — and it is self-hosted, which is
            // the half of this answer needsBaseUrl() reads.
            self::Paperless,
            // Every CalDAV server worth connecting to takes an app-specific
            // password (iCloud and Fastmail require one; Nextcloud and Baïkal
            // offer one), and the protocol's own answer is HTTP Basic. OAuth
            // over CalDAV exists only at Google, and Google's calendars come
            // in through the mail grant instead.
            self::CalDav => AuthKind::AppPassword,
            // HTTP Basic is the one authentication every WebDAV server
            // speaks. FileBrowser Quantum takes an API token as the password
            // and ignores the username, which is why the connect form leaves
            // the username optional for this provider only.
            self::WebDav => AuthKind::AppPassword,
            // The same answer as CalDAV, for the same reason, and usually for
            // the same server.
            self::CardDav => AuthKind::AppPassword,
            // AppPassword although a feed asks for no password, and the reason
            // is what this enum actually decides: needsBaseUrl() is derived
            // from it, and the feed URL is the one thing a user must supply and
            // the one thing IntegrationUrlValidator must be given the chance to
            // refuse. A third AuthKind case saying "no credential" would be
            // honester by a word and would cost every form, every admin
            // template and every `settings.integrations.auth.*` key a branch
            // for a distinction only this line makes.
            //
            // For a published calendar the address IS the credential — Google
            // and Outlook both call theirs a secret address — which is why the
            // connect form warns that anyone holding it can read the calendar,
            // and why nothing renders it back once it is stored.
            self::Ics    => AuthKind::AppPassword,
            self::GoogleDrive,
            self::GooglePhotos,
            self::OneDrive,
            self::Dropbox => AuthKind::OAuth2,
        };
    }

    /**
     * Declared for every provider, including the unimplemented ones, so the
     * admin tutorial can state honestly what connecting will buy.
     *
     * Immich, Google Photos and Paperless are absent from ShareLink, for two
     * different reasons that happen to end in the same place. The photo
     * libraries cannot expose a per-asset public URL without creating a shared
     * album; Paperless can share a document, but only through a permissioned
     * feature with its own expiry and its own audit trail. Either way, minting
     * one is a heavier side effect than attaching a file should have.
     *
     * Exhaustive on purpose. The `default` arm this used to carry handed the
     * full file capability set to any case that had not been thought about —
     * so a provider that could not upload at all still appeared in "Save to…",
     * and only said so once a user had picked it.
     *
     * @return list<Capability>
     */
    public function capabilities(): array
    {
        return match ($this) {
            // Immich's search is CLIP smart search over the whole library, and
            // it is the only provider that also summarises a timeline.
            self::Immich => [
                Capability::Browse,
                Capability::Download,
                Capability::Upload,
                Capability::Thumbnail,
                Capability::Search,
                Capability::Timeline,
            ],
            // Everything a file store does except a share link. Paperless's own
            // sharing is a separate permissioned feature, and "attach this" must
            // not quietly publish a document — so the picker offers a copy only.
            self::Paperless => [
                Capability::Browse,
                Capability::Download,
                Capability::Upload,
                Capability::Thumbnail,
                Capability::Search,
            ],
            // Google Photos is the one without search: its Library API offers
            // no text search over media, only album and date filters.
            self::GooglePhotos => [
                Capability::Browse,
                Capability::Download,
                Capability::Upload,
                Capability::Thumbnail,
            ],
            // OpenCloud has all of them, with one caveat the tutorial states:
            // by default it refuses a public link without a password, and
            // plMail does not invent one, so links need that policy off.
            self::Nextcloud,
            self::OpenCloud,
            self::GoogleDrive,
            self::OneDrive,
            self::Dropbox => [
                Capability::Browse,
                Capability::Download,
                Capability::Upload,
                Capability::ShareLink,
                Capability::Thumbnail,
                Capability::Search,
            ],
            // Plain WebDAV has nothing past the file verbs. There is no public
            // link in the protocol — a server that has one invents its own
            // API for it — and no preview either, so the picker falls back to
            // a file icon. No search: RFC 5323 SEARCH is optional and most of
            // these servers (FileBrowser Quantum, rclone, mod_dav) do not
            // implement it, so a search box would fail more often than not.
            self::WebDav => [
                Capability::Browse,
                Capability::Download,
                Capability::Upload,
            ],
            // Empty because a CalDAV connection holds no files, not because
            // nobody has filled it in. Capability is the file vocabulary
            // throughout — Browse, Download, Upload, ShareLink, Thumbnail — and
            // there is no honest answer to "can this be browsed in the picker"
            // other than no. What a calendar connection can do is asked of the
            // server itself, per collection, at sync time.
            self::CalDav,
            self::Ics,
            self::CardDav => [],
        };
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    /**
     * The providers one part of the application should offer.
     *
     * Here rather than in each controller so the file lists and the calendar
     * lists cannot drift: adding a service means giving it a kind, and it
     * appears in exactly one of them.
     *
     * @return list<self>
     */
    public static function of(ServiceKind $kind): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $provider): bool => $kind === $provider->kind(),
        ));
    }

    /**
     * Whether a driver exists. False renders the provider as a stub.
     *
     * Every case is listed rather than returning true outright: a provider
     * added later must default to "no driver" and show as a stub, not claim to
     * work and fail at the registry after the user has already authorised.
     */
    public function isImplemented(): bool
    {
        return match ($this) {
            // Self-hosted first, then the registered ones, which is also the
            // order an admin meets them in.
            self::Nextcloud,
            self::OpenCloud,
            self::Immich,
            self::Paperless,
            self::WebDav,
            self::CalDav,
            self::Ics,
            self::CardDav,
            self::GoogleDrive,
            self::GooglePhotos,
            self::OneDrive,
            self::Dropbox => true,
            default       => false,
        };
    }

    /**
     * OAuth scopes to request, empty for app-password providers.
     *
     * Google Drive asks for the full `drive` scope rather than `drive.file`.
     * drive.file only ever sees files the app itself created or the user picked
     * through Google's own client-side Picker, so a server-rendered browser
     * would show an empty Drive — and a share link needs write access to the
     * file being shared, which drive.file cannot grant for a file we did not
     * create. Both are restricted scopes requiring Google verification; the
     * tutorial says so.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return match ($this) {
            self::GoogleDrive => [
                'https://www.googleapis.com/auth/drive',
            ],
            self::GooglePhotos => [
                // readonly is what makes an existing library browsable; see
                // GooglePhotosDriver for why a new app may not be granted it.
                'https://www.googleapis.com/auth/photoslibrary.readonly',
                'https://www.googleapis.com/auth/photoslibrary.appendonly',
            ],
            self::OneDrive => [
                'Files.ReadWrite',
                'offline_access',
            ],
            self::Dropbox => [
                'files.metadata.read',
                'files.content.read',
                'files.content.write',
                'sharing.write',
            ],
            default => [],
        };
    }

    /**
     * Everything that was asked for and not given.
     *
     * The same question the mail providers answer, for the same reason: a
     * service can grant part of what was requested and hand back a token that
     * works perfectly for the part it granted. Google's consent screen ticks
     * restricted scopes individually, and Google Photos in particular may
     * refuse `photoslibrary.readonly` to an unverified app while granting
     * `appendonly` — leaving a library that cannot be browsed and a save that
     * works, with nothing anywhere saying which half is missing.
     *
     * `offline_access` is excluded: it asks for a refresh token rather than for
     * access to anything, and Microsoft does not echo it. Counting it reported
     * a shortfall on every OneDrive connection that was completely fine — the
     * same false positive the mail side had to unpick.
     *
     * @param string|null $granted the `scope` value from the token response
     *
     * @return list<string>|null the requested scopes that were withheld, or
     *                           null when there is nothing to judge
     */
    public function missingScopes(?string $granted): ?array
    {
        if (null === $granted || '' === trim($granted)) {
            return null;
        }

        $held    = array_map($this->normaliseScope(...), explode(' ', trim($granted)));
        $missing = [];

        foreach ($this->scopes() as $wanted) {
            if ('offline_access' === $wanted) {
                continue;
            }

            if (false === in_array($this->normaliseScope($wanted), $held, true)) {
                $missing[] = $wanted;
            }
        }

        return $missing;
    }

    /**
     * One spelling of a scope, so two spellings of the same one compare equal.
     *
     * Microsoft accepts `https://graph.microsoft.com/Files.ReadWrite` and
     * answers with a bare `Files.ReadWrite`, in whatever case it likes. The
     * host prefix is stripped and nothing else — trimming to the last path
     * segment would collapse Google's `photoslibrary.readonly` and
     * `photoslibrary.appendonly` into neighbours of each other, which is
     * exactly the distinction that matters for Photos.
     */
    private function normaliseScope(string $scope): string
    {
        $bare = preg_replace('#^https?://[^/]+/#i', '', trim($scope)) ?? $scope;

        return strtolower(rtrim($bare, '/'));
    }

    /**
     * Extra authorization-URL parameters, per provider quirk.
     *
     * @return array<string,string>
     */
    public function authorizationUrlOptions(): array
    {
        return match ($this) {
            // Without both of these Google issues a refresh token only on the
            // very first consent, so a reconnect leaves us unable to refresh.
            self::GoogleDrive, self::GooglePhotos => [
                'access_type' => 'offline',
                'prompt'      => 'consent',
            ],
            // Dropbox's equivalent: without it every token is short-lived and
            // there is no refresh token at all.
            self::Dropbox => [
                'token_access_type' => 'offline',
            ],
            // Without it Microsoft signs in whichever account the browser is
            // already using, with no way to pick another (#1334).
            self::OneDrive => [
                'prompt' => 'select_account',
            ],
            default => [],
        };
    }

    /**
     * Authorize / token / resource-owner endpoints for providers built on
     * league's GenericProvider. Null where a dedicated provider class knows
     * its own endpoints (Google, Azure).
     *
     * @return array{urlAuthorize:string,urlAccessToken:string,urlResourceOwnerDetails:string}|null
     */
    public function oauthEndpoints(): ?array
    {
        return match ($this) {
            self::Dropbox => [
                'urlAuthorize'            => 'https://www.dropbox.com/oauth2/authorize',
                'urlAccessToken'          => 'https://api.dropboxapi.com/oauth2/token',
                'urlResourceOwnerDetails' => 'https://api.dropboxapi.com/2/users/get_current_account',
            ],
            default => null,
        };
    }

    /**
     * Whether the user has to supply the server address. Self-hosted services
     * have no canonical host; the SaaS ones do and must never be pointed
     * somewhere else.
     */
    public function needsBaseUrl(): bool
    {
        return AuthKind::AppPassword === $this->authKind();
    }

    /**
     * Whether this holds photos rather than files.
     *
     * Decides how the picker renders: a grid of previews for a photo library,
     * a list of names for a file store. The distinction is real rather than
     * cosmetic — nobody recognises a photo by reading "IMG_4821.jpg", and
     * nobody picks a spreadsheet out of a wall of thumbnails.
     */
    public function isMediaLibrary(): bool
    {
        return match ($this) {
            self::Immich, self::GooglePhotos => true,
            default                         => false,
        };
    }

    /**
     * What a save is filed into — a folder, an album or a tag.
     *
     * Not derived from isMediaLibrary(): that is about what the service holds,
     * this is about the shape of the containers, and a document archive has
     * the second without the first.
     */
    public function destinationKind(): DestinationKind
    {
        return match ($this) {
            self::Immich, self::GooglePhotos => DestinationKind::Album,
            self::Paperless                  => DestinationKind::Tag,
            default                          => DestinationKind::Folder,
        };
    }

    /**
     * Whether a "Save to…" of this content type could possibly land.
     *
     * A photo library (Immich, Google Photos) ingests images and videos and
     * nothing else — its API rejects a PDF outright — so offering "Save to
     * Immich" for a document is a button that is guaranteed to fail. Gating it
     * here, off the same media-library flag the picker already renders from,
     * keeps that decision with the taxonomy rather than in the template.
     *
     * A file store takes anything, so it answers true unconditionally,
     * including for a part whose type is unknown: a null or empty mime is
     * "we could not tell", and the safe reading of that is general storage,
     * never a photo library that would reject most of what "unknown" turns out
     * to be.
     */
    public function acceptsMime(?string $mime): bool
    {
        if (false === $this->isMediaLibrary()) {
            return true;
        }

        if (null === $mime || '' === $mime) {
            return false;
        }

        return str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/');
    }

    /**
     * This provider's segment in its translation keys — the `nextcloud` in
     * "settings.integrations.provider.nextcloud.help" — not a whole key.
     */
    public function transKey(): string
    {
        return $this->value;
    }

    /**
     * snake_case form, for filenames — the tutorial partials are included by
     * this rather than by a match arm, so adding a provider is a new template
     * and nothing else.
     */
    public function slug(): string
    {
        return strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $this->value));
    }

    /** @return list<self> */
    public static function implemented(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $provider): bool => $provider->isImplemented(),
        ));
    }
}
