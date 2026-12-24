<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VerificationCodeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: VerificationCodeRepository::class)]
#[ORM\Index(name: 'idx_verification_code_account_created', fields: ['account', 'createdAt'])]
class VerificationCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private int $attemptsCount = 0;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $consumedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: StudentAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StudentAccount $account,
        #[ORM\Column(length: 10)]
        private string $requestedLogin,
        #[ORM\Column(length: 255)]
        private string $codeHash,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
        #[ORM\Column]
        private int $maxAttempts,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        if (preg_match(StudentAccount::LOGIN_PATTERN, $requestedLogin) !== 1) {
            throw new \InvalidArgumentException('Ожидается логин формата studXXXXXX.');
        }

        if ($maxAttempts < 1 || $expiresAt <= $createdAt) {
            throw new \InvalidArgumentException('Для кода нужны положительный срок действия и лимит попыток.');
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAccount(): StudentAccount
    {
        return $this->account;
    }

    public function getRequestedLogin(): string
    {
        return $this->requestedLogin;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getAttemptsCount(): int
    {
        return $this->attemptsCount;
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function getConsumedAt(): ?\DateTimeImmutable
    {
        return $this->consumedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function recordAttempt(): void
    {
        if ($this->consumedAt !== null || $this->attemptsCount >= $this->maxAttempts) {
            throw new \LogicException('Лимит попыток кода исчерпан или код погашен.');
        }

        ++$this->attemptsCount;
    }

    public function consume(\DateTimeImmutable $now): void
    {
        $this->consumedAt = $now;
    }
}
