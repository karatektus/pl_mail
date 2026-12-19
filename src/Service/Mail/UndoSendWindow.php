<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\User\User;

/**
 * How long a send is held, and how long its Undo is offered, for one person
 * (#1228) — the single answer every surface that holds a send asks.
 *
 * Two numbers, not one, and the gap between them is a fix rather than a
 * comfort margin. The inline reply bar once offered cancel for the whole ten
 * seconds, so a click at 9.9 s raced the worker that had just picked the
 * envelope up: HTTP 200, "send cancelled", mail delivered. The dock happened
 * to close its toast at eight seconds and never showed it. Both surfaces have
 * since shared the eight, and MessageSendRepository::claimForSend() is the
 * guarantee that a cancel which loses anyway is TOLD it lost; the margin is
 * what keeps that path rare. A configurable hold keeps the same margin
 * rather than the same proportion: the race is against a worker's pick-up
 * latency, which does not grow with the hold.
 *
 * Before this class the numbers were constants in two places —
 * ComposeController's SEND_DELAY_MS/CANCEL_WINDOW_MS and ReactionSender's
 * HOLD_MS/UNDO_WINDOW_MS — that agreed by being copied. A per-user value
 * would have had to be read in both and in the JMAP answer that tells the
 * apps how long to offer Undo, so it lives here once.
 *
 * Off (0) is no hold and no cancel window: the send is dispatched without a
 * delay, and every surface that would have offered Undo offers nothing.
 */
final readonly class UndoSendWindow
{
    /** Time the cancel needs to beat the worker; see the class docblock. */
    public const int MARGIN_MS = 2_000;

    /** The messenger delay a send is dispatched with; 0 for Off. */
    public function holdMs(User $user): int
    {
        return $user->undoSendSeconds * 1_000;
    }

    /**
     * How long the Undo is offered for: the hold less the margin, and 0 when
     * there is no hold. Every choice above Off is longer than the margin, so
     * no hold ends up with a window of nothing.
     */
    public function cancelMs(User $user): int
    {
        $hold = $this->holdMs($user);

        return 0 === $hold ? 0 : max(0, $hold - self::MARGIN_MS);
    }
}
