<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_ai_generation_created', fields: ['createdAt'])]
class AiGeneration
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: StudentAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StudentAccount $account,
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $requestId,
        #[ORM\Column(length: 64)]
        private string $fingerprint,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public function matches(string $fingerprint): bool
    {
        return hash_equals($this->fingerprint, $fingerprint);
    }
}
