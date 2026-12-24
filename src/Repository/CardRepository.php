<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Card;
use App\Entity\Deck;
use App\Entity\StudentAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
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

    /** @return list<Card> */
    public function findForDeck(Deck $deck): array
    {
        return $this->findBy(['deck' => $deck], ['id' => 'ASC']);
    }

    /** @return array<int, array{total: int, due: int, reviewed: int}> */
    public function counts(StudentAccount $account, \DateTimeImmutable $now, ?Deck $deck = null): array
    {
        $query = $this->createQueryBuilder('card')
            ->select('deck.id AS id', 'COUNT(card.id) AS total')
            ->addSelect('SUM(CASE WHEN card.dueAt IS NULL OR card.dueAt <= :now THEN 1 ELSE 0 END) AS due')
            ->addSelect('SUM(CASE WHEN card.reviewCount > 0 THEN 1 ELSE 0 END) AS reviewed')
            ->innerJoin('card.deck', 'deck')
            ->where('deck.account = :account')
            ->groupBy('deck.id')
            ->setParameter('account', $account)
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE);

        if ($deck !== null) {
            $query->andWhere('card.deck = :deck')->setParameter('deck', $deck);
        }

        $counts = [];
        foreach ($query->getQuery()->getArrayResult() as $row) {
            $counts[$row['id']] = ['total' => (int) $row['total'], 'due' => (int) $row['due'], 'reviewed' => (int) $row['reviewed']];
        }

        return $counts;
    }
}
