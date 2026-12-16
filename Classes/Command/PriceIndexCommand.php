<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Pricing\PriceIndex\PriceIndexer;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Search\SearchIndexQueue;

#[AsCommand('wscommerce:price:index', 'Keeps the price index current (run every minute): products whose prices changed by time, products without rows')]
final class PriceIndexCommand extends Command
{
    public function __construct(
        private readonly PriceIndexer $indexer,
        private readonly SearchIndexQueue $queue,
        private readonly CacheManager $cacheManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('rebuild', null, InputOption::VALUE_NONE, 'recompute every product');
        $this->addOption('product', null, InputOption::VALUE_REQUIRED, 'recompute these products (comma separated uids)');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'products per run', '500');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('rebuild')) {
            $output->writeln(sprintf('%d products indexed', $this->indexer->rebuild()));
            return Command::SUCCESS;
        }
        if ((string)$input->getOption('product') !== '') {
            $output->writeln(sprintf('%d products indexed', $this->indexer->reindex(GeneralUtility::intExplode(',', (string)$input->getOption('product'), true))));
            return Command::SUCCESS;
        }
        $limit = max(1, (int)$input->getOption('limit'));
        // a special price, rule period or start / end time was reached: like a change of these products – price index,
        // search index (price sorting) and the cached pages that show them
        $due = $this->indexer->due($limit);
        if ($due !== []) {
            $this->queue->products($due);
            $tags = array_map(static fn(int $uid) => ProductRowRepository::TABLE . '_' . $uid, $due);
            $this->cacheManager->flushCachesInGroupByTags('pages', [...$tags, ProductRowRepository::TABLE]);
        }
        $filled = $this->indexer->fillMissing(max(0, $limit - count($due)));
        $output->writeln(sprintf('%d products changed by time, %d indexed anew', count($due), $filled));
        return Command::SUCCESS;
    }
}
