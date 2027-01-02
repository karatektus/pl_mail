<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\DTO\Mail\Document\ArchiveEntry;
use App\Domain\DTO\Mail\Document\ArchiveListing;
use App\Domain\Enum\Mail\DocumentFormat;
use App\Entity\Mail\MessagePart;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Blob\BlobId;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Mail\MessagePart\MessagePartRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\Document\AppPreviewGrant;
use App\Service\Mail\Document\DocumentPreviewer;
use App\Service\Mail\Document\UnreadableDocument;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface;

/**
 * "AttachmentPreview/get" — plMail extension,
 * `urn:plmail:params:jmap:attachmentpreview` (#1404).
 *
 *   ["AttachmentPreview/get", {"accountId": "7", "blobIds": ["p-123", "p-124", "p-125"]}, "a"]
 *   → {"accountId": "7", "notFound": [],
 *      "list": [
 *        {"blobId": "p-123", "kind": "page", "format": "xlsx",
 *         "url": "https://…/app-preview/…", "expires": "2027-01-02T10:30:00Z"},
 *        {"blobId": "p-124", "kind": "archive", "format": "zip",
 *         "archive": {"files": 12, "size": 48213, "complete": true, …, "entries": […]}},
 *        {"blobId": "p-125", "kind": "none", "format": null, "reason": "unsupported"}]}
 *
 * The web's attachment viewer, for an app. Which of three answers an
 * attachment gets is decided here, so the apps keep no list of formats:
 *
 * - **page**: a Word, OpenDocument, RTF, spreadsheet, CSV, text or slide
 *   file. `url` opens the web viewer's page without the web around it, for a
 *   WebView; it is good until `expires` (AppPreviewGrant says why a signed
 *   URL and not the JMAP token) and takes `theme` (`light`/`dark`), `lang`
 *   and `textSize` (a percentage) as query parameters, so the page matches
 *   the app rather than the web.
 * - **archive**: a zip, rar, tar or tar.gz. Its listing is data, as the web
 *   lists it, and the app draws the tree itself: a list of files is a native
 *   list's job, not a web page's.
 * - **none**, with a `reason`: `unsupported` (no reader for it: a PDF, a
 *   picture, a legacy .doc, anything the app shows or hands on itself),
 *   `encrypted` (the part is still ciphertext), `tooLarge` (past the size the
 *   readers read), `unreadable` (an archive that is not what it claims). The
 *   app then offers to download or open it elsewhere.
 *
 * A page's document is read when the page is opened, not here, so this call
 * stays quick and one unreadable sheet does not fail the others; the page
 * then says it could not read the file, as the web viewer does.
 *
 * Errors:
 *   invalidArguments  no "blobIds", or not a list of strings
 *   requestTooLarge   more than 50 blob ids
 *
 * A blob that is not one of this account's attachments, or that the user may
 * no longer read, is in `notFound`.
 */
final readonly class AttachmentPreviewGetMethod implements JmapMethod
{
    /** One message's attachments, with room: each archive is read here. */
    private const int MAX_BLOBS = 50;

    public function __construct(
        private AccountResolver                   $accountResolver,
        private MessagePartRepository             $parts,
        private UserAuthorizationCheckerInterface $authorization,
        private DocumentPreviewer                 $documents,
        private AppPreviewGrant                   $grants,
        private UrlGeneratorInterface             $urls,
    ) {}

    public function name(): string
    {
        return 'AttachmentPreview/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);

        $blobIds = $arguments['blobIds'] ?? null;

        if (false === is_array($blobIds) || false === array_is_list($blobIds)) {
            throw new MethodException('invalidArguments', '"blobIds" must be a list of blob ids.');
        }

        if (count($blobIds) > self::MAX_BLOBS) {
            throw new MethodException('requestTooLarge', sprintf('At most %d blob ids per call.', self::MAX_BLOBS));
        }

        $list     = [];
        $notFound = [];

        foreach (array_unique($blobIds, SORT_REGULAR) as $blobId) {
            if (false === is_string($blobId) || '' === $blobId) {
                throw new MethodException('invalidArguments', 'Each blob id must be a non-empty string.');
            }

            $parsed = BlobId::parse($blobId);
            $part   = null !== $parsed && true === $parsed->isPart() ? $this->parts->find($parsed->id) : null;

            if (
                false === $part instanceof MessagePart
                || $part->message?->account->id !== $account->id
                || false === $this->authorization->isGrantedForUser($context->user, MailboxVoter::READ, $part)
            ) {
                $notFound[] = $blobId;

                continue;
            }

            $list[] = ['blobId' => $blobId, ...$this->describe($part, (int) $context->user->id, $context->user->locale ?? 'en')];
        }

        return [
            'accountId' => (string) $account->id,
            'list'      => $list,
            'notFound'  => $notFound,
        ];
    }

    /** @return array<string, mixed> */
    private function describe(MessagePart $part, int $userId, string $locale): array
    {
        $format = DocumentFormat::of($part->contentType, $part->filename);

        if (null === $format) {
            return ['kind' => 'none', 'format' => null, 'reason' => 'unsupported'];
        }

        if (true === $part->sealed) {
            return ['kind' => 'none', 'format' => $format->value, 'reason' => 'encrypted'];
        }

        if (false === $format->isArchive()) {
            if (($part->size ?? 0) > DocumentPreviewer::MAX_FILE_BYTES) {
                return ['kind' => 'none', 'format' => $format->value, 'reason' => 'tooLarge'];
            }

            $grant = $this->grants->mint($userId, (int) $part->id);

            return [
                'kind'    => 'page',
                'format'  => $format->value,
                'url'     => $this->urls->generate('app_preview_page', ['grant' => $grant], UrlGeneratorInterface::ABSOLUTE_URL),
                'expires' => gmdate('Y-m-d\TH:i:s\Z', $this->grants->expiresOf($grant)),
            ];
        }

        try {
            $listing = $this->documents->preview($part, $format, 0, $locale);
        } catch (UnreadableDocument) {
            return ['kind' => 'none', 'format' => $format->value, 'reason' => 'unreadable'];
        }

        if (false === $listing instanceof ArchiveListing) {
            return ['kind' => 'none', 'format' => $format->value, 'reason' => 'unreadable'];
        }

        return ['kind' => 'archive', 'format' => $format->value, 'archive' => $this->archive($listing)];
    }

    /**
     * What the web's listing shows, as data: the totals (a floor when
     * `complete` is false, as a .tar.gz stopped at its unpack budget only
     * knows one), whether entries were left off (`truncated`), and each entry
     * in the listing's order, depth first, folders before the files in them.
     *
     * @return array<string, mixed>
     */
    private function archive(ArchiveListing $listing): array
    {
        return [
            'files'     => $listing->files,
            'size'      => $listing->size,
            'complete'  => $listing->complete,
            'truncated' => $listing->truncated,
            'encrypted' => $listing->encrypted,
            'entries'   => array_map(static fn (ArchiveEntry $entry): array => [
                'path'      => $entry->path,
                'name'      => $entry->name,
                'depth'     => $entry->depth,
                'isFolder'  => $entry->isFolder,
                'size'      => $entry->size,
                'modified'  => $entry->modified?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'encrypted' => $entry->encrypted,
            ], $listing->entries),
        ];
    }
}
