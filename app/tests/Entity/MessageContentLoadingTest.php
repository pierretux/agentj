<?php

namespace App\Tests\Entity;

use App\Amavis\MessageStatus;
use App\Entity\Message;
use App\Entity\MessageRecipient;
use App\Entity\Quarantine;
use App\Tests\Factory\DomainFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\FactoryHelper;
use App\Tests\MessageHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class MessageContentLoadingTest extends KernelTestCase
{
    use Factories;
    use FactoryHelper;
    use MessageHelper;
    use ResetDatabase;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $domain = DomainFactory::createOne();
        $recipient = UserFactory::new()->user($domain)->create();
        $sender = UserFactory::new()->user($domain)->create();
        [$senderAddress, $recipientAddress] = $this->setupAddresses($sender, $recipient);
        $this->setupMail($senderAddress, [$recipientAddress], status: MessageStatus::UNTREATED);

        $this->entityManager->clear();
    }

    public function testFlushDoesNotLoadTheContentOfTheMessageOfARecipient(): void
    {
        $messageRecipient = $this->getMessageRecipient();
        self::assertSame('test', $messageRecipient->getMessage()->getSubject());

        $messageRecipient->setStatus(MessageStatus::BANNED);
        $this->entityManager->flush();

        self::assertSame(1, $this->countLoaded(Message::class));
        self::assertSame(0, $this->countLoaded(Quarantine::class));
        $this->entityManager->clear();
        self::assertSame(MessageStatus::BANNED, $this->getMessageRecipient()->getStatus());
    }

    public function testIsInQuarantineDoesNotLoadTheContentOfTheMessage(): void
    {
        $message = $this->getMessageRecipient()->getMessage();

        self::assertTrue($message->isInQuarantine());
        self::assertSame(0, $this->countLoaded(Quarantine::class));
        self::assertStringContainsString('Subject: test', $message->getQuarantineContent());
    }

    private function getMessageRecipient(): MessageRecipient
    {
        $messageRecipient = $this->entityManager->getRepository(MessageRecipient::class)->findOneBy([]);
        self::assertNotNull($messageRecipient);

        return $messageRecipient;
    }

    /**
     * @param class-string $className
     */
    private function countLoaded(string $className): int
    {
        return count($this->entityManager->getUnitOfWork()->getIdentityMap()[$className] ?? []);
    }
}
