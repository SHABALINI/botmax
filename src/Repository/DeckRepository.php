<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Deck;
use App\Entity\StudentAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Deck> */
final class DeckRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Deck::class);
    }

    /** @return list<Deck> */
    public function findForAccount(StudentAccount $account): array
    {
        return $this->findBy(['account' => $account], ['updatedAt' => 'DESC', 'id' => 'DESC']);
    }

    public function findOwned(int $id, StudentAccount $account, bool $forUpdate = false): ?Deck
    {
        if ($id > 2147483647) {
            return null;
        }

        return $this->ownedQuery($account, 'id', $id, $forUpdate);
    }

    public function findForImport(string $externalId, StudentAccount $account): ?Deck
    {
        return $this->ownedQuery($account, 'externalId', $externalId, true);
    }

    private function ownedQuery(StudentAccount $account, string $field, int|string $value, bool $forUpdate): ?Deck
    {
        $query = $this->createQueryBuilder('deck')
            ->where('deck.account = :account', 'deck.'.$field.' = :value')
            ->setParameter('account', $account)
            ->setParameter('value', $value)
            ->getQuery();

        return $query->setLockMode($forUpdate ? LockMode::PESSIMISTIC_WRITE : LockMode::NONE)->getOneOrNullResult();
    }
}
