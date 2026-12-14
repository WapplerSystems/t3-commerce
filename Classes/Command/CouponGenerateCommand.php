<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WapplerSystems\Commerce\Promotion\CouponGenerator;

/**
 * Generates a coupon series for a cart rule ("generated codes" switched on) and prints the new codes, one per line –
 * e.g. for a mailing: `… wscommerce:coupon:generate --rule=12 --count=500 --prefix=XMAS- > codes.csv`.
 */
#[AsCommand('wscommerce:coupon:generate', 'Generates coupon codes for a cart rule and prints them')]
final class CouponGenerateCommand extends Command
{
    public function __construct(private readonly CouponGenerator $generator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('rule', null, InputOption::VALUE_REQUIRED, 'uid of the cart rule');
        $this->addOption('count', null, InputOption::VALUE_REQUIRED, 'Number of codes (max. ' . CouponGenerator::MAX_COUNT . ')', '1');
        $this->addOption('length', null, InputOption::VALUE_REQUIRED, 'Random characters per code (6–32)', '10');
        $this->addOption('prefix', null, InputOption::VALUE_REQUIRED, 'Fixed start of every code', '');
        $this->addOption('uses', null, InputOption::VALUE_REQUIRED, 'Uses per code, 0 = only the limits of the rule', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $codes = $this->generator->generate(
                (int)$input->getOption('rule'),
                (int)$input->getOption('count'),
                (int)$input->getOption('length'),
                (string)$input->getOption('prefix'),
                (int)$input->getOption('uses'),
            );
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            ($output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        foreach ($codes as $code) {
            $output->writeln($code);
        }
        return Command::SUCCESS;
    }
}
