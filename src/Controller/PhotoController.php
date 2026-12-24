<?php

declare(strict_types=1);

namespace App\Controller;

use App\Ai\CardGenerator;
use App\Ai\GenerationFailed;
use App\Ai\GenerationQuota;
use App\Entity\PhotoJob;
use App\Entity\StudentAccount;
use App\Photo\PageStorage;
use App\Photo\ProcessPages;
use App\Photo\SavePhotoCards;
use App\Repository\CardRepository;
use App\Repository\DeckRepository;
use App\Study\DeckJson;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/api/decks/{deckId}/photo-jobs', name: 'api_photos_', requirements: ['deckId' => '[1-9][0-9]{0,9}', 'id' => '[a-f0-9-]{36}'])]
final readonly class PhotoController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(
        private EntityManagerInterface $em,
        private DeckRepository $decks,
        private GenerationQuota $quota,
        private CardGenerator $generator,
        private PageStorage $storage,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request, int $deckId, #[CurrentUser] StudentAccount $account, CardRepository $cards): JsonResponse
    {
        $deck = $this->decks->findOwned($deckId, $account);
        if (!$deck) {
            return $this->error('not_found', 404);
        }
        if (!$this->generator->isConfigured()) {
            return $this->error('ai_unavailable', 503);
        }
        $id = $request->request->all()['request_id'] ?? null;
        if (!is_string($id) || !Uuid::isValid($id, Uuid::FORMAT_RFC_4122)) {
            return $this->error('invalid_photo', 400);
        }
        $id = strtolower($id);
        $written = false;
        try {
            $images = $this->storage->sanitize($request->files->get('pages'));
            $fingerprint = hash('sha256', implode('', array_map(static fn (string $jpeg): string => hash('sha256', $jpeg), $images)));

            return $this->em->getConnection()->transactional(function () use ($id, $deckId, $account, $cards, $images, $fingerprint, &$written): JsonResponse {
                $deck = $this->decks->findOwned($deckId, $account, forUpdate: true);
                if (!$deck) {
                    return $this->error('not_found', 404);
                }
                $existing = $this->em->find(PhotoJob::class, $id);
                if ($existing) {
                    if ($existing->deck() !== $deck || $existing->expired($this->clock->now())) {
                        return $this->error('not_found', 404);
                    }

                    return $existing->matches($fingerprint) ? $this->snapshot($existing) : $this->error('photo_conflict', 409);
                }
                if ($cards->count(['deck' => $deck]) >= DeckJson::MAX_CARDS) {
                    return $this->error('deck_full', 409);
                }
                $this->quota->reservePhotos($account, (int) ceil(count($images) / PhotoJob::BATCH_SIZE));
                $job = new PhotoJob($id, $deck, $fingerprint, count($images), $this->clock->now());
                $this->em->persist($job);
                $this->em->flush();
                $this->storage->write($id, $images);
                $written = true;
                $this->bus->dispatch(new ProcessPages($id, 0));

                return $this->snapshot($job, 202);
            });
        } catch (\Throwable $e) {
            if ($written) {
                $this->storage->remove($id);
            }
            if ($e instanceof GenerationFailed) {
                return $this->error($e->getMessage(), $e->getCode());
            }
            if ($e instanceof UniqueConstraintViolationException) {
                return $this->error('photo_conflict', 409);
            }
            throw $e;
        }
    }

    #[Route('', name: 'latest', methods: ['GET'])]
    public function latest(int $deckId, #[CurrentUser] StudentAccount $account): JsonResponse
    {
        $deck = $this->decks->findOwned($deckId, $account);
        if (!$deck) {
            return $this->error('not_found', 404);
        }
        $job = $this->em->createQueryBuilder()
            ->select('j')->from(PhotoJob::class, 'j')
            ->where('j.deck = :deck', 'j.expiresAt > :now', 'j.status IN (:active)')
            ->setParameter('deck', $deck)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('active', ['queued', 'processing', 'failed', 'ready'])
            ->orderBy('j.expiresAt', 'DESC')->addOrderBy('j.id', 'DESC')
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return new JsonResponse(['job' => $job?->snapshot()], 200, self::HEADERS);
    }

    #[Route('/{id}', name: 'status', methods: ['GET'])]
    #[Route('/{id}', name: 'cancel', methods: ['DELETE'])]
    #[Route('/{id}/retry', name: 'retry', methods: ['POST'])]
    #[Route('/{id}/save', name: 'save', methods: ['POST'])]
    public function job(Request $request, int $deckId, string $id, #[CurrentUser] StudentAccount $account, SavePhotoCards $saver): JsonResponse
    {
        if (!Uuid::isValid($id, Uuid::FORMAT_RFC_4122)) {
            return $this->error('not_found', 404);
        }
        $read = $request->attributes->get('_route') === 'api_photos_status';
        try {
            $response = $this->em->getConnection()->transactional(function () use ($deckId, $id, $account, $request, $read, $saver): JsonResponse {
                $deck = $this->decks->findOwned($deckId, $account, forUpdate: !$read);
                $job = $deck ? $this->em->find(PhotoJob::class, $id, $read ? LockMode::NONE : LockMode::PESSIMISTIC_WRITE) : null;
                if (!$job || $job->deck() !== $deck || $job->expired($this->clock->now())) {
                    return $this->error('not_found', 404);
                }
                if ($read) {
                    return $this->snapshot($job);
                }
                if ($request->isMethod('DELETE')) {
                    if ($job->status() !== 'saved') {
                        $job->cancel();
                    }
                } elseif ($request->attributes->get('_route') === 'api_photos_save') {
                    $saver->save($job, $request);
                } elseif ($request->attributes->get('_route') === 'api_photos_retry' && $job->status() === 'failed') {
                    if ($job->snapshot()['error'] === 'photo_missing') {
                        return $this->error('photo_missing', 410);
                    }
                    if (!$this->generator->isConfigured()) {
                        return $this->error('ai_unavailable', 503);
                    }
                    $this->quota->reservePhotos($account, 1);
                    $job->retry();
                    $this->bus->dispatch(new ProcessPages($id, $job->offset()));
                }
                $this->em->flush();

                return $this->snapshot($job);
            });
            if ($request->isMethod('DELETE') && $response->isSuccessful()) {
                $this->storage->remove($id);
            }

            return $response;
        } catch (GenerationFailed $e) {
            return $this->error($e->getMessage(), $e->getCode());
        } catch (\InvalidArgumentException|\JsonException) {
            return $this->error('invalid_data', 400);
        }
    }

    private function snapshot(PhotoJob $job, int $code = 200): JsonResponse
    {
        return new JsonResponse($job->snapshot(), $code, self::HEADERS);
    }

    private function error(string $code, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code], $status, self::HEADERS);
    }
}
