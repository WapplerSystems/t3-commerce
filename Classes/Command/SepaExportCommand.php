<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Payment\Provider\SepaDebitProvider;
use WapplerSystems\Commerce\Payment\Sepa\Pain008Builder;
use WapplerSystems\Commerce\Payment\Sepa\SepaSettings;

/**
 * Writes the open SEPA direct debits of a site as pain.008 file for the bank: orders paid by "SEPA direct debit"
 * (provider sepa) that are unpaid, not canceled and not exported yet. Each order goes into one file only (sepa_exported_at).
 * The collection date respects the pre-notification period of every order (commerce.sepa.leadDays, working days).
 */
#[AsCommand(name: 'wscommerce:sepa:export', description: 'Writes the open SEPA direct debits as pain.008 file for the bank')]
final class SepaExportCommand extends Command
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly SiteFinder $siteFinder,
        private readonly OrderWorkflow $workflow,
        private readonly Pain008Builder $builder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site identifier');
        $this->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'File to write (pain.008 XML)');
        $this->addOption('mark-paid', null, InputOption::VALUE_NONE, 'Set the exported orders to "paid" (the customer gets the payment confirmation)');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the debits, write and change nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $site = $this->siteFinder->getSiteByIdentifier((string)$input->getOption('site'));
        $settings = SepaSettings::fromSite($site);
        if (!$settings->isComplete()) {
            $output->writeln('<error>commerce.sepa.creditorId, creditorName and iban must be set (valid) for the export.</error>');
            return Command::FAILURE;
        }
        $orders = $this->openDebits($site->getIdentifier());
        if ($orders === []) {
            $output->writeln('No open SEPA direct debits.');
            return Command::SUCCESS;
        }
        $now = new \DateTimeImmutable('@' . time());
        $now = $now->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $collection = self::workingDays($now, 1);
        $debits = [];
        foreach ($orders as $order) {
            $earliest = self::workingDays((new \DateTimeImmutable('@' . (int)$order['sepa_mandate_date']))->setTimezone($now->getTimezone()), $settings->leadDays);
            $collection = max($collection, $earliest);
            $debits[] = [
                'endToEndId' => (string)$order['order_number'],
                'amount' => (string)$order['grand_total'],
                'mandateId' => (string)$order['sepa_mandate_reference'],
                'mandateDate' => date('Y-m-d', (int)$order['sepa_mandate_date']),
                'name' => (string)$order['sepa_account_holder'],
                'iban' => (string)$order['sepa_iban'],
                'remittance' => (string)$order['order_number'] . ' ' . $settings->creditorName,
            ];
            $output->writeln(sprintf('%s  %s EUR  %s', $order['order_number'], bcadd((string)$order['grand_total'], '0', 2), $order['sepa_account_holder']));
        }
        if ($input->getOption('dry-run')) {
            $output->writeln(sprintf('%d debit(s), collection date %s (dry run, nothing written).', count($debits), $collection->format('Y-m-d')));
            return Command::SUCCESS;
        }
        $file = (string)$input->getOption('output');
        if ($file === '') {
            $output->writeln('<error>--output is required (path of the pain.008 file).</error>');
            return Command::FAILURE;
        }
        $xml = $this->builder->build($settings, $debits, $collection, 'WSC-' . $now->format('YmdHis'), $now);
        if (file_put_contents($file, $xml) === false) {
            $output->writeln('<error>Cannot write ' . $file . '</error>');
            return Command::FAILURE;
        }
        $connection = $this->connectionPool->getConnectionForTable(OrderRepository::TABLE);
        foreach ($orders as $order) {
            $connection->update(OrderRepository::TABLE, ['sepa_exported_at' => $now->getTimestamp()], ['uid' => (int)$order['uid']]);
            if ($input->getOption('mark-paid')) {
                try {
                    $this->workflow->changeBySystem((int)$order['uid'], 'payment_status', 'paid', 'SEPA direct debit exported for collection on ' . $collection->format('Y-m-d'), true);
                } catch (OrderTransitionException $e) {
                    $output->writeln(sprintf('<comment>%s: %s</comment>', $order['order_number'], $e->reason));
                }
            }
        }
        $output->writeln(sprintf('%d debit(s), %s EUR, collection date %s → %s', count($debits), array_reduce($debits, static fn(string $sum, array $d) => bcadd($sum, $d['amount'], 2), '0.00'), $collection->format('Y-m-d'), $file));
        return Command::SUCCESS;
    }

    /** @return list<array<string, mixed>> */
    private function openDebits(string $site): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $qb->select('uid', 'order_number', 'grand_total', 'currency', 'sepa_account_holder', 'sepa_iban', 'sepa_mandate_reference', 'sepa_mandate_date')
            ->from(OrderRepository::TABLE)
            ->where(
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
                $qb->expr()->eq('payment_provider', $qb->createNamedParameter(SepaDebitProvider::IDENTIFIER)),
                $qb->expr()->eq('payment_status', $qb->createNamedParameter('pending')),
                $qb->expr()->neq('status', $qb->createNamedParameter('canceled')),
                $qb->expr()->eq('sepa_exported_at', $qb->createNamedParameter(0, Connection::PARAM_INT)),
                $qb->expr()->eq('currency', $qb->createNamedParameter('EUR')),
                $qb->expr()->neq('sepa_iban', $qb->createNamedParameter('')),
            )
            ->orderBy('uid')
            ->executeQuery()->fetchAllAssociative();
    }

    /** $days working days (Monday to Friday) after $from, as a date. */
    public static function workingDays(\DateTimeImmutable $from, int $days): \DateTimeImmutable
    {
        $date = $from->setTime(0, 0);
        while ($days > 0) {
            $date = $date->modify('+1 day');
            if ((int)$date->format('N') <= 5) {
                $days--;
            }
        }
        return $date;
    }
}
