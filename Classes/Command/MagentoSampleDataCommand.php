<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Magento\MagentoSampleImporter;
use WapplerSystems\Commerce\Magento\MagentoSampleOrders;
use WapplerSystems\Commerce\Magento\MagentoStoreBuilder;

#[AsCommand('wscommerce:magento:sample', 'Imports the Magento 2 sample data ("Luma") – into a new English store or a folder of an existing one')]
final class MagentoSampleDataCommand extends Command
{
    public function __construct(
        private readonly MagentoSampleImporter $importer,
        private readonly MagentoStoreBuilder $builder,
        private readonly MagentoSampleOrders $orders,
        private readonly SiteFinder $siteFinder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The sample data is not part of the extension. Get it first:
              git clone --depth 1 https://github.com/magento/magento2-sample-data.git /tmp/magento2-sample-data

            New store (root page, pages per category, site with USD / USA):
              wscommerce:magento:sample /tmp/magento2-sample-data --create-site=luma --base=https://luma.example.com/ --sets=my/theme-set
            Into a folder of an existing store:
              wscommerce:magento:sample /tmp/magento2-sample-data --folder=123 --site=main
            HELP);
        $this->addArgument('dir', InputArgument::REQUIRED, 'checkout of github.com/magento/magento2-sample-data');
        $this->addOption('create-site', null, InputOption::VALUE_REQUIRED, 'identifier of a new store to create');
        $this->addOption('base', null, InputOption::VALUE_REQUIRED, 'base URL of the new store');
        $this->addOption('sets', null, InputOption::VALUE_REQUIRED, 'further site sets of the new store (layout), comma separated', '');
        $this->addOption('folder', null, InputOption::VALUE_REQUIRED, 'existing storage folder (instead of --create-site)');
        $this->addOption('site', null, InputOption::VALUE_REQUIRED, 'existing store for rules, wish list and orders (with --folder)');
        $this->addOption('image-storage', null, InputOption::VALUE_REQUIRED, 'public FAL storage for the product images', '1');
        $this->addOption('download-storage', null, InputOption::VALUE_REQUIRED, 'non-public FAL storage for the download files (0 = links without files)', '0');
        $this->addOption('no-orders', null, InputOption::VALUE_NONE, 'do not place the sample orders');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        $dir = (string)$input->getArgument('dir');
        $identifier = (string)$input->getOption('create-site');
        $log = static fn(string $line) => $output->writeln('  ' . $line);
        $started = microtime(true);

        if ($identifier !== '') {
            $base = (string)$input->getOption('base');
            if ($base === '') {
                $output->writeln('<error>--base is required with --create-site</error>');
                return Command::INVALID;
            }
            ['root' => $root, 'folder' => $folder] = $this->builder->createRoot('Luma');
            $output->writeln(sprintf('Root page %d, storage folder %d', $root, $folder));
            $site = $identifier;
        } else {
            $folder = (int)$input->getOption('folder');
            $site = (string)$input->getOption('site');
            if ($folder <= 0 || $site === '') {
                $output->writeln('<error>--create-site or --folder and --site are required</error>');
                return Command::INVALID;
            }
        }

        $stats = $this->importer->import($dir, $folder, $site, (int)$input->getOption('image-storage'), (int)$input->getOption('download-storage'), $log);

        if ($identifier !== '') {
            $sets = array_values(array_filter(array_map('trim', explode(',', (string)$input->getOption('sets')))));
            $pages = $this->builder->createStore($identifier, (string)$input->getOption('base'), $root, $folder, $sets);
            $output->writeln(sprintf('Store "%s": %d pages, site configuration written', $identifier, count($pages)));
        }
        if (!$input->getOption('no-orders')) {
            $this->orders->place($dir, $this->siteFinder->getSiteByIdentifier($site), $folder, $log);
        }

        $problems = $stats['problems'] ?? [];
        $output->writeln(sprintf('Done in %d s. %d problems%s', (int)(microtime(true) - $started), count($problems), $problems === [] ? '' : ':'));
        $shown = $output->isVerbose() ? $problems : array_slice($problems, 0, 40);
        foreach ($shown as $problem) {
            $output->writeln('  - ' . $problem);
        }
        if (count($problems) > count($shown)) {
            $output->writeln(sprintf('  … and %d more (all with -v)', count($problems) - count($shown)));
        }
        return Command::SUCCESS;
    }
}
