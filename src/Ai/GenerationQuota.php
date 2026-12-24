<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\AiGeneration;
use App\Entity\StudentAccount;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class GenerationQuota
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private CacheItemPoolInterface $cache,
        private int $hourlyLimit,
    ) {
    }

    /**
     * Reserve before calling the provider, including for failed calls. Never hold
     * the account lock while waiting on the network.
     */
    public function run(StudentAccount $account, ?string $clientId, string $fingerprint, callable $generate): array
    {
        $requestId = $clientId === null ? Uuid::v4()->toRfc4122() : strtolower($clientId);
        $fresh = $this->reserve($account, $requestId, $fingerprint, 1);

        if ($clientId === null) {
            return $generate();
        }

        $item = $this->cache->getItem('ai.'.hash('sha256', $account->getId().':'.$requestId.':'.$fingerprint));
        if (!$fresh) {
            if (!$item->isHit()) {
                throw new GenerationFailed('ai_request_conflict', 409);
            }

            return $item->get();
        }

        $cards = $generate();
        $this->cache->save($item->set($cards)->expiresAfter(600));

        return $cards;
    }

    public function reservePhotos(StudentAccount $account, int $batches): void
    {
        $id = Uuid::v4()->toRfc4122();
        $this->reserve($account, $id, hash('sha256', 'photo:'.$id), $batches);
    }

    private function reserve(StudentAccount $account, string $requestId, string $fingerprint, int $units): bool
    {
        return $this->em->getConnection()->transactional(function () use ($account, $requestId, $fingerprint, $units): bool {
            $this->em->lock($account, LockMode::PESSIMISTIC_WRITE);
            $now = $this->clock->now();
            $this->em->createQuery('DELETE FROM '.AiGeneration::class.' g WHERE g.createdAt <= :cutoff')
                ->setParameter('cutoff', $now->sub(new \DateInterval('PT1H')), Types::DATETIMETZ_IMMUTABLE)
                ->execute();

            $existing = $this->em->find(AiGeneration::class, ['account' => $account, 'requestId' => $requestId]);
            if ($existing !== null) {
                if (!$existing->matches($fingerprint)) {
                    throw new GenerationFailed('ai_request_conflict', 409);
                }

                return false;
            }
            if ($this->em->getRepository(AiGeneration::class)->count(['account' => $account]) + $units > $this->hourlyLimit) {
                throw new GenerationFailed('ai_quota_exceeded', 429);
            }
            for ($i = 0; $i < $units; ++$i) {
                $id = $i === 0 ? $requestId : Uuid::v4()->toRfc4122();
                $this->em->persist(new AiGeneration($account, $id, $fingerprint, $now));
            }
            $this->em->flush();

            return true;
        });
    }
}
