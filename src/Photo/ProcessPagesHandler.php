<?php

declare(strict_types=1);

namespace App\Photo;

use App\Ai\CardGenerator;
use App\Ai\GenerationFailed;
use App\Entity\PhotoJob;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class ProcessPagesHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private PageStorage $storage,
        private CardGenerator $generator,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ProcessPages $message): void
    {
        $db = $this->em->getConnection();
        $pages = $db->transactional(function () use ($message): array {
            $job = $this->em->find(PhotoJob::class, $message->id, LockMode::PESSIMISTIC_WRITE);
            if (!$job || !$job->claim($message->offset, $this->clock->now())) {
                return [];
            }
            if (!$job->deck()->getAccount()->isVerified()) {
                $job->cancel();
                $this->em->flush();
                $this->storage->remove($message->id);

                return [];
            }
            $this->em->flush();

            return $job->pages();
        });
        if (!$pages) {
            return;
        }

        // Never keep a transaction open while waiting for the model.
        $error = null;
        $cards = [];
        try {
            $cards = $this->generator->generatePhotos($this->storage->read($message->id, $pages));
        } catch (GenerationFailed $failure) {
            $error = $failure->getMessage();
        }

        $this->em->clear();
        $db->transactional(function () use ($message, $cards, $error): void {
            $job = $this->em->find(PhotoJob::class, $message->id, LockMode::PESSIMISTIC_WRITE);
            if (!$job || $job->status() !== 'processing' || $job->offset() !== $message->offset || $job->expired($this->clock->now())) {
                return;
            }
            if ($error !== null) {
                $job->fail($error);
            } else {
                $job->accept($cards);
            }
            $this->em->flush();
            if ($job->status() === 'queued') {
                $this->bus->dispatch(new ProcessPages($message->id, $job->offset()));
            }
        });
        if ($error === null) {
            $this->storage->remove($message->id, $pages);
        }
    }
}
