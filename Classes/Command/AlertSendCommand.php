<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\Alert\ProductAlertService;

#[AsCommand(name: 'wscommerce:alert:send', description: 'Sends product alerts (back in stock, lower price) and removes unconfirmed ones after 7 days')]
final class AlertSendCommand extends Command
{
    public function __construct(private readonly ProductAlertService $alerts)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->alerts->send();
        $output->writeln(sprintf('%d back-in-stock and %d price alerts sent, %d unconfirmed removed', $result['stock'], $result['price'], $result['removed']));
        return Command::SUCCESS;
    }
}
