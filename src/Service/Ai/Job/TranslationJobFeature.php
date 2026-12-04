<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\Ai\SourceLanguageLine;
use App\Domain\DTO\Ai\AiJobProgress;
use App\Domain\DTO\Ai\TranslationSource;
use App\Domain\Enum\Ai\TranslationLanguage;
use App\Domain\Enum\AppLocale;
use App\Domain\Exception\AiJobFailure;
use App\Domain\Exception\AiJobRefused;
use App\Domain\Interface\AiJobFeatureInterface;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Ai\MessageTranslator;
use App\Service\Ai\OllamaClient;
use App\Service\Ai\TranslationStore;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Translating one message, from an app (#946): MessageTranslationController's
 * work, and its store, so a message translated on the phone opens translated
 * on the web and the other way round.
 *
 * Input: `emailId` (an Email in the job's account) and `language`, the app's
 * interface language. The reader's own choice in Settings → AI wins over it,
 * as the web's request locale does; it also names the source language in the
 * result.
 *
 * Result: `{ text, from, fromLabel, alreadyInTarget, partial, leavesOutQuote,
 * fresh }`, the web's last frame. `alreadyInTarget` with no text: the mail is
 * already in the reader's language and nothing was translated.
 */
#[AutoconfigureTag('app.ai_job_feature')]
final readonly class TranslationJobFeature implements AiJobFeatureInterface
{
    public function __construct(
        private MessageTranslator $translator,
        private TranslationStore  $store,
        private MessageRepository $messages,
    ) {
    }

    public function name(): string
    {
        return 'translation';
    }

    public function capability(User $user): ?array
    {
        if (false === $this->translator->isAvailableFor($user)) {
            return null;
        }

        // Null when the reader has not chosen: the app's own language is used.
        return ['language' => TranslationLanguage::tryFrom((string) $user->aiPreferences->translateInto)?->value];
    }

    public function prepare(User $user, Account $account, array $input): array
    {
        $id = $input['emailId'] ?? null;

        if (false === is_string($id) || false === ctype_digit($id)) {
            throw AiJobRefused::invalid('"emailId" must be an Email id.', 'invalid', ['input/emailId']);
        }

        $language = $input['language'] ?? null;

        if (null !== $language && (false === is_string($language) || 1 !== preg_match('/^[a-zA-Z]{2,3}([_-][a-zA-Z0-9]{2,8})*$/', $language))) {
            throw AiJobRefused::invalid('"language" must be a language tag.', 'invalid', ['input/language']);
        }

        $message = $this->messages->find((int) $id);

        if (false === $message instanceof Message || $message->account !== $account) {
            throw AiJobRefused::notFound(sprintf('No Email "%s" in this account.', $id));
        }

        if (false === $this->translator->isAvailableForMessage($user, $message)) {
            throw AiJobRefused::invalid('An encrypted message is not sent to a model.', 'encrypted', ['input/emailId']);
        }

        if ('' === trim(MessageTranslator::sourceOf($message)->text)) {
            throw AiJobRefused::invalid('This message has no text to translate.', 'empty', ['input/emailId']);
        }

        return [
            'emailId' => (int) $message->id,
            'locale'  => self::locale($language ?? (string) ($user->locale ?? 'en')),
        ];
    }

    public function stored(User $user, array $input): ?array
    {
        $message = $this->messages->find((int) $input['emailId']);

        if (false === $message instanceof Message) {
            return null;
        }

        $source = MessageTranslator::sourceOf($message);
        $stored = $this->store->forMessage(
            (int) $message->id,
            MessageTranslator::targetFor($user, (string) $input['locale']),
            $this->translator->model(),
            $this->translator->promptFingerprint(),
            static fn (): string => $source->hash(),
        );

        if (null === $stored) {
            return null;
        }

        return $this->result($stored->text, $stored->from, $stored->isAlreadyInTarget(), $source, (string) $input['locale'], $stored->isFresh);
    }

    public function run(User $user, array $input, AiJobProgress $progress): ?array
    {
        $message = $this->messages->find((int) $input['emailId']);

        if (false === $message instanceof Message) {
            throw new AiJobFailure('no_answer');
        }

        $locale = (string) $input['locale'];
        $into   = MessageTranslator::targetFor($user, $locale);
        $source = MessageTranslator::sourceOf($message);
        $tokens = $this->translator->stream($user, $message, $into, $source);

        if (null === $tokens) {
            throw new AiJobFailure('no_answer');
        }

        $translated = $progress->drain($tokens, $this->translator->isModelWarm());

        if (null === $translated) {
            return null;
        }

        $result = $translated->chat;

        if (false === $result->succeeded || null === $result->content) {
            throw new AiJobFailure($result->errorKind ?? OllamaClient::ERROR_UNEXPECTED);
        }

        $this->store->save(
            (int) $message->id,
            $into,
            $result->content,
            $translated->sourceLanguage,
            $source->hash(),
            $this->translator->model(),
            $this->translator->promptFingerprint(),
        );

        return $this->result($result->content, $translated->sourceLanguage, $translated->alreadyInTarget, $source, $locale, true);
    }

    /**
     * A tag as the web's locales spell it: `zh-CN` is `zh_CN`, and `de-AT`,
     * which plMail has no catalogue for, is `de`.
     */
    private static function locale(string $tag): string
    {
        $tag = str_replace('-', '_', $tag);

        if (null !== AppLocale::tryFromRequest($tag)) {
            return $tag;
        }

        return strtolower(explode('_', $tag)[0]);
    }

    /** @return array<string, mixed> */
    private function result(string $text, ?string $from, bool $alreadyInTarget, TranslationSource $source, string $locale, bool $fresh): array
    {
        return [
            'text'            => $text,
            'from'            => $from,
            'fromLabel'       => null === $from ? null : SourceLanguageLine::nameOf($from, $locale),
            'alreadyInTarget' => $alreadyInTarget,
            'partial'         => $source->isPartial,
            'leavesOutQuote'  => $source->leavesOutQuote,
            'fresh'           => $fresh,
        ];
    }
}
