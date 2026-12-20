<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Search\ProductIndexer;

/** Full rebuild of the product search (index swap, no gap) or an update of single products. Scheduler: nightly. */
#[AsCommand(name: 'wscommerce:search:index', description: 'Rebuilds the product search index (Meilisearch) or updates single products')]
final class SearchIndexCommand extends Command
{
    public function __construct(
        private readonly ProductIndexer $indexer,
        private readonly SiteFinder $siteFinder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Only this site (identifier)');
        $this->addOption('product', null, InputOption::VALUE_REQUIRED, 'Only these products (uids, comma separated)');
        $this->addOption('settings', null, InputOption::VALUE_NONE, 'Only the index settings (after changing synonyms or stop words), no documents');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $sites = $this->indexer->sites();
        if ($sites === []) {
            $output->writeln('No site with commerce.search.enabled (and a Meilisearch URL).');
            return Command::SUCCESS;
        }
        $start = microtime(true);
        if ($input->getOption('settings')) {
            $site = $input->getOption('site') ? $this->siteFinder->getSiteByIdentifier((string)$input->getOption('site')) : null;
            $output->writeln(sprintf('Settings of %d index(es) updated in %.1f s.', $this->indexer->updateSettings($site), microtime(true) - $start));
            return Command::SUCCESS;
        }
        if ($input->getOption('product')) {
            $count = $this->indexer->update(GeneralUtility::intExplode(',', (string)$input->getOption('product'), true));
        } else {
            $site = $input->getOption('site') ? $this->siteFinder->getSiteByIdentifier((string)$input->getOption('site')) : null;
            $count = $this->indexer->rebuild($site);
            foreach ($this->indexer->skippedSites() as $skipped) {
                $output->writeln(sprintf('Site %s: a rebuild is already running – it builds once more and takes the latest changes.', $skipped));
            }
        }
        $output->writeln(sprintf('%d document(s) indexed in %.1f s.', $count, microtime(true) - $start));
        return Command::SUCCESS;
    }
}
