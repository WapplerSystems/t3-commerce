<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Order\EventListener;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\Order\Event\BeforeOrderMailSentEvent;
use WapplerSystems\Commerce\Order\LegalTextsPdf;

/**
 * commerce.mail.legalPages: the pages with the legal texts (terms, withdrawal policy) go as PDF files with the order
 * confirmation to the customer – the durable medium § 312f BGB asks for. Not with the shop copy. If a PDF cannot be
 * built, the mail is sent without it and the error is logged.
 */
#[AsEventListener(identifier: 'ws-commerce/attach-legal-texts')]
final readonly class AttachLegalTexts
{
    public function __construct(
        private LegalTextsPdf $legalTexts,
        private SiteFinder $siteFinder,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(BeforeOrderMailSentEvent $event): void
    {
        if ($event->template !== 'OrderConfirmation' || $event->forShop || !isset($event->order['site'])) {
            return;
        }
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$event->order['site']);
            $pages = GeneralUtility::intExplode(',', (string)$site->getSettings()->get('commerce.mail.legalPages', ''), true);
            $pages = array_values(array_filter($pages, static fn(int $page) => $page > 0));
            if ($pages === []) {
                return;
            }
            foreach ($this->legalTexts->pdfs($pages, (int)($event->order['order_language'] ?? 0)) as $file) {
                $event->email->attach($file['body'], $file['name'], 'application/pdf');
            }
        } catch (\Throwable $e) {
            $this->logger->error('Legal texts for order {order} not attached: {message}', ['order' => $event->order['order_number'] ?? '', 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
