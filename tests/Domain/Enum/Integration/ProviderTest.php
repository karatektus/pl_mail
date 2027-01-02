<?php

declare(strict_types=1);

namespace App\Tests\Domain\Enum\Integration;

use App\Domain\Enum\Integration\AuthKind;
use App\Domain\Enum\Integration\Capability;
use App\Domain\Enum\Integration\DestinationKind;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Enum\Integration\ServiceKind;
use App\Domain\Interface\CalendarSyncDriverInterface;
use App\Domain\Interface\IntegrationDriverInterface;
use App\Domain\Interface\SearchableDriverInterface;
use App\Domain\Interface\TimelineDriverInterface;
use App\Domain\Interface\VerifiableDriverInterface;
use App\Service\AddressBook\CardDav\CardDavDriver;
use App\Service\Calendar\Sync\CalDav\CalDavCalendarDriver;
use App\Service\Calendar\Sync\IcsUrl\IcsUrlCalendarDriver;
use App\Service\Integration\Driver\DropboxDriver;
use App\Service\Integration\Driver\GoogleDriveDriver;
use App\Service\Integration\Driver\GooglePhotosDriver;
use App\Service\Integration\Driver\ImmichDriver;
use App\Service\Integration\Driver\NextcloudDriver;
use App\Service\Integration\Driver\OpenCloudDriver;
use App\Service\Integration\Driver\OneDriveDriver;
use App\Service\Integration\Driver\PaperlessDriver;
use App\Service\Integration\Driver\WebDavDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the provider table.
 *
 * Every one of these facts is load-bearing somewhere in the UI, and all of
 * them are the kind of thing a later edit could flip without any test failing
 * — a provider quietly claiming ShareLink would make the compose picker offer
 * "insert link" and then hand the user nothing back.
 *
 * Most of them are asked of the **file** providers rather than of every case,
 * and that scoping is the subject of a claim in its own right: a calendar
 * connection is on this enum and must never be in a file list. Where a check
 * walks Provider::of(ServiceKind::Files), the reason is that the thing it
 * checks — a capability, a picker driver, a tutorial partial — belongs to the
 * file picker, and asking it of CalDAV would be asserting that a calendar
 * server can be browsed for attachments.
 */
final class ProviderTest extends TestCase
{
    public function testEveryProviderIsImplemented(): void
    {
        self::assertSame(Provider::cases(), Provider::implemented());
        self::assertCount(12, Provider::cases());
    }

    /**
     * A calendar connection is on this enum, and everything that offers files
     * has to filter it out.
     *
     * The kind is what does that filtering, so it is what this pins. Inferring
     * it from an empty capability list instead would be true today and quietly
     * wrong the first time a calendar service also served files.
     */
    public function testTheCalendarProvidersAreNotOfferedAsFileServices(): void
    {
        // Both of them, and by kind rather than by case: an ICS address is the
        // second calendar provider and the first that is a *format* rather than
        // a protocol, so "there is exactly one calendar provider" was never the
        // rule and pinning it as one would fail the next time somebody adds a
        // third.
        foreach ([Provider::CalDav, Provider::Ics] as $provider) {
            self::assertSame(ServiceKind::Calendar, $provider->kind());
            self::assertNotContains($provider, Provider::of(ServiceKind::Files));
            self::assertSame([], $provider->capabilities(), $provider->value . ' holds no files');

            foreach (Capability::cases() as $capability) {
                self::assertFalse($provider->supports($capability), $capability->value . ' is a file capability');
            }
        }
    }

    /**
     * Nextcloud stays a file service and also carries calendars (#158).
     *
     * Two answers that a single kind() could not give: the files connection is
     * where its calendars come from, so it is listed in Settings → Calendars
     * without becoming something the file picker filters out.
     */
    public function testNextcloudCarriesCalendarsWithoutLeavingTheFileServices(): void
    {
        self::assertSame(ServiceKind::Files, Provider::Nextcloud->kind());
        self::assertContains(Provider::Nextcloud, Provider::of(ServiceKind::Files));
        self::assertTrue(Provider::Nextcloud->offersCalendars());

        foreach (Provider::of(ServiceKind::Calendar) as $provider) {
            self::assertTrue($provider->offersCalendars(), $provider->value . ' is a calendar service');
        }

        foreach ([Provider::Immich, Provider::Paperless, Provider::GoogleDrive, Provider::GooglePhotos, Provider::OneDrive, Provider::Dropbox, Provider::WebDav, Provider::CardDav] as $provider) {
            self::assertFalse($provider->offersCalendars(), $provider->value . ' has no calendars to offer');
        }
    }

