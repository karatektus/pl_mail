<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Mail\RowDrafts;
use App\Domain\DTO\Mail\ThreadRow;
use App\Service\Mail\SendsUnderWay;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** What a list row says about its drafts: how many, and whether one is being sent. */
final class SendsUnderWayExtension extends AbstractExtension
{
    public function __construct(private readonly SendsUnderWay $sends)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('row_drafts', $this->rowDrafts(...)),
            new TwigFunction('being_sent', $this->sends->has(...)),
        ];
    }

    private function rowDrafts(ThreadRow $row): RowDrafts
    {
        $open    = null;
        $count   = 0;
        $sending = false;

        foreach ($row->messages as $message) {
            if (false === $message->isDraft || null !== $message->sentAt) {
                continue;
            }

            ++$count;

            if (true === $this->sends->has($message->id)) {
                $sending = true;

                continue;
            }

            $open = $message;
        }

        return new RowDrafts($open ?? $row->draft, $count, $sending);
    }
}
