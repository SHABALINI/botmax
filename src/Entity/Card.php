<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CardRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: CardRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_card_deck_external_id', fields: ['deck', 'externalId'])]
#[ORM\UniqueConstraint(name: 'uniq_card_deck_content_hash', fields: ['deck', 'contentHash'])]
class Card
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $front;

    #[ORM\Column(type: Types::TEXT)]
    private string $back;

    /** @var list<positive-int> */
    #[ORM\Column(type: Types::JSONB)]
    private array $sourcePages;

    #[ORM\Column(type: Types::GUID)]
    private string $externalId;

    #[ORM\Column(length: 64)]
    private string $contentHash;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** @param list<positive-int> $sourcePages */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: Deck::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Deck $deck,
        string $front,
        string $back,
        array $sourcePages = [],
        ?string $externalId = null,
        #[ORM\Column]
        private int $schemaVersion = 1,
    ) {
        if ($schemaVersion < 1) {
            throw new \InvalidArgumentException('Версия формата карточки должна быть положительной.');
        }

        $this->externalId = ($externalId === null ? Uuid::v7() : Uuid::fromString($externalId))->toRfc4122();
        $this->updateContent($front, $back, $sourcePages);
        $this->createdAt = $this->updatedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDeck(): Deck
    {
        return $this->deck;
    }

    public function getFront(): string
    {
        return $this->front;
    }

    public function getBack(): string
    {
        return $this->back;
    }

    /** @return list<positive-int> */
    public function getSourcePages(): array
    {
        return $this->sourcePages;
    }

    public function getExternalId(): string
    {
        return $this->externalId;
    }

    public function getSchemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @param list<positive-int> $sourcePages */
    public function updateContent(string $front, string $back, array $sourcePages): void
    {
        $front = trim(str_replace(["\r\n", "\r"], "\n", $front));
        $back = trim(str_replace(["\r\n", "\r"], "\n", $back));

        if ($front === '' || $back === '') {
            throw new \InvalidArgumentException('Обе стороны карточки должны содержать текст.');
        }

        foreach ($sourcePages as $page) {
            if (!is_int($page) || $page < 1) {
                throw new \InvalidArgumentException('Номера исходных страниц должны быть положительными целыми числами.');
            }
        }

        $sourcePages = array_unique($sourcePages);
        sort($sourcePages, SORT_NUMERIC);

        $this->contentHash = hash('sha256', json_encode([$front, $back], JSON_THROW_ON_ERROR));
        $this->front = $front;
        $this->back = $back;
        $this->sourcePages = $sourcePages;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