    /** The same connection carries the address books, beside CardDAV's own. */
    public function testNextcloudAndCardDavOfferAddressBooksAndNothingElseDoes(): void
    {
        foreach (Provider::cases() as $provider) {
            self::assertSame(
                in_array($provider, [Provider::Nextcloud, Provider::CardDav], true),
                $provider->offersAddressBooks(),
                $provider->value,
            );
        }

        // Exhaustive: every case answers offersCalendars() without an
        // UnhandledMatchError, since the calendar lister asks it of all of them.
        self::assertCount(
            count(Provider::cases()),
            array_map(static fn (Provider $provider): bool => $provider->offersCalendars(), Provider::cases()),
        );
    }

    /**
     * The calendar provider's driver implements the two calendar interfaces and
     * emphatically not the file one.
     *
     * IntegrationDriverInterface is file-coupled in every method — list,
     * download, upload, shareLink, thumbnail. A calendar driver implementing it
     * would be five throwing stubs, and worse, it would be tagged into the file
     * driver registry and reachable from the picker.
     */
    public function testTheCalendarProvidersHaveCalendarDriversAndNotFileOnes(): void
    {
        foreach ([CalDavCalendarDriver::class, IcsUrlCalendarDriver::class] as $driver) {
            $implements = class_implements($driver) ?: [];

            self::assertContains(CalendarSyncDriverInterface::class, $implements, $driver);
            self::assertContains(VerifiableDriverInterface::class, $implements, 'the connect and test paths need verify()');
            self::assertNotContains(IntegrationDriverInterface::class, $implements, 'a calendar connection holds no files');
        }
    }

    /**
     * The address-book provider is neither a file service nor a calendar one:
     * it must not reach the picker, and it must not appear on the calendar
     * screens, which list connections by kind.
     */
    public function testTheContactsProviderIsOfferedOnlyAsContacts(): void
    {
        self::assertSame(ServiceKind::Contacts, Provider::CardDav->kind());
        self::assertSame([Provider::CardDav], Provider::of(ServiceKind::Contacts));
        self::assertNotContains(Provider::CardDav, Provider::of(ServiceKind::Files));
        self::assertNotContains(Provider::CardDav, Provider::of(ServiceKind::Calendar));
        self::assertSame([], Provider::CardDav->capabilities());

        $implements = class_implements(CardDavDriver::class) ?: [];

        self::assertContains(VerifiableDriverInterface::class, $implements, 'the connect and test paths need verify()');
        self::assertNotContains(IntegrationDriverInterface::class, $implements, 'an address book holds no files');
        self::assertNotContains(CalendarSyncDriverInterface::class, $implements, 'an address book is not a calendar');
    }

    /**
     * Every file provider needs a driver class implementing the interface.
     * Whether it actually claims its provider is asserted in that driver's own
     * test; this is the cheap check that nobody added a case without a driver,
     * which would only surface at run time — after the user had already
     * authorised.
     */
    public function testEveryFileProviderHasADriverClass(): void
    {
        // Keyed by backing value: an enum instance cannot be an array key.
        $drivers = [
            'nextcloud'    => 'NextcloudDriver',
            'openCloud'    => 'OpenCloudDriver',
            'immich'       => 'ImmichDriver',
            'paperless'    => 'PaperlessDriver',
            'googleDrive'  => 'GoogleDriveDriver',
            'googlePhotos' => 'GooglePhotosDriver',
            'oneDrive'     => 'OneDriveDriver',
            'dropbox'      => 'DropboxDriver',
            'webdav'       => 'WebDavDriver',
        ];

        self::assertSame(
            array_map(static fn (Provider $p): string => $p->value, Provider::of(ServiceKind::Files)),
            array_keys($drivers),
            'a file provider has no driver mapped',
        );

        foreach ($drivers as $shortName) {
            $class = 'App\\Service\\Integration\\Driver\\'.$shortName;

            // class_implements() is false for a class that does not exist, so
            // this one assertion covers "missing" as well as "not a driver".
            self::assertContains(
                IntegrationDriverInterface::class,
                class_implements($class) ?: [],
                $class.' is missing or is not a driver',
            );
        }
    }

