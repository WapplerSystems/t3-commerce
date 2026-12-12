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
use WapplerSystems\Commerce\ImportExport\ProductImporter;

#[AsCommand(name: 'wscommerce:product:import', description: 'Imports products from CSV into a folder (add/update by SKU, or delete)')]
final class ProductImportCommand extends Command
{
    public function __construct(private readonly ProductImporter $importer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'CSV file (header row; ";" or "," as delimiter)');
        $this->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Folder of the products');
        $this->addOption('category-pid', null, InputOption::VALUE_REQUIRED, 'Folder for new categories (default: --pid)');
        $this->addOption('behavior', null, InputOption::VALUE_REQUIRED, 'update (add/update) or delete', 'update');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only check the file, write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        $pid = (int)$input->getOption('pid');
        $behavior = (string)$input->getOption('behavior');
        if ($pid <= 0 || !in_array($behavior, ['update', 'delete'], true)) {
            $output->writeln('<error>--pid is required, --behavior is update or delete</error>');
            return Command::INVALID;
        }
        $result = $this->importer->import((string)$input->getArgument('file'), $pid, (bool)$input->getOption('dry-run'), $behavior, (int)$input->getOption('category-pid'));
        $output->writeln(sprintf(
            '%s%d created, %d updated, %d deleted, %d store rows, %d language rows, %d problems',
            $result->dryRun ? '[dry run] ' : '',
            $result->created, $result->updated, $result->deleted, $result->storeRows, $result->languageRows, count($result->messages())
        ));
        foreach ($result->messages() as $message) {
            $output->writeln('<comment>' . $message . '</comment>');
        }
        return $result->hasErrors() ? Command::FAILURE : Command::SUCCESS;
    }
}
