<?php

declare(strict_types=1);

namespace App\Entity;

use App\Verification\VerificationReply;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_verification_receipt_received', fields: ['receivedAt'])]
class VerificationMessageReceipt
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        private string $id,
        #[ORM\Column(length: 32, enumType: VerificationReply::class)]
        private VerificationReply $reply,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $receivedAt,
    ) {
    }

    public function getReply(): VerificationReply
    {
        return $this->reply;
    }
}
