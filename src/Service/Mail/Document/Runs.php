<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Run;

/**
 * Collecting runs for a paragraph, joining neighbours that look alike.
 *
 * Word splits text into runs for reasons nobody sees — a spell-check pass,
 * an edit session id, a language change — so a plain sentence often arrives
 * as a dozen runs with the same formatting. Joined, the page is the same and
 * the markup a fraction of the size.
 */
final class Runs
{
    /** @var list<Run> */
    private array $runs = [];

    public function add(Run $run): void
    {
        if ('' === $run->text && null === $run->image) {
            return;
        }

        $last = [] === $this->runs ? null : $this->runs[array_key_last($this->runs)];

        if (null !== $last && true === self::alike($last, $run)) {
            $this->runs[array_key_last($this->runs)] = new Run(
                $last->text . $run->text, $last->bold, $last->italic, $last->underline, $last->strike,
                $last->position, $last->color, $last->highlight, $last->href,
            );

            return;
        }

        $this->runs[] = $run;
    }

    /** @return list<Run> */
    public function all(): array
    {
        return $this->runs;
    }

    public function isEmpty(): bool
    {
        return [] === $this->runs;
    }

    private static function alike(Run $a, Run $b): bool
    {
        return null === $a->image && null === $b->image
            && $a->bold === $b->bold && $a->italic === $b->italic
            && $a->underline === $b->underline && $a->strike === $b->strike
            && $a->position === $b->position && $a->color === $b->color
            && $a->highlight === $b->highlight && $a->href === $b->href;
    }
}
