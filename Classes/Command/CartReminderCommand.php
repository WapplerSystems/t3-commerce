<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Cart\CartReminder;

/** Run every 15–60 minutes (scheduler or cron): sends the due cart reminders of all sites with reminders enabled. */
#[AsCommand('wscommerce:cart:remind', 'Sends cart reminder e-mails (customers who consented in the checkout, once per cart)')]
final class CartReminderCommand extends Command
{
    public function __construct(
        private readonly CartReminder $reminder,
        private readonly SiteFinder $siteFinder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Only this site identifier');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the due reminders');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $only = (string)($input->getOption('site') ?? '');
        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($only !== '' && $site->getIdentifier() !== $only) {
                continue;
            }
            if (!CartReminder::isEnabled($site)) {
                continue;
            }
            $count = $this->reminder->sendDue($site, (bool)$input->getOption('dry-run'));
            $output->writeln(sprintf('%s: %d reminder(s) %s', $site->getIdentifier(), $count, $input->getOption('dry-run') ? 'due' : 'sent'));
        }
        return Command::SUCCESS;
    }
}
