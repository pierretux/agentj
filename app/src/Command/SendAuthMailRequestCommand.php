<?php

namespace App\Command;

use App\Amavis\MessageStatus;
use App\Entity\Domain;
use App\Entity\Message;
use App\Entity\User;
use App\Model\LogAction;
use App\Repository\DomainRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\CryptEncryptService;
use App\Service\HumanAuthenticationService;
use App\Service\LocaleService;
use App\Service\LogService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: 'agentj:send-auth-mail-token',
    description: 'Send email with url token to validate email sender address',
)]
class SendAuthMailRequestCommand
{
    public function __construct(
        private DomainRepository $domainRepository,
        private MessageRepository $messageRepository,
        private UserRepository $userRepository,
        private TranslatorInterface $translator,
        private HumanAuthenticationService $humanAuthenticationService,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        private LogService $logService,
        private LocaleService $localeService,
        private LockFactory $lockFactory,
        #[Autowire(param: 'app.amavisd-release')]
        public readonly string $amavisdRelease,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Indicates the number of days since which received emails must be analysed.')]
        int $sinceDays = 1,
    ): int {
        $lock = $this->lockFactory->createLock('msgs-send-mail-token', ttl: 1800);

        if (!$lock->acquire()) {
            $output->writeln("Can't acquire the msgs-send-mail-token lock, the command is probably already running.");
            return Command::FAILURE;
        }

        if ($sinceDays < 0) {
            $output->writeln('Days must be greater or equal to 0');
            return Command::FAILURE;
        }

        $since = new \DateTimeImmutable("-{$sinceDays} days");
        $messagesToHandle = $this->messageRepository->searchMsgsToSendAuthRequest($since);

        foreach ($messagesToHandle as $message) {
            // Don't send the authentication request to the mailing lists, but
            // set the sendCaptcha attribute so the mail isn't fetched at the
            // next call of the command.
            if ($message->getIsMlist()) {
                $message->setSendCaptcha(time());
                $this->messageRepository->save($message);
                continue;
            }

            // Same for the addresses that don't accept incoming emails
            // ("no-reply", bounce and null senders): the request would only
            // generate a bounce. The From header is checked too, as relays
            // (e.g. Apple "Hide My Email") replace the envelope sender of
            // "no-reply" senders by their own bounce address.
            if (
                $this->isUnrepliableAddress($message->getSenderAddress()?->getEmail())
                || $this->isNoReplyAddress($message->getFrom())
            ) {
                $message->setSendCaptcha(time());
                $this->messageRepository->save($message);
                continue;
            }

            $requiresProcessing = false;
            $recipientUsersByDomains = [];

            foreach ($message->getMessageRecipients() as $messageRecipient) {
                // If the status of a message recipient still requires to be
                // processed (null or unreleased), it means that AgentJ didn't
                // have time to consolidate its status. To put it another way:
                // we don't know yet if the mail is authorized, a spam, or
                // untreated. As the consolidation should be done in a few
                // seconds, we skip the message and we will reprocess it at the
                // next call of the command.
                if ($messageRecipient->isStatusRequiresProcessing()) {
                    $requiresProcessing = true;
                    break;
                }

                // Send the mail only for untreated emails
                if (!$messageRecipient->isUntreated()) {
                    continue;
                }

                $recipient = $messageRecipient->getAddress();
                if (!$recipient) {
                    continue;
                }

                $recipientUser = $this->userRepository->findOneByAddress($recipient);
                if (!$recipientUser) {
                    continue;
                }

                $senderEmail = $message->getSenderAddress()->getEmail();
                if (!$senderEmail) {
                    continue;
                }

                // Send only one mail per day and per recipient to the sender.
                $nbDaysLastSentMsgToUser = $this->messageRepository->getDaysSinceLastRequest(
                    $recipientUser->getEmail(),
                    $senderEmail
                );
                if ($nbDaysLastSentMsgToUser === 0) {
                    continue;
                }

                $recipientUsersByDomains[$recipient->getReverseDomain()][] = $recipientUser;
            }

            if ($requiresProcessing) {
                continue;
            }

            foreach ($recipientUsersByDomains as $domainName => $recipientUsers) {
                $domain = $this->domainRepository->findOneByDomain($domainName);

                if (!$domain) {
                    continue;
                }

                // Pick the first recipient in the list to use its name in the
                // "From" header and to use his locale when building the email.
                $recipientUser = $recipientUsers[0];

                $mailFrom = $domain->getMailAuthenticationSender();
                $fromName = $recipientUser->getFullName();
                $locale = $this->localeService->getUserLocale($recipientUser);

                $mailBody = $this->createAuthEmailContent($domain, $message, $recipientUsers, $locale);
                $email = $this->createAuthEmail($message, $mailFrom, $fromName, $mailBody, $locale);

                if ($email === null) {
                    continue;
                }

                if ($this->sendAuthEmail($message, $email)) {
                    $this->logService->addLog(
                        LogAction::AuthenticationRequestSent,
                        $message->getMailId(),
                        "To: {$message->getSenderAddress()->getEmail()}",
                        $domain,
                    );
                    $subject = $this->getSubject($message, $locale);
                    $output->writeln(
                        date('Y-m-d H:i:s')
                        . "\t{$fromName} <{$mailFrom}>"
                        . "\t{$message->getMailId()}"
                        . "\t{$message->getSenderAddress()->getEmail()}"
                        . "\t{$subject}"
                    );
                }
            }

            $message->setSendCaptcha(time());
            $this->messageRepository->save($message);
        }

        $lock->release();
        return Command::SUCCESS;
    }

