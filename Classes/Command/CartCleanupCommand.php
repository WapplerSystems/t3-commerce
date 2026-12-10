<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\Cart\CartRepository;

/** Deletes abandoned carts. Run daily (scheduler task "Execute console commands" or cron). */
#[AsCommand('wscommerce:cart:cleanup', 'Deletes guest carts and customer carts that were not touched for a while')]
final class CartCleanupCommand extends Command
{
    public function __construct(private readonly CartRepository $carts)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        // the guest cookie lives 30 days after the last change: an older guest cart cannot be reached any more
        $this->addOption('guest-days', null, InputOption::VALUE_REQUIRED, 'Guest carts older than this', '30');
        $this->addOption('customer-days', null, InputOption::VALUE_REQUIRED, 'Customer carts older than this', '180');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $guest = max(1, (int)$input->getOption('guest-days'));
        $customer = max(1, (int)$input->getOption('customer-days'));
        $deleted = $this->carts->deleteStale($guest, $customer);
        $output->writeln(sprintf('Deleted %d carts (guests > %d days, customers > %d days untouched).', $deleted, $guest, $customer));
        return Command::SUCCESS;
    }
}