    /**
     * Exactly the services that cannot mint a per-file public URL cheaply lack
     * ShareLink, and every general file store has it.
     *
     * This used to be called "only photo services lack share links", and that
     * premise is now wrong — Paperless-ngx is a document archive and also lacks
     * one. Restated rather than relaxed, because the claim was never really
     * about photos: it is that a provider declares ShareLink only when handing
     * back a URL costs no more than attaching a copy would. A photo library
     * cannot produce one at all without creating a shared album; Paperless can
     * share a document, but only through a permissioned feature with its own
     * expiry, and publishing a filed document is a much bigger act than
     * attaching one to a mail. A provider quietly gaining the capability would
     * make the picker offer "insert link" and then hand the user nothing back,
     * which is what this exists to catch.
     */
    public function testShareLinkIsDeclaredOnlyWhereOneCanBeMintedCheaply(): void
    {
        self::assertFalse(Provider::Immich->supports(Capability::ShareLink));
        self::assertFalse(Provider::GooglePhotos->supports(Capability::ShareLink));
        self::assertFalse(Provider::Paperless->supports(Capability::ShareLink));
        // Not cheap or expensive but absent: WebDAV has no public link at all.
        self::assertFalse(Provider::WebDav->supports(Capability::ShareLink));

        self::assertTrue(Provider::Nextcloud->supports(Capability::ShareLink));
        self::assertTrue(Provider::OpenCloud->supports(Capability::ShareLink));
        self::assertTrue(Provider::GoogleDrive->supports(Capability::ShareLink));
        self::assertTrue(Provider::OneDrive->supports(Capability::ShareLink));
        self::assertTrue(Provider::Dropbox->supports(Capability::ShareLink));

        // Both directions, so the set stays closed: a provider added later is
        // either listed above or fails here, rather than slipping in with
        // whatever its capability arm happened to say.
        self::assertCount(
            9,
            Provider::of(ServiceKind::Files),
            'a file provider was added without deciding whether it can share',
        );
    }

    /**
     * Every file provider searches except Google Photos, whose Library API
     * offers no text search over media. Timeline stays Immich-only.
     *
     * Each capability is paired with an optional interface, so a provider
     * claiming one without implementing it would draw a search box or a date bar
     * that then failed at the driver.
     */
    public function testSearchAndTimelineMatchTheirInterfaces(): void
    {
        $drivers = [
            'nextcloud'    => NextcloudDriver::class,
            'openCloud'    => OpenCloudDriver::class,
            'immich'       => ImmichDriver::class,
            'paperless'    => PaperlessDriver::class,
            'googleDrive'  => GoogleDriveDriver::class,
            'googlePhotos' => GooglePhotosDriver::class,
            'oneDrive'     => OneDriveDriver::class,
            'dropbox'      => DropboxDriver::class,
            'webdav'       => WebDavDriver::class,
        ];

        foreach (Provider::of(ServiceKind::Files) as $provider) {
            $implements = class_implements($drivers[$provider->value]) ?: [];

            self::assertSame(
                false === in_array($provider, [Provider::GooglePhotos, Provider::WebDav], true),
                $provider->supports(Capability::Search),
                $provider->value.' search capability',
            );
            self::assertSame(
                $provider->supports(Capability::Search),
                in_array(SearchableDriverInterface::class, $implements, true),
                $provider->value.' claims search without implementing it, or the reverse',
            );

            self::assertSame(
                Provider::Immich === $provider,
                $provider->supports(Capability::Timeline),
                $provider->value.' timeline capability',
            );
            self::assertSame(
                $provider->supports(Capability::Timeline),
                in_array(TimelineDriverInterface::class, $implements, true),
                $provider->value.' claims a timeline without implementing it, or the reverse',
            );
        }
    }

    /**
     * Browse, download and upload are what makes something a file service.
     * Previews are not: plain WebDAV (#547) has none, and the picker draws a
     * file icon for it — so it is the one exception, named here so a second
     * one has to be argued for rather than slipping through.
     */
    public function testEveryFileProviderCanBrowseDownloadUploadAndPreview(): void
    {
        foreach (Provider::of(ServiceKind::Files) as $provider) {
            foreach ([Capability::Browse, Capability::Download, Capability::Upload] as $capability) {
                self::assertTrue(
                    $provider->supports($capability),
                    sprintf('%s should support %s', $provider->value, $capability->value),
                );
            }

            self::assertSame(
                Provider::WebDav !== $provider,
                $provider->supports(Capability::Thumbnail),
                $provider->value.' preview capability',
            );
        }
    }