    /**
     * Return whether the given address cannot receive the authentication
     * request:
     *
     * - the null sender (delivery status notifications);
     * - "no-reply" addresses (e.g. noreply@, no-reply@, donotreply@,
     *   ne-pas-repondre@, alerts-noreply@);
     * - MTA addresses (mailer-daemon@, postmaster@);
     * - per-message bounce addresses of Google notifications
     *   (e.g. xxx@identity-reachout.bounces.google.com);
     * - bounce addresses of Apple "Hide My Email" relays
     *   (e.g. privaterelay.bounce.xxx@privaterelay.appleid.com).
     *
     * The BATV tag (e.g. prvs=1234abcd=noreply@example.com) is ignored.
     */
    private function isUnrepliableAddress(?string $email): bool
    {
        if (!$email || !str_contains($email, '@')) {
            return true;
        }

        [$localPart, $domain] = explode('@', strtolower($email), 2);
        $localPart = preg_replace('/^(?:prvs|msprvs\d*|btv1)=[^=]+=/', '', $localPart) ?? $localPart;

        if (in_array($localPart, ['mailer-daemon', 'postmaster'], true)) {
            return true;
        }

        if (preg_match('/(?:^|\.)bounces\.google\.com$/', $domain) === 1) {
            return true;
        }

        if ($domain === 'privaterelay.appleid.com' && str_starts_with($localPart, 'privaterelay.bounce.')) {
            return true;
        }

        return $this->isNoReplyAddress($localPart . '@' . $domain);
    }

    /**
     * Return whether the given address is a "no-reply" address (e.g.
     * noreply@, no-reply@, donotreply@, ne-pas-repondre@, alerts-noreply@,
     * or ne-pas-repondre_at_example_com_xxx@ when rewritten by a relay).
     *
     * The BATV tag (e.g. prvs=1234abcd=noreply@example.com) is ignored.
     */
    private function isNoReplyAddress(?string $email): bool
    {
        if (!$email || !str_contains($email, '@')) {
            return false;
        }

        $localPart = strtolower(explode('@', $email, 2)[0]);
        $localPart = preg_replace('/^(?:prvs|msprvs\d*|btv1)=[^=]+=/', '', $localPart) ?? $localPart;

        return preg_match(
            '/(?:^|[-_.+])(?:no|do[-_.]?not|ne[-_.]?pas)[-_.]?(?:reply|repondre)(?:[-_.+]|$)/',
            $localPart,
        ) === 1;
    }

