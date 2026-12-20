<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderWorkflow;
use WapplerSystems\Commerce\Payment\PaymentService;

/**
 * Cancels orders of online payment methods that were never paid (payment canceled, failed or abandoned): the stock
 * goes back, a coupon use is released. Run it hourly in the scheduler; the confirmation page offers a retry until then.
 * Each order is first checked with the provider: paid meanwhile (a webhook got lost) or still on its way (SEPA debit)
 * keeps it.
 */
#[AsCommand(name: 'wscommerce:payment:expire', description: 'Cancels unpaid orders of online payment methods after a waiting time')]
final class PaymentExpireCommand extends Command
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly OrderWorkflow $workflow,
        private readonly PaymentService $payments,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Waiting time after the order', '24');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the orders');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hours = max(1, (int)$input->getOption('hours'));
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('uid', 'order_number', 'payment_provider', 'site')->from(OrderRepository::TABLE)
            ->where(
                $qb->expr()->in('payment_status', $qb->createNamedParameter(['pending', 'failed'], \Doctrine\DBAL\ArrayParameterType::STRING)),
                $qb->expr()->eq('status', $qb->createNamedParameter('new')),
                $qb->expr()->lt('crdate', $qb->createNamedParameter(time() - $hours * 3600, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)),
            )
            ->executeQuery()->fetchAllAssociative();
        $count = 0;
        foreach ($rows as $row) {
            if (!$this->payments->isOnline((string)$row['payment_provider'])) {
                continue; // invoice, prepayment, cash: unpaid is normal
            }
            if ($input->getOption('dry-run')) {
                $output->writeln('would cancel ' . $row['order_number'] . ' (unless the provider reports it paid or on its way)');
                continue;
            }
            $check = $this->payments->checkBeforeExpiry($row);
            if ($check !== 'unpaid') {
                $output->writeln(sprintf('%s: %s', $row['order_number'], $check === 'paid' ? 'paid meanwhile (missed webhook), kept' : 'payment on its way, kept'));
                continue;
            }
            try {
                $this->workflow->changeBySystem((int)$row['uid'], 'status', 'canceled', sprintf('Not paid online within %d hours', $hours), true, 'new');
                $output->writeln('canceled ' . $row['order_number']);
                $count++;
            } catch (OrderTransitionException $e) {
                $output->writeln(sprintf('<comment>%s: %s</comment>', $row['order_number'], $e->reason));
            }
        }
        $output->writeln(sprintf('%d order(s) canceled.', $count));
        return Command::SUCCESS;
    }
}
