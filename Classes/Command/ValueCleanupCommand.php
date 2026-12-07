<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\Value\ValueRepository;

#[AsCommand('wscommerce:values:cleanup', 'Removes attribute values whose product, attribute or option no longer exists')]
final class ValueCleanupCommand extends Command
{
    public function __construct(private readonly ValueRepository $values)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count, do not delete');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool)$input->getOption('dry-run');
        $total = 0;
        foreach ($this->values->removeOrphans($dryRun) as $reference => $count) {
            if ($count > 0) {
                $output->writeln(sprintf('%s: %d', $reference, $count));
            }
            $total += $count;
        }
        $output->writeln(sprintf('%s %d orphaned value rows', $dryRun ? 'Found' : 'Removed', $total));
        return Command::SUCCESS;
    }
}
