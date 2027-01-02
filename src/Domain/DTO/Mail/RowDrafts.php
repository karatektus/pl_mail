<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail;

/**
 * The unsent drafts behind one conversation row.
 *
 * A conversation is one row in Drafts however many drafts it holds, and the row
 * opens one of them. So it has to say when there are more, and it has to open
 * one that can still be written in.
 */
final readonly class RowDrafts
{
    public function __construct(
        /** The newest draft that is not being sent; the newest of all when every one is. */
        public ?ThreadRowMessage $open,
        public int $count,
        /** At least one of them is on its way out. */
        public bool $sending,
    ) {
    }
}