    public function testSelfHostedProvidersUseAppPasswordsAndNeedAnAddress(): void
    {
        // CalDAV belongs here for the same reason and one more: it is a
        // protocol rather than a product, so there is no canonical host to
        // point at even in principle. An ICS subscription belongs here because
        // the address is the whole connection — it asks for no password at all,
        // and AuthKind is what makes needsBaseUrl() true so the address is
        // validated. See Provider::authKind(), which says why that is not a
        // third AuthKind case.
        foreach ([Provider::Nextcloud, Provider::OpenCloud, Provider::Immich, Provider::Paperless, Provider::WebDav, Provider::CalDav, Provider::Ics, Provider::CardDav] as $provider) {
            self::assertSame(AuthKind::AppPassword, $provider->authKind());
            self::assertTrue($provider->needsBaseUrl(), 'a self-hosted service has no canonical host');
            self::assertSame([], $provider->scopes(), 'an app-password provider asks for no OAuth scopes');
            self::assertNull($provider->oauthEndpoints());
        }
    }

    public function testSaasProvidersUseOauthAndHaveAFixedAddress(): void
    {
        foreach ([Provider::GoogleDrive, Provider::GooglePhotos, Provider::OneDrive, Provider::Dropbox] as $provider) {
            self::assertSame(AuthKind::OAuth2, $provider->authKind());
            self::assertFalse($provider->needsBaseUrl(), 'a SaaS host must not be user-settable');
        }
    }

    /** Microsoft signs in the browser's current account unless asked to let the user pick (#1334). */
    public function testOneDriveLetsTheUserPickTheMicrosoftAccount(): void
    {
        self::assertSame(['prompt' => 'select_account'], Provider::OneDrive->authorizationUrlOptions());
    }

    /**
     * The tutorial partials are included by slug, so a wrong one is a silently
     * missing tutorial rather than an error.
     */
    public function testSlugsAreSnakeCase(): void
    {
        self::assertSame('nextcloud', Provider::Nextcloud->slug());
        self::assertSame('open_cloud', Provider::OpenCloud->slug());
        self::assertSame('immich', Provider::Immich->slug());
        self::assertSame('paperless', Provider::Paperless->slug());
        self::assertSame('google_drive', Provider::GoogleDrive->slug());
        self::assertSame('google_photos', Provider::GooglePhotos->slug());
        self::assertSame('one_drive', Provider::OneDrive->slug());
        self::assertSame('dropbox', Provider::Dropbox->slug());

        // Not "cal_dav": the case value is lower-case for exactly this reason,
        // so the slug, the translation key and anything named after the
        // provider all read the way a person writing about CalDAV would spell
        // it.
        self::assertSame('caldav', Provider::CalDav->slug());
        self::assertSame('caldav', Provider::CalDav->transKey());
        self::assertSame('carddav', Provider::CardDav->slug());
        self::assertSame('carddav', Provider::CardDav->transKey());
        self::assertSame('webdav', Provider::WebDav->slug());
        self::assertSame('webdav', Provider::WebDav->transKey());
    }

    /**
     * The tutorials are the file-picker ones: what an admin has to register at
     * Google, Dropbox or Microsoft before anybody can connect. CalDAV needs no
     * application-side registration at all — the user brings a URL and an app
     * password — so there is nothing to walk an admin through, and the aside
     * that renders these includes them with `ignore missing`.
     */
    public function testEveryFileProviderHasATutorialTemplate(): void
    {
        foreach (Provider::of(ServiceKind::Files) as $provider) {
            self::assertFileExists(
                sprintf(
                    '%s/templates/admin/integrations/tutorial/_%s.html.twig',
                    dirname(__DIR__, 4),
                    $provider->slug(),
                ),
            );
        }
    }

    /**
     * The gate that decides which providers a given attachment's "Save to…"
     * offers. A photo library takes only images and videos — its API rejects a
     * PDF outright — so it must not be offered for anything else; a file store
     * takes everything, including a part whose type could not be read.
     *
     * The whole matrix, because the interesting cases are the boundaries: an
     * "image" prefix that is not really an image type, a video, an unknown
     * mime, and the empty string a part with no declared type carries.
     *
     */
    #[DataProvider('mimeGatingMatrix')]
    public function testAcceptsMimeGatesPhotoLibrariesToImagesAndVideos(
        Provider $provider,
        ?string $mime,
        bool $expected,
    ): void {
        self::assertSame($expected, $provider->acceptsMime($mime), sprintf(
            '%s should %saccept %s',
            $provider->value,
            $expected ? '' : 'not ',
            $mime ?? '(null)',
        ));
    }

