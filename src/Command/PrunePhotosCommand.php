<?php

declare(strict_types=1);

namespace App\Command;

use App\Photo\PageStorage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

#[AsCommand(name: 'app:photos:prune', description: 'Удалить просроченные задания и временные фото')]
final class PrunePhotosCommand
{
    private int $next = 0;

    public function __construct(
        private readonly PageStorage $storage,
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    #[AsEventListener]
    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if (time() >= $this->next) {
            $this->next = time() + 60;
            $this->__invoke();
        }
    }

    public function __invoke(): int
    {
        $now = $this->clock->now();
        $expired = $this->db->fetchFirstColumn('DELETE FROM photo_job WHERE expires_at <= ? RETURNING id', [$now], [Types::DATETIMETZ_IMMUTABLE]);
        foreach ($expired as $id) {
            $this->storage->remove($id);
        }
        // Also clean up orphaned files after a deck deletion or interrupted upload.
        $this->storage->prune($now->getTimestamp());

        return 0;
    }
}
