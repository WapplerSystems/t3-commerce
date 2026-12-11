<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Finisher;

use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Pricing\PriceContext;
use WapplerSystems\Commerce\Quote\QuoteService;

/** Sends the current cart as a quote request and shows the request number (post/redirect/get). */
final class QuoteRequestFinisher extends AbstractFinisher
{
    public function __construct(
        private readonly QuoteService $quotes,
        private readonly CartService $cart,
        private readonly Context $typo3Context,
    ) {}

    protected function executeInternal()
    {
        $runtime = $this->finisherContext->getFormRuntime();
        $context = $runtime->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $request = $this->finisherContext->getRequest();
        $values = $this->finisherContext->getFormValues();
        $site = $request->getAttribute('site');
        $language = $request->getAttribute('language');
        $user = $request->getAttribute('frontend.user');
        $feUser = $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
        $cart = $this->cart->build(PriceContext::fromContext($this->typo3Context), $language, false);
        $queue = GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'));
        try {
            $quote = $this->quotes->request($site, (int)$language->getLanguageId(), $cart, $values, CheckoutSettings::fromSite($site)->currency, $feUser);
            $queue->enqueue(new FlashMessage(LocalizationUtility::translate('quote.sent', 'WsCommerce', [$quote['number'], $quote['email']]) ?? 'quote.sent', '', ContextualFeedbackSeverity::OK, true));
        } catch (\RuntimeException) {
            $queue->enqueue(new FlashMessage(LocalizationUtility::translate('quote.notAllowed', 'WsCommerce') ?? 'quote.notAllowed', '', ContextualFeedbackSeverity::WARNING, true));
        }
        throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1766100002);
    }
}
