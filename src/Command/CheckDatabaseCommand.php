<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:db:check', description: 'Проверить подключение к PostgreSQL')]
final class CheckDatabaseCommand
{
    public function __construct(private readonly ManagerRegistry $doctrine)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        try {
            $this->doctrine->getConnection()->executeQuery('SELECT 1');
        } catch (\Throwable) {
            $output->writeln('<error>Не удалось подключиться к PostgreSQL.</error>');

            return Command::FAILURE;
        }

        $output->writeln('<info>Подключение к PostgreSQL работает.</info>');

        return Command::SUCCESS;
    }
}
