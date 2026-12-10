<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Finisher;

use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Extbase\Mvc\Web\Routing\UriBuilder;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use WapplerSystems\Commerce\Cart\CartRepository;
use WapplerSystems\Commerce\Cart\CartSession;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Checkout\CheckoutSubmission;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Order\OrderService;

/**
 * Places the order of a valid checkout form: checks cart and methods once more (the cart may have changed while the
 * form was validated), writes the order (OrderService – stock, number, payment start) and redirects to the payment
 * provider or the confirmation page. A problem goes back to the checkout with a message; the entered data stays on
 * the cart.
 */
final class PlaceOrderFinisher extends AbstractFinisher
{
    public function __construct(
        private readonly CheckoutSubmission $submission,
        private readonly OrderService $orders,
        private readonly CartSession $session,
        private readonly CartRepository $carts,
        private readonly FlashMessageService $flashMessageService,
        private readonly UriBuilder $uriBuilder,
    ) {}

    protected function executeInternal()
    {
        $runtime = $this->finisherContext->getFormRuntime();
        $context = $runtime->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $request = $this->finisherContext->getRequest();
        $result = $this->submission->evaluate($this->finisherContext->getFormValues(), $request, $runtime->getFormDefinition());
        $cart = $this->session->getCart();
        if ($cart !== null) {
            // the entered data stays for the next display of the checkout
            $this->carts->setCheckout((int)$cart['uid'], ['data' => $result['data']->toArray()] + $this->carts->getCheckout((int)$cart['uid']));
        }
        if ($result['errors'] !== [] || $cart === null) {
            $error = $result['errors'][''] ?? reset($result['errors']) ?: ['key' => 'checkout.error.cart.empty', 'arguments' => []];
            $this->back($error['key'], $error['arguments'], $context);
        }
        try {
            $placed = $this->orders->place($result['data'], $result['summary'], $result['settings'], $request->getAttribute('site'), $request->getAttribute('language'), CheckoutSubmission::feUser($request));
        } catch (CartException $e) {
            $this->back('checkout.error.cart.' . $e->reason, $e->arguments, $context);
        }
        $target = $placed['payment']->redirectUrl ?? $this->uriBuilder->reset()->setRequest($request)->setCreateAbsoluteUri(true)
            ->uriFor('confirmation', ['order' => $placed['token']], 'Checkout', 'WsCommerce', 'Checkout');
        throw new PropagateResponseException(new RedirectResponse($target, 303), 1765960102);
    }

    /** @return never */
    private function back(string $key, array $arguments, array $context): void
    {
        $message = LocalizationUtility::translate($key, 'WsCommerce', $arguments) ?? $key;
        $this->flashMessageService->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'))
            ->enqueue(new FlashMessage($message, '', ContextualFeedbackSeverity::ERROR, true));
        throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1765960103);
    }
}
