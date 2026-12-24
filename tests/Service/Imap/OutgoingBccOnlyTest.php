<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Service\Imap\MessageSendService;
use App\Service\Mail\Mime\OutgoingEmail;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

/**
 * #1235. A draft with only Bcc recipients is built into a mail written with
 * `To: undisclosed-recipients:;`. It left with no To: header at all, which
 * spam filters count against a mail.
 *
 * The assertion is made on the mail buildEmail() returns, since every sender
 * and the Sent copy serialise that one object; OutgoingEmailTest covers how it
 * is written on each path. buildEmail() is private and reached by reflection,
 * as in OutgoingThreadingHeadersTest, and nothing is persisted.
 */
final class OutgoingBccOnlyTest extends KernelTestCase
{
    public function testADraftToBccAloneIsBuiltWithTheEmptyGroupAsItsTo(): void
    {
        $message               = $this->message();
        $message->bccAddresses = [['name' => 'Rike', 'address' => 'rike@example.test']];

        $email = $this->build($message);

        self::assertInstanceOf(OutgoingEmail::class, $email);
        self::assertStringContainsString("\r\nTo: undisclosed-recipients:;\r\n", $email->toString());
    }

    public function testADraftWithAToKeepsIt(): void
    {
        $message               = $this->message();
        $message->toAddresses  = [['name' => 'Rike', 'address' => 'rike@example.test']];
        $message->bccAddresses = [['name' => '', 'address' => 'hidden@example.test']];

        $mime = $this->build($message)->toString();

        self::assertStringContainsString("\r\nTo: Rike <rike@example.test>\r\n", $mime);
        self::assertStringNotContainsString('undisclosed-recipients', $mime);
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
        $message->subject     = 'Hello';
        $message->bodyHtml    = '<p>Hello</p>';

        return $message;
    }
}