    /**
     * Create the message content for the authentication request
     * @param User[] $recipientUsers
     * @return string[]
     */
    private function createAuthEmailContent(
        Domain $domain,
        Message $message,
        array $recipientUsers,
        string $locale,
    ): array {
        $token = $this->humanAuthenticationService->encryptToken($message, $domain);
        $url = $this->urlGenerator->generate('human_authentication', [
            'token' => $token
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        if (!empty($domain->getMailmessage())) {
            $body = $domain->getMailmessage();
        } else {
            $body = $this->translator->trans('Message.Captcha.defaultMailContent', locale: $locale);
        }

        $recipientsMailAdresses = array_map(function (User $recipientUser) {
            return $recipientUser->getEmail();
        }, $recipientUsers);

        $body = str_replace('[URL_HUMAN_AUTHENTICATION]', $url, $body);
        // URL_CAPTCHA is deprecated and has been replaced by URL_HUMAN_AUTHENTICATION.
        // We must continue to support this variable as existing templates may
        // still contain it.
        $body = str_replace('[URL_CAPTCHA]', $url, $body);
        $body = str_replace('[EMAIL_DEST]', implode(',', $recipientsMailAdresses), $body);
        $bodyTextPlain = preg_replace("/\r|\n|\t/", "", $body);
        $bodyTextPlain = preg_replace('/<br(\s+)?\/?>/i', "\n", $bodyTextPlain);
        $bodyTextPlain = preg_replace_callback("/(&#[0-9]+;)/", function ($m) {
            $result = mb_convert_encoding($m[1], "UTF-8", "HTML-ENTITIES");
            return $result ?: '';
        }, $bodyTextPlain);
        $bodyTextPlain = html_entity_decode($bodyTextPlain);
        $bodyTextPlain = strip_tags($bodyTextPlain);
        $bodyTextPlain .= "\n" . $url;

        return [
            'html_body' => $body,
            'plain_body' => $bodyTextPlain,
        ];
    }

    /**
     * Set the subject of the mail send captcha from original subject
     */
    private function getSubject(Message $message, string $locale): string
    {
        if ($message->getSubject()) {
            $subject = 'Re : ' . $message->getSubject();
        } else {
            $subject = $this->translator->trans('Message.Captcha.defaultMailSubject', locale: $locale);
        }
        return $subject;
    }

    /**
     * create Email instance
     * @param string[] $body
     */
    private function createAuthEmail(
        Message $message,
        string $mailFrom,
        ?string $fromName,
        array $body,
        string $locale,
    ): ?Email {
        $mailTo = $message->getSenderAddress()->getEmail();
        try {
            $subject = $this->getSubject($message, $locale);
            $email = new Email();

            $fromAddress = $fromName ? new Address($mailFrom, $fromName) : new Address($mailFrom);

            $email->subject($subject)
                  ->from($fromAddress)
                  ->to($mailTo)
                  ->html($body['html_body'])
                  ->text(strip_tags($body['plain_body']));

            $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-replied');
            $email->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'All');
        } catch (\Exception $e) {
            //catch error and save this in message + change status to error
            $messageError = $e->getMessage();
            $message->setMessageError($messageError);
            $message->setStatus(MessageStatus::ERROR);
            $this->messageRepository->save($message);
            $email = null;
        }
        return $email;
    }

    /**
     * Send an authentification request email
     */
    private function sendAuthEmail(Message $message, Email $email): bool
    {
        try {
            $this->mailer->send($email);

            return true;
        } catch (\Exception $e) {
            $messageError = $e->getMessage();
            $message->setMessageError($messageError);
            $message->setStatus(MessageStatus::ERROR);
            $this->messageRepository->save($message);
            return false;
        }
    }
}
