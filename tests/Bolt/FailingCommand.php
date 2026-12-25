<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Bolt;

use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'test:fail')]
final class FailingCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('how', InputArgument::REQUIRED);
        $this->addArgument('password', InputArgument::OPTIONAL);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = [];
        while ($input->getArgument('how') === 'memory') {
            $rows[] = str_repeat('x', 1_000_000);
        }

        throw new RuntimeException('The import broke');
    }
}
