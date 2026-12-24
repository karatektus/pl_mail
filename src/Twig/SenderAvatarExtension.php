<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Account;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\User\User;
use App\Service\Mail\SharedMailboxPreferences;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The initial and the colour behind it for a sender with no picture.
 *
 * A list of rows all beginning with the same grey circle is no better than one
 * with no circles, so the colour has to vary — but it also has to be the SAME
 * colour for the same person every time, or the avatar stops being something
 * you recognise and becomes decoration that moves. So it is derived from the
 * address rather than assigned, stored or randomised.
 *
 * crc32 of a normalised address, modulo the palette. Not for security, and it
 * does not need to be: the only cost of two people colliding is that they look
 * alike, which they already would with 8 colours and 9 correspondents.
 *
 * The palette is muted on purpose. These sit in a dense list next to a subject
 * and a snippet, and saturated circles pull the eye away from the words that
 * matter; each entry is a light-mode and a dark-mode class because a tone that
 * reads as "quiet" on white is invisible on near-black.
 */
final class SenderAvatarExtension extends AbstractExtension
{
    /**
     * Deliberately literal Tailwind classes rather than composed strings:
     * anything built at runtime is invisible to the content scanner and gets
     * purged out of the stylesheet.
     *
     * @var list<string>
     */
    private const array TONES = [
        'bg-[#a8563a] dark:bg-[#e8a07a] text-white dark:text-[#2b1a12]',
        'bg-[#2f6b52] dark:bg-[#8fd3b0] text-white dark:text-[#122b21]',
        'bg-[#2f5d8a] dark:bg-[#8fbdea] text-white dark:text-[#101f2e]',
        'bg-[#5b5aa0] dark:bg-[#b3b0ea] text-white dark:text-[#17162e]',
        'bg-[#6b6a1f] dark:bg-[#d6d174] text-white dark:text-[#26250a]',
        'bg-[#8a4a63] dark:bg-[#e6a3bd] text-white dark:text-[#2c1620]',
        'bg-[#2f6d6b] dark:bg-[#8ed2cf] text-white dark:text-[#0f2827]',
        'bg-[#8a6a2f] dark:bg-[#e0c084] text-white dark:text-[#2a1f0c]',
    ];

    /**
     * The same idea for the account dot on a unified list row, as a background
     * alone — the dot has nothing written in it, so it needs no text colour,
     * and reusing the avatar tones would have meant carrying `text-white` onto
     * an empty 6px circle.
     *
     * Saturated where the avatar tones are muted, and deliberately so: this one
     * is a 6px mark that has to be told apart from two others at a glance,
     * rather than a 36px circle sitting under a name.
     *
     * @var list<string>
     */
    private const array DOT_TONES = [
        'bg-[#c2410c] dark:bg-[#fb923c]',
        'bg-[#15803d] dark:bg-[#4ade80]',
        'bg-[#1d4ed8] dark:bg-[#60a5fa]',
        'bg-[#6d28d9] dark:bg-[#a78bfa]',
        'bg-[#a16207] dark:bg-[#facc15]',
        'bg-[#be185d] dark:bg-[#f472b6]',
        'bg-[#0f766e] dark:bg-[#2dd4bf]',
        'bg-[#4d7c0f] dark:bg-[#a3e635]',
    ];


    public function getFilters(): array
    {
        return [
            new TwigFilter('avatar_tone', $this->tone(...)),
            new TwigFilter('avatar_initial', $this->initial(...)),
            new TwigFilter('account_tone', $this->accountTone(...)),
            new TwigFilter('account_color', $this->accountColor(...)),
        ];
    }

