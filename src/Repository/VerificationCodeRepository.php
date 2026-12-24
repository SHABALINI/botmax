<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\StudentAccount;
use App\Entity\VerificationCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<VerificationCode> */
final class VerificationCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VerificationCode::class);
    }

    public function latestFor(StudentAccount $account): ?VerificationCode
    {
        return $this->findOneBy(['account' => $account], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    public function deleteFor(StudentAccount $account): void
    {
        $this->createQueryBuilder('code')
            ->delete()
            ->where('code.account = :account')
            ->setParameter('account', $account)
            ->getQuery()
            ->execute();
    }
}
