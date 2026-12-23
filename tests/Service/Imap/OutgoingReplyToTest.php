<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Service\Imap\MessageSendService;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * #1237. A draft's Reply-To list is written as the mail's Reply-To header, and
 * nobody is sent anything through it.
 *
 * On the mail buildEmail() returns, which every sender and the Sent copy
 * serialise; reached by reflection as in OutgoingThreadingHeadersTest.
 */
final class OutgoingReplyToTest extends KernelTestCase
{
    public function testTheDraftsReplyToIsWrittenAsTheHeader(): void
    {
        $message                   = $this->message();
        $message->replyToAddresses = [
            ['name' => 'Ann', 'address' => 'ann@example.test'],
            ['name' => null, 'address' => 'team@example.test'],
        ];

        $mime = $this->build($message)->toString();

        self::assertStringContainsString("\r\nReply-To: Ann <ann@example.test>, team@example.test\r\n", $mime);
    }

    public function testAReplyToIsNoRecipient(): void
    {
        $message                   = $this->message();
        $message->replyToAddresses = [['name' => null, 'address' => 'ann@example.test']];

        $email      = $this->build($message);
        $recipients = [...$email->getTo(), ...$email->getCc(), ...$email->getBcc()];

        self::assertSame(
            ['bob@example.test'],
            array_map(static fn (Address $address): string => $address->getAddress(), $recipients),
        );
    }

    public function testADraftWithoutOneHasNoReplyToHeader(): void
    {
        self::assertStringNotContainsString('Reply-To:', $this->build($this->message())->toString());
    }

    private function build(Message $message): Email
    {
        $service = self::getContainer()->get(MessageSendService::class);

        return new ReflectionMethod($service, 'buildEmail')->invoke($service, $message, $message->account);
    }

    private function message(): Message
    {
        $account        = new Account();
        $account->name  = 'John Smith';
        $account->email = 'me@example.test';

        $message              = new Message();
        $message->account     = $account;
        $message->fromAddress = 'me@example.test';
        $message->toAddresses = [['name' => null, 'address' => 'bob@example.test']];
        $message->subject     = 'Hello';
        $message->bodyHtml    = '<p>Hello</p>';

        return $message;
    }
}
