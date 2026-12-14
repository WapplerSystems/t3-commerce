<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\Webhook\WebhookSender;

#[AsCommand('wscommerce:webhooks:send', 'Delivers queued webhook events (run every minute) and removes old delivery entries')]
final class WebhookSendCommand extends Command
{
    public function __construct(private readonly WebhookSender $sender)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'deliveries per run', '200');
        $this->addOption('keep-days', null, InputOption::VALUE_REQUIRED, 'keep delivered entries this many days (failed ones three times as long)', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->sender->sendDue(max(1, (int)$input->getOption('limit')));
        $pruned = $this->sender->prune(max(1, (int)$input->getOption('keep-days')));
        $output->writeln(sprintf('delivered %d, to retry %d, failed %d, removed %d old entries', $count['delivered'], $count['retry'], $count['failed'], $pruned));
        return Command::SUCCESS;
    }
}
