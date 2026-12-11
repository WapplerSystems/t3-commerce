<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Cart;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\MailUtility;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\Event\BeforeOrderMailSentEvent;

/**
 * Cart reminders: one e-mail for a cart that was left without an order – only with the customer's consent (checkbox
 * in the checkout, stored with address and language on the cart), only once per cart, never to an address that
 * unsubscribed.
 *
 * The mail lists the items (no prices – they may have changed) and links to <site base>_commerce/cart/remind/<token>:
 * the link token is its own (sha256 on the cart), not the cart cookie; it restores the cart in any browser for
 * REMIND_LINK_DAYS. Every mail carries an unsubscribe link (also as List-Unsubscribe header, one click).
 */
final readonly class CartReminder
{
    public const PATH_RESTORE = '_commerce/cart/remind/';
    public const PATH_STOP = '_commerce/cart/remind-stop/';
    private const OPTOUT_TABLE = 'tx_wscommerce_reminder_optout';
    private const REMIND_LINK_DAYS = 14;
    /** carts idle for longer are not reminded any more (the customer has moved on) */
    private const MAX_AGE_DAYS = 7;

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
        private MailerInterface $mailer,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
    ) {}

    public static function isEnabled(Site $site): bool
    {
        return (bool)$site->getSettings()->get('commerce.cartReminder.enabled', false);
    }

    /**
     * The customer's choice in the checkout: with consent and a valid address the cart may be reminded, without it
     * nothing is kept. A changed cart (after a reminder) can be reminded again only with a new consent.
     */
    public function consent(int $cart, string $email, bool $given, int $language): void
    {
        $email = trim($email);
        $valid = $given && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !$this->optedOut($email);
        $row = $this->cartRow($cart);
        if ($row === null || ($valid && $row['reminder_email'] === $email && (int)$row['reminder_consent_at'] > 0)) {
            return;
        }
        $this->connection()->update(CartRepository::CART_TABLE, $valid
            ? ['reminder_email' => mb_substr($email, 0, 255), 'reminder_consent_at' => $this->now(), 'reminder_language' => $language]
            : ['reminder_email' => '', 'reminder_consent_at' => 0, 'reminder_token_hash' => ''], ['uid' => $cart]);
    }

    public function hasConsent(int $cart): bool
    {
        $row = $this->cartRow($cart);
        return $row !== null && (int)$row['reminder_consent_at'] > 0 && $row['reminder_email'] !== '';
    }

    /**
     * Sends the due reminders of a site: carts with consent, not reminded yet, with items, untouched for the
     * configured hours (but not older than MAX_AGE_DAYS). Returns the number of mails sent.
     */
    public function sendDue(Site $site, bool $dryRun = false): int
    {
        if (!self::isEnabled($site)) {
            return 0;
        }
        $now = $this->now();
        $delay = max(1, (int)$site->getSettings()->get('commerce.cartReminder.delayHours', 4)) * 3600;
        $qb = $this->connection()->createQueryBuilder();
        $carts = $qb->select('c.*')->from(CartRepository::CART_TABLE, 'c')
            ->where(
                $qb->expr()->eq('c.site', $qb->createNamedParameter($site->getIdentifier())),
                $qb->expr()->eq('c.reminded_at', 0),
                $qb->expr()->gt('c.reminder_consent_at', 0),
                $qb->expr()->neq('c.reminder_email', $qb->createNamedParameter('')),
                $qb->expr()->lt('c.tstamp', $qb->createNamedParameter($now - $delay, Connection::PARAM_INT)),
                $qb->expr()->gt('c.tstamp', $qb->createNamedParameter($now - self::MAX_AGE_DAYS * 86400, Connection::PARAM_INT)),
            )
            ->setMaxResults(500)
            ->executeQuery()->fetchAllAssociative();
        $sent = 0;
        foreach ($carts as $cart) {
            $items = $this->connection()->select(['title', 'quantity'], CartRepository::ITEM_TABLE, ['cart' => (int)$cart['uid']], [], ['uid' => 'ASC'])->fetchAllAssociative();
            if ($items === [] || $this->optedOut((string)$cart['reminder_email'])) {
                continue;
            }
            if ($dryRun) {
                $sent++;
                continue;
            }
            // claim first: a parallel run does not send twice
            $token = bin2hex(random_bytes(32));
            $claimed = $this->connection()->update(
                CartRepository::CART_TABLE,
                ['reminded_at' => $now, 'reminder_token_hash' => hash('sha256', $token)],
                ['uid' => (int)$cart['uid'], 'reminded_at' => 0]
            );
            if ($claimed === 0) {
                continue;
            }
            try {
                $this->mail($site, $cart, $items, $token);
                $sent++;
            } catch (\Throwable $e) {
                $this->logger->error('Cart reminder for cart {cart} failed: {message}', ['cart' => $cart['uid'], 'message' => $e->getMessage()]);
            }
        }
        return $sent;
    }

    /** The cart of a reminder link (valid REMIND_LINK_DAYS after the mail), or null. */
    public function findByToken(string $token, Site $site): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = $this->connection()->select(['*'], CartRepository::CART_TABLE, ['reminder_token_hash' => hash('sha256', $token), 'site' => $site->getIdentifier()])->fetchAssociative();
        if ($row === false || (int)$row['reminded_at'] < $this->now() - self::REMIND_LINK_DAYS * 86400) {
            return null;
        }
        return $row;
    }

    /** Unsubscribe link: the address gets no reminders any more (stored as hash), the cart forgets it. */
    public function stop(string $token, Site $site): bool
    {
        $row = $this->findByToken($token, $site)
            ?? (preg_match('/^[a-f0-9]{64}$/', $token) ? ($this->connection()->select(['*'], CartRepository::CART_TABLE, ['reminder_token_hash' => hash('sha256', $token)])->fetchAssociative() ?: null) : null);
        if ($row === null || (string)$row['reminder_email'] === '') {
            return $row !== null;
        }
        $hash = self::emailHash((string)$row['reminder_email']);
        $exists = $this->connection(self::OPTOUT_TABLE)->count('uid', self::OPTOUT_TABLE, ['email_hash' => $hash]);
        if ($exists === 0) {
            $this->connection(self::OPTOUT_TABLE)->insert(self::OPTOUT_TABLE, ['crdate' => $this->now(), 'email_hash' => $hash]);
        }
        $this->connection()->update(CartRepository::CART_TABLE, ['reminder_email' => '', 'reminder_consent_at' => 0], ['uid' => (int)$row['uid']]);
        return true;
    }

    public function optedOut(string $email): bool
    {
        return $this->connection(self::OPTOUT_TABLE)->count('uid', self::OPTOUT_TABLE, ['email_hash' => self::emailHash($email)]) > 0;
    }

    public static function url(Site $site, string $path, string $token): string
    {
        return rtrim((string)$site->getBase(), '/') . '/' . $path . $token;
    }

    /** @param list<array<string, mixed>> $items */
    private function mail(Site $site, array $cart, array $items, string $token): void
    {
        $language = $this->language($site, (int)$cart['reminder_language']);
        $settings = CheckoutSettings::fromSite($site, $language->getLanguageId());
        $stopUrl = self::url($site, self::PATH_STOP, $token);
        $email = (new FluidEmail())
            ->format(FluidEmail::FORMAT_BOTH)
            ->setTemplate('CartReminder')
            ->assignMultiple([
                'items' => $items,
                'restoreUrl' => self::url($site, self::PATH_RESTORE, $token),
                'stopUrl' => $stopUrl,
                'siteTitle' => trim((string)($site->getConfiguration()['websiteTitle'] ?? '')) ?: ($settings->mailFromName ?: $site->getBase()->getHost()),
                'languageKey' => $language->getTypo3Language(),
                'locale' => (string)$language->getLocale(),
            ])
            ->from($settings->mailFrom !== '' ? new Address($settings->mailFrom, $settings->mailFromName) : new Address(MailUtility::getSystemFromAddress(), MailUtility::getSystemFromName() ?? ''))
            ->to(new Address((string)$cart['reminder_email']));
        if ($settings->shopEmail !== '') {
            $email->replyTo(new Address($settings->shopEmail));
        }
        // one-click unsubscribe (RFC 8058)
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $stopUrl . '>');
        $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        if ($this->eventDispatcher->dispatch(new BeforeOrderMailSentEvent('CartReminder', $email, [], false))->isSkipped()) {
            return;
        }
        $this->mailer->send($email);
    }

    private function language(Site $site, int $id): SiteLanguage
    {
        try {
            return $site->getLanguageById($id);
        } catch (\InvalidArgumentException) {
            return $site->getDefaultLanguage();
        }
    }

    private static function emailHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    private function cartRow(int $cart): ?array
    {
        $row = $this->connection()->select(['*'], CartRepository::CART_TABLE, ['uid' => $cart])->fetchAssociative();
        return $row === false ? null : $row;
    }

    private function now(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }

    private function connection(string $table = CartRepository::CART_TABLE): Connection
    {
        return $this->connectionPool->getConnectionForTable($table);
    }
}
