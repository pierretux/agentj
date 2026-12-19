<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'quarantine')]
#[ORM\Entity]
class Quarantine extends BaseQuarantine
{
    #[ORM\ManyToOne(inversedBy: 'quarantineChunks')]
    // The columns must be in the same order as the identifier of the message,
    // otherwise Doctrine doesn't recognize the messages already loaded.
    #[ORM\JoinColumn(name: 'partition_tag', referencedColumnName: 'partition_tag', onDelete: 'CASCADE')]
    #[ORM\JoinColumn(name: 'mail_id', referencedColumnName: 'mail_id', onDelete: 'CASCADE')]
    private ?Message $message;

    public function getMessage(): Message
    {
        return $this->message;
    }

    public function setMessage(Message $message): self
    {
        $this->message = $message;

        return $this;
    }
}
