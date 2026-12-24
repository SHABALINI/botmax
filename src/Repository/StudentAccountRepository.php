<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\StudentAccount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<StudentAccount> */
final class StudentAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StudentAccount::class);
    }

    /** @return array{StudentAccount, bool} */
    public function getOrCreateForUpdate(int $maxUserId, \DateTimeImmutable $now): array
    {
        $inserted = $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO student_account (max_user_id, created_at, updated_at)
             VALUES (:maxId, :now, :now) ON CONFLICT (max_user_id) DO NOTHING',
            ['maxId' => $maxUserId, 'now' => $now],
            ['maxId' => Types::BIGINT, 'now' => Types::DATETIMETZ_IMMUTABLE],
        );

        $account = $this->createQueryBuilder('account')
            ->where('account.maxUserId = :maxId')
            ->setParameter('maxId', $maxUserId, Types::BIGINT)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleResult();

        return [$account, $inserted === 1];
    }
}
