<?php

namespace App\Tests\Command;

use App\Amavis\MessageStatus;
use App\Entity\Message;
use App\Model\LogAction;
use App\Tests\CommandHelper;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\LogFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class SendAuthMailRequestCommandTest extends KernelTestCase
{
    use CommandHelper;
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;

    public function testAuthMailIsSentToNotAuthenticatedSender(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Generate a mail sent 6 hours ago, and whom the sender is unauthenticated
        $message = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message, '-6 hours');

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertEmailAddressContains($mail, 'To', $addrS->getEmail());
        LogFactory::assert()->exists([
            'action' => LogAction::AuthenticationRequestSent->value,
            'domain' => $domain,
            'details' => "To: {$addrS->getEmail()}",
        ]);
    }

    public function testAuthMailIsNotSentIfAlreadySentSinceLessThanOneDayAgo(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message, '-6 hours');
        // Create another message sent 6 hours ago and for which authentication mail has already been sent
        $otherMessage = $this->setupMail($addrS, [$addrR]);
        $sixHoursAgo = new DateTimeImmutable("-6 hours")->getTimestamp();
        $this->setupMessageToAuthenticate($otherMessage, '-6 hours', messageAttributes: [
            'sendCaptcha' => $sixHoursAgo,
        ]);

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(0);
    }

    public function testAuthMailIsNotSentIfAlreadySentAndEnvelopeEmailIsDifferentThanMessage(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Generate a mail sent 6 hours ago, and whom the sender has already received authentication mail
        $message = $this->setupMail($addrS, [$addrR]);
        $fromAddress = 'test@' . $domain->getDomain();
        $message->setFromAddr($fromAddress);
        $this->setupMessageToAuthenticate($message, '-6 hours', messageAttributes: [
            'sendCaptcha' => time() - 10,
        ]);
        // Generate a 2nd mail sent 6 hours ago, with same sender than for 1st authorized mail
        $message2 = $this->setupMail($addrS, [$addrR]);
        $message2->setFromAddr($fromAddress);
        $this->setupMessageToAuthenticate($message2, '-6 hours');

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(0);
    }

    public function testAuthMailIsNotSentSeveralTimesToSameSender(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Generate a mail sent 8 hours ago, and whom the sender is unauthenticated
        $message = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message, '-8 hours');
        $message2 = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message2, '-6 hours');

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertEmailAddressContains($mail, 'To', $addrS->getEmail());
    }

    public function testAuthMailIsNotSentIfSenderIsAMailingList(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Generate a mail sent 6 hours ago, and whom the sender is a mailing list (unauthenticated)
        $message = $this->setupMail($addrS, [$addrR]);
        $message->setIsMlist(true);
        $this->setupMessageToAuthenticate($message, '-6 hours');

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(0);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function senderAddressProvider(): array
    {
        return [
            'noreply' => ['noreply@example.com', false],
            'no-reply' => ['No-Reply@example.com', false],
            'donotreply' => ['donotreply@example.com', false],
            'ne-pas-repondre' => ['ne-pas-repondre@example.com', false],
            'nepasrepondre' => ['nepasrepondre@example.com', false],
            'suffixed' => ['alerts-noreply@example.com', false],
            'prefixed' => ['noreply.notifications@example.com', false],
            'BATV tagged' => ['prvs=781907b46=noreply@example.com', false],
            'mailer-daemon' => ['MAILER-DAEMON@example.com', false],
            'postmaster' => ['postmaster@example.com', false],
            'Google bounce' => ['36uebawckah0opsfqmzhpphmf.dpn@identity-reachout.bounces.google.com', false],
            'Google Docs bounce' => ['3q6uwaxykalavehci-husuyfji@doclist.bounces.google.com', false],
            'BATV tagged regular address' => ['prvs=781907b46=john.doe@example.com', true],
            'regular address' => ['john.doe@example.com', true],
            'containing reply' => ['reply@example.com', true],
            'containing noreply in a word' => ['xnoreplyx@example.com', true],
            'containing postmaster in a word' => ['postmaster.office@example.com', true],
            'bounces subdomain not from Google' => ['john.doe@bounces.example.com', true],
            'Google address' => ['john.doe@google.com', true],
            'Apple relay bounce' => ['privaterelay.bounce.cmw27yddvs@privaterelay.appleid.com', false],
            'Apple relay address' => ['john_doe_at_example_com_cmw27yddvs_d5915317@privaterelay.appleid.com', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('senderAddressProvider')]
    public function testAuthMailIsSentOnlyToRepliableSenders(string $senderEmail, bool $expectedSent): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create([
            'email' => $senderEmail,
        ]);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message, '-6 hours');

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount($expectedSent ? 1 : 0);
        self::assertNotSame(0, $message->getSendCaptcha());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function fromAddressProvider(): array
    {
        return [
            'no-reply rewritten by Apple relay' => [
                'Example <ne-pas-repondre_at_example_com_cmw27yddvs_d5915317@privaterelay.appleid.com>',
                false,
            ],
            'noreply' => ['Example <noreply@example.com>', false],
            'regular address' => ['John Doe <john.doe@example.com>', true],
            'invalid header' => ['undisclosed', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fromAddressProvider')]
    public function testAuthMailIsNotSentWhenFromIsNoReply(string $fromAddr, bool $expectedSent): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create([
            'email' => 'privaterelay.bounce.abc@relay.example.com',
        ]);
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        $message = $this->setupMail($addrS, [$addrR], $fromAddr);
        $this->setupMessageToAuthenticate($message, '-6 hours');

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount($expectedSent ? 1 : 0);
        self::assertNotSame(0, $message->getSendCaptcha());
    }

    public function testAuthMailIsNotSentWhenMailIsNotYetProcessedByAmavis(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Generate a mail sent 6 hours ago, but not yet processed by Amavis
        $message = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message, '-6 hours', messageRecipientStatus: MessageStatus::UNRELEASED);

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(0);
    }

    public function testAuthMailIsNotSentWhenMailIsNotUntreated(): void
    {
        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$addrS, $addrR] = $this->setupAddresses($sender, $recipient);
        // Generate a mail sent 6 hours ago
        $message = $this->setupMail($addrS, [$addrR]);
        $this->setupMessageToAuthenticate($message, '-6 hours', messageRecipientStatus: MessageStatus::RESTORED);

        $command = self::executeCommand('agentj:send-auth-mail-token');

        $command->assertCommandIsSuccessful();
        self::assertEmailCount(0);
    }

    public function testExecuteFailsWhenSinceDaysParamNotValid(): void
    {
        self::bootKernel();
        $application = new Application(self::$kernel);
        $command = $application->find('agentj:send-auth-mail-token');
        $commandTester = new CommandTester($command);
        $exitCode = $commandTester->execute([
            '--since-days' => -1,
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString(
            'Days must be greater or equal to 0',
            $commandTester->getDisplay(),
        );
    }

    /**
     * @param array<string, mixed>|null $messageAttributes
     */
    private function setupMessageToAuthenticate(
        Message $message,
        ?string $delta = '-6 hours',
        ?int $messageRecipientStatus = MessageStatus::UNTREATED,
        ?array $messageAttributes = []
    ): void {
        $message->setSendCaptcha($messageAttributes['sendCaptcha'] ?? 0);
        $message->setTimeNum(new DateTimeImmutable($delta)->getTimestamp());
        $messageRecipient = $message->getMessageRecipients()->first();
        self::assertNotFalse($messageRecipient);
        $messageRecipient->setStatus($messageRecipientStatus);
        $this->save($messageRecipient);
    }
}
