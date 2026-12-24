<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DeckRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: DeckRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_deck_account_external_id', fields: ['account', 'externalId'])]
class Deck
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::GUID)]
    private string $externalId;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: StudentAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StudentAccount $account,
        string $title,
        ?string $externalId = null,
        #[ORM\Column]
        private int $schemaVersion = 1,
    ) {
        if ($schemaVersion < 1) {
            throw new \InvalidArgumentException('Версия формата колоды должна быть положительной.');
        }

        $this->externalId = ($externalId === null ? Uuid::v7() : Uuid::fromString($externalId))->toRfc4122();
        $this->rename($title);
        $this->createdAt = $this->updatedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): StudentAccount
    {
        return $this->account;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getExternalId(): string
    {
        return $this->externalId;
    }

    public function getSchemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function rename(string $title): void
    {
        $title = trim($title);

        if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
            throw new \InvalidArgumentException('Название колоды должно содержать от 1 до 255 символов.');
        }

        $this->title = $title;
        $this->touch();
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
