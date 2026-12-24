<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Card;
use App\Entity\StudentAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Card> */
final class CardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Card::class);
    }

    public function findOwned(int $id, int $deckId, StudentAccount $account): ?Card
    {
        if ($id > 2147483647 || $deckId > 2147483647) {
            return null;
        }

        return $this->createQueryBuilder('card')
            ->innerJoin('card.deck', 'deck')
            ->where('card.id = :id', 'deck.id = :deckId', 'deck.account = :account')
            ->setParameter('id', $id)
            ->setParameter('deckId', $deckId)
            ->setParameter('account', $account)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
