<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Withdrawal;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Order\OrderRepository;

/**
 * Withdrawal function (EU directive 2023/2673, Art. 11a consumer rights directive; DE: § 356a BGB): the consumer
 * declares the withdrawal with name, contract (order number) and e-mail address and confirms it; the shop stores the
 * declaration and sends an acknowledgement of receipt with its content, date and time on a durable medium (e-mail).
 *
 * The declaration is never refused: an order number that does not match (or a period that seems over) is the shop's
 * matter to clarify – it gets the declaration flagged instead. An order only counts as matched when number AND e-mail
 * address (or the logged-in customer) belong together, so the form reveals nothing about other people's orders.
 */
final class WithdrawalService
{
    public const TABLE = 'tx_wscommerce_withdrawal';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly OrderMailer $mailer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly Context $context,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return array<string, mixed> the stored withdrawal, with "matched" */
    public function submit(Site $site, int $language, string $name, string $email, string $orderNumber, string $statement, int $feUser = 0): array
    {
        $now = (int)$this->context->getPropertyFromAspect('date', 'timestamp');
        $order = $this->findOrder($site, trim($orderNumber), trim($email), $feUser);
        $row = [
            'received_at' => $now,
            'site' => $site->getIdentifier(),
            'language' => $language,
            'order_uid' => (int)($order['uid'] ?? 0),
            'order_number' => mb_substr(trim($orderNumber), 0, 64),
            'name' => mb_substr(trim($name), 0, 255),
            'email' => mb_substr(trim($email), 0, 255),
            'statement' => mb_substr(trim($statement), 0, 5000),
            'fe_user' => $feUser,
            'status' => 'received',
        ];
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->insert(self::TABLE, $row);
        $row['uid'] = (int)$connection->lastInsertId();
        $row['matched'] = $order !== null;

        // acknowledgement to the consumer and the declaration to the shop: a mail error must not lose the declaration
        $recipient = $order ?? [
            'order_number' => $row['order_number'],
            'email' => $row['email'],
            'billing_first_name' => $row['name'],
            'billing_last_name' => '',
            'order_language' => $language,
        ];
        $recipient['email'] = $row['email'];
        $recipient['order_language'] = $language;
        foreach ([false, true] as $forShop) {
            try {
                $this->mailer->sendWithdrawal($recipient, $row, CheckoutSettings::fromSite($site, $language), $site, $forShop);
            } catch (\Throwable $e) {
                $this->logger->error('Withdrawal {uid}: mail failed: {message}', ['uid' => $row['uid'], 'message' => $e->getMessage(), 'forShop' => $forShop]);
            }
        }
        $this->eventDispatcher->dispatch(new Event\WithdrawalReceivedEvent($row, $order));
        return $row;
    }

    /**
     * Can the customer still withdraw from this order through the account? Until shipping always; afterwards for
     * "days" after shipping (orders without shipping: after the order date). 0 days = no limit.
     *
     * @param array<string, mixed> $order
     * @return array{allowed: bool, until: int|null}
     */
    public function withdrawable(array $order, Site $site): array
    {
        $settings = WithdrawalSettings::fromSite($site, (int)($order['order_language'] ?? 0));
        if (!$settings->enabled || $settings->pid <= 0 || (string)$order['status'] === 'canceled') {
            return ['allowed' => false, 'until' => null];
        }
        if ($this->forOrder((int)$order['uid']) !== []) {
            return ['allowed' => false, 'until' => null];
        }
        $start = (int)($order['shipped_at'] ?? 0) ?: ((string)$order['status'] === 'shipped' || (string)$order['status'] === 'completed' ? (int)$order['crdate'] : 0);
        if ($settings->days === 0 || $start === 0) {
            return ['allowed' => true, 'until' => null];
        }
        $until = $start + $settings->days * 86400;
        return ['allowed' => (int)$this->context->getPropertyFromAspect('date', 'timestamp') <= $until, 'until' => $until];
    }

    /** @return list<array<string, mixed>> withdrawals of an order, newest first */
    public function forOrder(int $order): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return $qb->select('*')->from(self::TABLE)
            ->where($qb->expr()->eq('order_uid', $qb->createNamedParameter($order, Connection::PARAM_INT)))
            ->orderBy('received_at', 'DESC')->executeQuery()->fetchAllAssociative();
    }

    /** @return list<array<string, mixed>> declarations of a site without a matching order, still to be clarified */
    public function unmatched(string $site): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return $qb->select('*')->from(self::TABLE)
            ->where(
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
                $qb->expr()->eq('order_uid', 0),
                $qb->expr()->eq('status', $qb->createNamedParameter('received')),
            )
            ->orderBy('received_at', 'DESC')->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param list<int> $orders
     * @return array<int, int> order uid => open (received) withdrawals
     */
    public function countOpen(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $result = [];
        foreach ($qb->select('order_uid')->addSelectLiteral('COUNT(*) AS c')->from(self::TABLE)
            ->where(
                $qb->expr()->in('order_uid', $qb->createNamedParameter($orders, \Doctrine\DBAL\ArrayParameterType::INTEGER)),
                $qb->expr()->eq('status', $qb->createNamedParameter('received')),
            )
            ->groupBy('order_uid')->executeQuery()->fetchAllAssociative() as $row) {
            $result[(int)$row['order_uid']] = (int)$row['c'];
        }
        return $result;
    }

    /** The shop has handled the withdrawal (refund, return label …); $order assigns an unmatched declaration. */
    public function markProcessed(int $uid, int $backendUser, int $order = 0): bool
    {
        $values = ['status' => 'processed', 'processed_at' => (int)$this->context->getPropertyFromAspect('date', 'timestamp'), 'processed_by' => $backendUser];
        if ($order > 0) {
            $values['order_uid'] = $order;
        }
        return $this->connectionPool->getConnectionForTable(self::TABLE)->update(self::TABLE, $values, ['uid' => $uid, 'status' => 'received']) > 0;
    }

    /** @return array<string, mixed>|null */
    private function findOrder(Site $site, string $number, string $email, int $feUser): ?array
    {
        if ($number === '') {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $row = $qb->select('*')->from(OrderRepository::TABLE)
            ->where(
                $qb->expr()->eq('site', $qb->createNamedParameter($site->getIdentifier())),
                $qb->expr()->eq('order_number', $qb->createNamedParameter($number)),
            )
            ->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        $sameMail = $email !== '' && mb_strtolower(trim((string)$row['email'])) === mb_strtolower($email);
        $sameCustomer = $feUser > 0 && (int)$row['fe_user'] === $feUser;
        return $sameMail || $sameCustomer ? $row : null;
    }
}
