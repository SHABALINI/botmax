<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_photo_expiry', fields: ['expiresAt'])]
class PhotoJob
{
    public const MAX_PAGES = 5;
    public const BATCH_SIZE = 2;
    public const TTL = 3600;

    #[ORM\Column(length: 12)]
    private string $status = 'queued';

    #[ORM\Column]
    private int $processed = 0;

    #[ORM\Column(type: Types::JSONB)]
    private array $cards = [];

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $saveHash = null;

    #[ORM\Column]
    private int $added = 0;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: Deck::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Deck $deck,
        #[ORM\Column(length: 64)]
        private string $fingerprint,
        #[ORM\Column]
        private int $total,
        \DateTimeImmutable $now,
    ) {
        $this->expiresAt = $now->modify('+'.self::TTL.' seconds');
    }

    public function deck(): Deck
    {
        return $this->deck;
    }

    public function matches(string $fingerprint): bool
    {
        return hash_equals($this->fingerprint, $fingerprint);
    }

    public function expired(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function offset(): int
    {
        return $this->processed;
    }

    public function pages(): array
    {
        return range($this->processed + 1, min($this->processed + self::BATCH_SIZE, $this->total));
    }

    public function claim(int $offset, \DateTimeImmutable $now): bool
    {
        // A worker killed mid-request will be redelivered after 300 seconds.
        $stale = $this->status === 'processing' && $this->startedAt <= $now->modify('-240 seconds');
        if ($this->processed !== $offset || ($this->status !== 'queued' && !$stale) || $this->expired($now)) {
            return false;
        }
        $this->startedAt = $now;
        $this->status = 'processing';

        return true;
    }

    public function accept(array $cards): void
    {
        $unique = [];
        foreach (array_merge($this->cards, $cards) as $card) {
            $key = json_encode([$card['front'], $card['back']], JSON_THROW_ON_ERROR);
            if (isset($unique[$key])) {
                $card['sourcePages'] = array_values(array_unique(array_merge($unique[$key]['sourcePages'], $card['sourcePages'])));
            }
            $unique[$key] = $card;
        }
        $this->cards = array_values($unique);
        $this->processed += count($this->pages());
        $this->status = $this->processed < $this->total ? 'queued' : 'ready';
        if ($this->status === 'ready' && !$this->cards) {
            $this->status = 'empty';
        }
    }

    public function fail(string $error): void
    {
        $this->status = 'failed';
        $this->error = $error;
    }

    public function retry(): void
    {
        $this->status = 'queued';
        $this->error = null;
    }

    public function finish(string $hash, int $added): void
    {
        $this->status = 'saved';
        $this->saveHash = $hash;
        $this->added += $added;
        $this->cards = [];
    }

    public function resolve(int $index, string $hash, int $added): void
    {
        // Preserve original positions in the JSON array for retries and other open clients.
        $this->cards[$index] = ['decisionHash' => $hash];
        if (!$this->pendingCards()) {
            $this->finish($hash, $added);
            return;
        }
        $this->added += $added;
    }

    public function resolved(int $index, string $hash): bool
    {
        return ($this->cards[$index]['decisionHash'] ?? null) === $hash;
    }

    public function pendingCards(): array
    {
        $pending = [];
        foreach ($this->cards as $index => $card) {
            if (!isset($card['decisionHash'])) {
                $pending[$index] = ['index' => $index] + $card;
            }
        }

        return $pending;
    }

    public function alreadySaved(string $hash): bool
    {
        return $this->saveHash === $hash;
    }

    public function cancel(): void
    {
        $this->status = 'cancelled';
        $this->cards = [];
    }

    public function snapshot(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'processed' => $this->processed,
            'total' => $this->total,
            'error' => $this->error,
            'cards' => $this->status === 'ready' ? array_values($this->pendingCards()) : [],
            'added' => $this->added,
            'expiresAt' => $this->expiresAt->format(DATE_ATOM),
        ];
    }
}