    /**
     * @return iterable<string,array{Provider,?string,bool}>
     */
    public static function mimeGatingMatrix(): iterable
    {
        // Photo libraries — image/* and video/* only.
        foreach ([Provider::Immich, Provider::GooglePhotos] as $library) {
            yield $library->value.' image'        => [$library, 'image/jpeg', true];
            yield $library->value.' image png'    => [$library, 'image/png', true];
            yield $library->value.' video'        => [$library, 'video/mp4', true];
            yield $library->value.' pdf'          => [$library, 'application/pdf', false];
            yield $library->value.' text'         => [$library, 'text/plain', false];
            yield $library->value.' octet'        => [$library, 'application/octet-stream', false];
            // A part with no or an empty declared type is "we could not tell",
            // and the safe reading of that is never a photo library.
            yield $library->value.' null'         => [$library, null, false];
            yield $library->value.' empty'        => [$library, '', false];
            // Not a real image type, however it starts — the prefix has to be
            // "image/" exactly, so a bare "image" or "imagex/…" is not enough.
            yield $library->value.' image-ish'    => [$library, 'imagex/foo', false];
        }

        // File stores — everything, unknown included. Paperless belongs here
        // rather than with the libraries: it is a document archive, so its
        // consumer takes a PDF, a scan or a spreadsheet alike, and a part whose
        // type could not be read is exactly the sort of thing it should get.
        foreach ([Provider::Nextcloud, Provider::OpenCloud, Provider::Paperless, Provider::GoogleDrive, Provider::OneDrive, Provider::Dropbox, Provider::WebDav] as $store) {
            yield $store->value.' pdf'   => [$store, 'application/pdf', true];
            yield $store->value.' image' => [$store, 'image/jpeg', true];
            yield $store->value.' null'  => [$store, null, true];
            yield $store->value.' empty' => [$store, '', true];
        }
    }

    /**
     * What a "Save to…" lands in, which decides whether the destination chooser
     * draws a tree to walk or a flat list to pick from.
     *
     * Paperless is the case this exists for: it is not a photo library, but it
     * has no tree either — a save files under a tag, and nothing is beneath a
     * tag. Deriving "flat" from isMediaLibrary() drew its tags as folders to
     * navigate into, and clicking one went nowhere.
     */
    #[DataProvider('destinationKinds')]
    public function testEachFileProviderSaysWhatItsDestinationsAre(Provider $provider, DestinationKind $expected): void
    {
        self::assertSame($expected, $provider->destinationKind());
    }

    public function testOnlyAFolderTreeIsNavigable(): void
    {
        self::assertFalse(DestinationKind::Folder->isFlat());
        self::assertTrue(DestinationKind::Album->isFlat());
        self::assertTrue(DestinationKind::Tag->isFlat());
    }

    /**
     * @return iterable<string,array{Provider,DestinationKind}>
     */
    public static function destinationKinds(): iterable
    {
        yield 'nextcloud'    => [Provider::Nextcloud, DestinationKind::Folder];
        yield 'openCloud'    => [Provider::OpenCloud, DestinationKind::Folder];
        yield 'googleDrive'  => [Provider::GoogleDrive, DestinationKind::Folder];
        yield 'oneDrive'     => [Provider::OneDrive, DestinationKind::Folder];
        yield 'dropbox'      => [Provider::Dropbox, DestinationKind::Folder];
        yield 'webdav'       => [Provider::WebDav, DestinationKind::Folder];
        yield 'immich'       => [Provider::Immich, DestinationKind::Album];
        yield 'googlePhotos' => [Provider::GooglePhotos, DestinationKind::Album];
        yield 'paperless'    => [Provider::Paperless, DestinationKind::Tag];
    }

    public function testEveryProviderHasALabelAndAnIcon(): void
    {
        foreach (Provider::cases() as $provider) {
            self::assertNotSame('', $provider->label());
            self::assertMatchesRegularExpression('/^sym sym-[a-z0-9-]+$/', $provider->icon());
        }
    }
}
