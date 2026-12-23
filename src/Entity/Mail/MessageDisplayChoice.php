<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Entity\User\User;
use App\Repository\Mail\MessageDisplayChoice\MessageDisplayChoiceRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * How one person chose to see one message (#1188): its remote images shown,
 * and as sent or dark on a dark reading pane.
 *
 * A row per person and message rather than columns on Message, because a
 * shared mailbox's message has several readers: images one of them loads tell
 * the sender that mail was read, which is not theirs to decide for the others.
 *
 * Apart from SenderException too: that is a standing rule about a sender,
 * kept as text and listed in the settings; this is about one message and goes
 * when the message does.
 *
 * Written with an upsert (MessageDisplayChoiceRepository), never through the
 * entity manager: both choices can be made on a message within one breath.
 */
#[ORM\Entity(repositoryClass: MessageDisplayChoiceRepository::class)]
#[ORM\Table(name: 'message_display_choice')]
#[ORM\Index(name: 'idx_message_display_choice_message', columns: ['message_id'])]
#[ORM\Index(name: 'idx_message_display_choice_user', columns: ['usr_id'])]
class MessageDisplayChoice
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'message_id', onDelete: 'CASCADE')]
    public private(set) Message $message;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', onDelete: 'CASCADE')]
    public private(set) User $usr;

    /** "Show images" (true) or "Block images" (false), whatever the allowlist says; null leaves it to the list. Never shown in Spam. */
    #[ORM\Column(nullable: true)]
    public private(set) ?bool $imagesShown = null;

    /** "Show as sent" (true) or "Show dark" (false), whatever the sender's list says; null leaves it to the list. */
    #[ORM\Column(nullable: true)]
    public private(set) ?bool $shownAsSent = null;

    public function __construct(Message $message, User $usr)
    {
        $this->message = $message;
        $this->usr     = $usr;
    }
}
