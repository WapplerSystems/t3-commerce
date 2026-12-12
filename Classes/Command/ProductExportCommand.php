<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\ImportExport\ProductExporter;

#[AsCommand(name: 'wscommerce:product:export', description: 'Writes the products of a folder as CSV (the format the import reads)')]
final class ProductExportCommand extends Command
{
    public function __construct(private readonly ProductExporter $exporter)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'CSV file to write ("-" = standard output)');
        $this->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Folder with the products');
        $this->addOption('delimiter', null, InputOption::VALUE_REQUIRED, 'Cell delimiter', ';');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pid = (int)$input->getOption('pid');
        if ($pid <= 0) {
            $output->writeln('<error>--pid is required</error>');
            return Command::INVALID;
        }
        $file = (string)$input->getArgument('file');
        $stream = $file === '-' ? STDOUT : @fopen($file, 'w');
        if ($stream === false) {
            $output->writeln('<error>Cannot write ' . $file . '</error>');
            return Command::FAILURE;
        }
        $count = $this->exporter->export($pid, $stream, (string)$input->getOption('delimiter') === ',' ? ',' : ';');
        if ($file !== '-') {
            fclose($stream);
            $output->writeln(sprintf('%d products written to %s', $count, $file));
        }
        return Command::SUCCESS;
    }
}
