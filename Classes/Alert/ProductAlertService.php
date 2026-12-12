<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Alert;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Catalog\ProductViewFactory;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Store\StoreSettings;

/**
 * Product alerts (Magento: "Notify me when this product is in stock" / price alert).
 *
 * subscribe(): a guest gets a confirmation mail first (double opt-in, the link is an HMAC of the alert); a customer
 * logged in with the same address is confirmed at once. send(): stock alerts for products that can be bought again
 * (once), price alerts when the price for guests fell below the one at subscription (the new price becomes the
 * reference). Every alert mail carries an unsubscribe link. Unconfirmed alerts are deleted after 7 days.
 */
final readonly class ProductAlertService
{
    public const TABLE = 'tx_wscommerce_product_alert';
    public const TYPES = ['stock', 'price'];
    private const CONFIRM_RESEND_AFTER = 3600;
    private const UNCONFIRMED_LIFETIME = 7 * 86400;

    public function __construct(
        private ConnectionPool $connectionPool,
        private CatalogRepository $catalog,
        private ProductViewFactory $views,
        private OrderMailer $mailer,
        private SiteFinder $siteFinder,
        private HashService $hashService,
        private Context $context,
        private LoggerInterface $logger,
    ) {}

    public static function enabled(Site $site, string $type): bool
    {
        return (bool)StoreSettings::of($site)->get('commerce.alerts.' . $type, $type === 'stock');
    }

    /**
     * @param string $loggedInEmail e-mail of the logged-in customer ('' = guest): the same address needs no confirmation
     * @return 'subscribed'|'confirm'|'exists'|'invalid'
     */
    public function subscribe(Site $site, int $language, int $product, string $type, string $email, int $feUser = 0, string $loggedInEmail = ''): string
    {
        $email = mb_strtolower(trim($email));
        if (!in_array($type, self::TYPES, true) || !self::enabled($site, $type) || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
            return 'invalid';
        }
        $row = $this->catalog->findByUid($product);
        if ($row === null || (int)$row['sys_language_uid'] !== 0) {
            return 'invalid';
        }
        $card = $this->views->cards([$row], new PriceContext([], '1', null, $site->getIdentifier()))[0] ?? null;
        $price = $card?->price?->amount->toDecimalString(2);
        if ($card === null || ($type === 'stock' && ($card->inStock || !$card->tracksStock)) || ($type === 'price' && $price === null)) {
            return 'invalid';
        }
        $now = $this->now();
        $confirmed = $loggedInEmail !== '' && mb_strtolower($loggedInEmail) === $email;
        $connection = $this->connection();
        $existing = $connection->select(['*'], self::TABLE, ['product' => $product, 'type' => $type, 'email' => $email, 'site' => $site->getIdentifier()])->fetchAssociative();
        if ($existing !== false) {
            if ((int)$existing['confirmed'] && (int)$existing['sent_at'] === 0) {
                return 'exists';
            }
            // again after a sent alert, or still unconfirmed: start over (the confirmation mail at most once an hour)
            $update = ['tstamp' => $now, 'sent_at' => 0, 'language' => $language, 'price' => $type === 'price' ? $price : null, 'confirmed' => (int)($confirmed || (int)$existing['confirmed'])];
            $connection->update(self::TABLE, $update, ['uid' => (int)$existing['uid']]);
            if ($update['confirmed']) {
                return 'subscribed';
            }
            if ($now - (int)$existing['confirm_sent_at'] < self::CONFIRM_RESEND_AFTER) {
                return 'confirm';
            }
            $alert = $update + $existing;
        } else {
            $alert = [
                'crdate' => $now, 'tstamp' => $now, 'product' => $product, 'site' => $site->getIdentifier(), 'language' => $language,
                'type' => $type, 'email' => $email, 'fe_user' => $feUser, 'price' => $type === 'price' ? $price : null, 'confirmed' => (int)$confirmed,
            ];
            $connection->insert(self::TABLE, $alert);
            $alert['uid'] = (int)$connection->lastInsertId();
            if ($confirmed) {
                return 'subscribed';
            }
        }
        $connection->update(self::TABLE, ['confirm_sent_at' => $now], ['uid' => (int)$alert['uid']]);
        try {
            $this->mailer->sendProductAlert('ProductAlertConfirm', $email, $language, [
                'product' => $row, 'alert' => $alert, 'confirmUrl' => $this->url($site, 'confirm', (int)$alert['uid']), 'productUrl' => $this->productUrl($site, $language, $product),
            ], $site);
        } catch (\Throwable $e) {
            $this->logger->error('Product alert {uid}: confirmation mail failed: {message}', ['uid' => $alert['uid'], 'message' => $e->getMessage()]);
        }
        return 'confirm';
    }

    /** @return array<string, mixed>|null the alert, null for an invalid link */
    public function confirm(int $uid, string $hmac): ?array
    {
        $alert = $this->find($uid, 'confirm', $hmac);
        if ($alert !== null && !(int)$alert['confirmed']) {
            $this->connection()->update(self::TABLE, ['confirmed' => 1, 'tstamp' => $this->now()], ['uid' => $uid]);
        }
        return $alert;
    }

    /** @return array<string, mixed>|null the removed alert, null for an invalid link or one removed before */
    public function unsubscribe(int $uid, string $hmac): ?array
    {
        $alert = $this->find($uid, 'unsubscribe', $hmac);
        if ($alert !== null) {
            $this->connection()->delete(self::TABLE, ['uid' => $uid]);
        }
        return $alert;
    }

    /**
     * Sends the due alerts and removes unconfirmed ones older than 7 days.
     *
     * @return array{stock: int, price: int, removed: int}
     */
    public function send(): array
    {
        $now = $this->now();
        $connection = $this->connection();
        $removed = $connection->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE confirmed = 0 AND crdate < ?', [$now - self::UNCONFIRMED_LIFETIME], [Connection::PARAM_INT]);
        $sent = ['stock' => 0, 'price' => 0];
        $alerts = $connection->executeQuery(
            'SELECT * FROM ' . self::TABLE . ' WHERE confirmed = 1 AND (type = ? AND sent_at = 0 OR type = ?) ORDER BY product, site',
            ['stock', 'price']
        )->fetchAllAssociative();
        $cards = [];
        foreach ($alerts as $alert) {
            try {
                $site = $this->siteFinder->getSiteByIdentifier((string)$alert['site']);
            } catch (\Throwable) {
                continue;
            }
            $key = $alert['product'] . '|' . $alert['site'];
            if (!array_key_exists($key, $cards)) {
                $row = $this->catalog->findByUid((int)$alert['product']);
                $cards[$key] = $row !== null && !(int)$row['hidden'] ? [$row, $this->views->cards([$row], new PriceContext([], '1', null, (string)$alert['site']))[0] ?? null] : null;
            }
            if ($cards[$key] === null || $cards[$key][1] === null) {
                if ($this->connectionPool->getConnectionForTable('tx_wscommerce_domain_model_product')->count('uid', 'tx_wscommerce_domain_model_product', ['uid' => (int)$alert['product'], 'deleted' => 0]) === 0) {
                    // the product is gone: the alert can never be sent
                    $connection->delete(self::TABLE, ['uid' => (int)$alert['uid']]);
                }
                continue;
            }
            [$row, $card] = $cards[$key];
            $price = $card->price?->amount->toDecimalString(2);
            $due = $alert['type'] === 'stock'
                ? $card->inStock
                : $price !== null && $alert['price'] !== null && bccomp($price, (string)$alert['price'], 2) < 0;
            if (!$due) {
                continue;
            }
            try {
                $this->mailer->sendProductAlert('ProductAlert', (string)$alert['email'], (int)$alert['language'], [
                    'product' => $row, 'alert' => $alert, 'type' => $alert['type'], 'price' => $price, 'oldPrice' => $alert['price'],
                    'currency' => (string)StoreSettings::of($site, (int)$alert['language'])->get('commerce.currency', 'EUR'),
                    'productUrl' => $this->productUrl($site, (int)$alert['language'], (int)$alert['product']),
                    'unsubscribeUrl' => $this->url($site, 'unsubscribe', (int)$alert['uid']),
                ], $site);
            } catch (\Throwable $e) {
                $this->logger->error('Product alert {uid}: mail failed: {message}', ['uid' => $alert['uid'], 'message' => $e->getMessage()]);
                continue;
            }
            $connection->update(self::TABLE, ['sent_at' => $now, 'tstamp' => $now] + ($alert['type'] === 'price' ? ['price' => $price] : []), ['uid' => (int)$alert['uid']]);
            $sent[$alert['type']]++;
        }
        return $sent + ['removed' => $removed];
    }

    /** <site base>_commerce/alert/<action>/<uid>/<hmac> */
    public function url(Site $site, string $action, int $uid): string
    {
        return rtrim((string)$site->getBase(), '/') . '/' . AlertMiddleware::PATH . $action . '/' . $uid . '/' . $this->hmac($action, $uid);
    }

    private function productUrl(Site $site, int $language, int $product): string
    {
        $detailPid = (int)StoreSettings::of($site, $language)->get('commerce.detailPid', 0);
        if ($detailPid <= 0) {
            return (string)$site->getBase();
        }
        try {
            return (string)$site->getRouter()->generateUri($detailPid, [
                '_language' => $site->getLanguageById($language),
                'tx_wscommerce_productdetail' => ['action' => 'show', 'controller' => 'Product', 'product' => $product],
            ]);
        } catch (\Throwable) {
            return (string)$site->getBase();
        }
    }

    private function find(int $uid, string $action, string $hmac): ?array
    {
        if ($uid <= 0 || !hash_equals($this->hmac($action, $uid), $hmac)) {
            return null;
        }
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function hmac(string $action, int $uid): string
    {
        return substr($this->hashService->hmac($action . ':' . $uid, 'ws_commerce_product_alert'), 0, 32);
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }

    private function connection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE);
    }
}
