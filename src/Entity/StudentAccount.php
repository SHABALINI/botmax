<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\StudentAccountRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: StudentAccountRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_student_account_max_user_id', fields: ['maxUserId'])]
#[ORM\UniqueConstraint(name: 'uniq_student_account_login', fields: ['login'])]
class StudentAccount implements UserInterface
{
    public const LOGIN_PATTERN = '/\Astud[0-9]{6}\z/';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $login = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Column(type: Types::BIGINT)]
        private int $maxUserId,
    ) {
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->id;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }

    public function getMaxUserId(): int
    {
        return $this->maxUserId;
    }

    public function getLogin(): ?string
    {
        return $this->login;
    }

    public function isVerified(): bool
    {
        return $this->verifiedAt !== null;
    }

    public function getVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->verifiedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function confirmLogin(string $login, \DateTimeImmutable $verifiedAt): void
    {
        if ($this->isVerified()) {
            throw new \LogicException('Аккаунт уже привязан к студенческому логину.');
        }

        if (preg_match(self::LOGIN_PATTERN, $login) !== 1) {
            throw new \InvalidArgumentException('Ожидается логин формата studXXXXXX.');
        }

        $this->login = $login;
        $this->verifiedAt = $this->updatedAt = $verifiedAt;
    }
}
