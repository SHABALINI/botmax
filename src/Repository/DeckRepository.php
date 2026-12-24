<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Deck;
use App\Entity\StudentAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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

    public function findOwned(int $id, StudentAccount $account): ?Deck
    {
        if ($id > 2147483647) {
            return null;
        }

        return $this->findOneBy(['id' => $id, 'account' => $account]);
    }
}