    /**
     * Both optional, so the palette helpers still work without a container;
     * without them every account wears its owner's colour and name.
     */
    public function __construct(
        private readonly ?Security                 $security = null,
        private readonly ?SharedMailboxPreferences $shared = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('account_dot', $this->accountDot(...)),
            new TwigFunction('account_label', $this->accountLabel(...)),
        ];
    }

    /**
     * What the reader calls an account: for a mailbox shared with them, the
     * name they gave it (#1000), else its owner's; Account::$label otherwise.
     */
    public function accountLabel(Account $account): ?string
    {
        return $this->preferenceFor($account)->nickname ?? $account->label;
    }

    /**
     * The reader's own row for a mailbox shared with them, or null for one of
     * their own and for nobody signed in. Never asked for an own account, so
     * somebody without shares never reads the table.
     */
    private function preferenceFor(Account $account): ?SharedMailboxPreference
    {
        $user = $this->security?->getUser();

        if (null === $this->shared || false === $user instanceof User || null === $account->usr || $account->usr->id === $user->id) {
            return null;
        }

        return $this->shared->of($user, $account);
    }

    /** How many distinct account colours there are to hand out. */
    public const int ACCOUNT_COLOURS = 8;

    /**
     * A distinct colour per account, ASSIGNED rather than derived.
     *
     * Accounts are a small set — a handful, arranged by the user — not the
     * unbounded stream of senders `accountTone()` was written for. Hashing an
     * address into eight buckets makes a collision a coin-flip at four accounts
     * (it was: two shared a colour in the sidebar), and a dot whose whole job is
     * to tell accounts apart must not put two of them in the same paint.
     *
     * So it was keyed off `sortOrder`, which is dense and 0-based and gave the
     * first eight accounts guaranteed-different colours. The cost only showed
     * up later: sortOrder is the user's ARRANGEMENT, so dragging a row swapped
     * two accounts' colours everywhere at once — the sidebar dot and the corner
     * mark on every message row — and a mark that means "this is the same
     * account you saw over there" stopped being true of anything the user had
     * already learned.
     *
     * `Account::$colorIndex` is the same dense 0-based number, handed out at
     * creation from the lowest free slot and afterwards changed only when the
     * user picks another colour. Same guarantee at the start, and the same
     * account is the same colour wherever and whenever it appears — until its
     * owner says otherwise, and not because of anything they did to the list.
     */
    public function accountColor(int $colorIndex): string
    {
        return self::DOT_TONES[(($colorIndex % count(self::DOT_TONES)) + count(self::DOT_TONES)) % count(self::DOT_TONES)];
    }

    /**
     * How an account's mark is painted: the palette entry's classes, or the
     * user's own colour as an inline style (#638) — one or the other, never
     * both, so a template writes `class="… {{ dot.class }}" style="{{ dot.style }}"`
     * and does not have to know which it got.
     *
     * An inline style and not a class because the value is the user's, and
     * Tailwind only has classes for what it saw at build time. That also makes
     * it one colour on every theme, where the palette has a light and a dark
     * shade; that is the trade the user makes by picking one, and the picker
     * shows the contrast on the theme in use so it is made knowingly.
     *
     * @return array{class: string, style: string}
     */
    public function accountDot(Account $account): array
    {
        // A member's own colour for a shared mailbox (#1000), the same two
        // shapes as the owner's.
        $own = $this->preferenceFor($account);

        if (null !== $own?->customColor && 1 === preg_match(Account::CUSTOM_COLOR_PATTERN, $own->customColor)) {
            return ['class' => '', 'style' => 'background-color: ' . $own->customColor];
        }

        if (null !== $own?->colorIndex) {
            return ['class' => $this->accountColor($own->colorIndex), 'style' => ''];
        }

        if (null !== $account->customColor && 1 === preg_match(Account::CUSTOM_COLOR_PATTERN, $account->customColor)) {
            return ['class' => '', 'style' => 'background-color: ' . $account->customColor];
        }

        return ['class' => $this->accountColor($account->colorIndex), 'style' => ''];
    }

    /**
     * The account's colour as hexes, for a client that paints it itself — the
     * JMAP Session hands it to the apps (pl_mail_android#132), which drew a
     * colour of their own until then and so disagreed with the web.
     *
     * The palette entry's light and dark shade, the same two DOT_TONES paints,
     * or the user's own colour as both: one colour on every theme, as here.
     * ACCOUNT_SHADES is DOT_TONES's hexes in the same order; a test holds the
     * two together, because the classes have to stay literal for Tailwind.
     *
     * @return array{light: string, dark: string}
     */
    public static function accountShades(Account $account, ?int $colorIndex = null, ?string $customColor = null): array
    {
        // A member's own colour for a shared mailbox (#1078) comes first, as
        // in accountDot(): theirs, else the owner's.
        if (null === $colorIndex && null === $customColor) {
            $colorIndex  = $account->colorIndex;
            $customColor = $account->customColor;
        }

        if (null !== $customColor && 1 === preg_match(Account::CUSTOM_COLOR_PATTERN, $customColor)) {
            $own = strtolower($customColor);

            return ['light' => $own, 'dark' => $own];
        }

        $count = count(self::ACCOUNT_SHADES);

        return self::ACCOUNT_SHADES[(((int) $colorIndex % $count) + $count) % $count];
    }

    /**
     * DOT_TONES as hexes, light then dark, in DOT_TONES's order.
     *
     * @var list<array{light: string, dark: string}>
     */
    public const array ACCOUNT_SHADES = [
        ['light' => '#c2410c', 'dark' => '#fb923c'],
        ['light' => '#15803d', 'dark' => '#4ade80'],
        ['light' => '#1d4ed8', 'dark' => '#60a5fa'],
        ['light' => '#6d28d9', 'dark' => '#a78bfa'],
        ['light' => '#a16207', 'dark' => '#facc15'],
        ['light' => '#be185d', 'dark' => '#f472b6'],
        ['light' => '#0f766e', 'dark' => '#2dd4bf'],
        ['light' => '#4d7c0f', 'dark' => '#a3e635'],
    ];

    /**
     * The palette as the classes paint it, for the test that holds
     * ACCOUNT_SHADES to it.
     *
     * @return list<string>
     */
    public static function dotTones(): array
    {
        return self::DOT_TONES;
    }

    public function accountTone(?string $seed): string
    {
        $normalised = mb_strtolower(trim((string) $seed));

        if ('' === $normalised) {
            return self::DOT_TONES[0];
        }

        return self::DOT_TONES[crc32($normalised) % count(self::DOT_TONES)];
    }

    public function tone(?string $seed): string
    {
        $normalised = mb_strtolower(trim((string) $seed));

        if ('' === $normalised) {
            return self::TONES[0];
        }

        return self::TONES[crc32($normalised) % count(self::TONES)];
    }

    /**
     * The first letter of the display name, or of the address when there is no
     * name. Skips anything that is not a letter or a digit, so a sender called
     * "(no sender)" or "<hello@…>" does not get a bracket for an avatar.
     */
    public function initial(?string $name, ?string $fallback = null): string
    {
        foreach ([(string) $name, (string) $fallback] as $candidate) {
            if (1 === preg_match('/\p{L}|\p{N}/u', $candidate, $matches)) {
                return mb_strtoupper($matches[0]);
            }
        }

        return '?';
    }
}
