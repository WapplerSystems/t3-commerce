<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\Currency\CurrencyService;

#[AsCommand(name: 'wscommerce:currency:update', description: 'Fetches the ECB reference exchange rates for display currencies (run daily)')]
final class CurrencyUpdateCommand extends Command
{
    public function __construct(private readonly CurrencyService $currencies)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->currencies->updateFromEcb(time());
        $output->writeln($count > 0 ? sprintf('%d exchange rates stored', $count) : '<error>ECB rates not available – the stored rates stay</error>');
        return $count > 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
