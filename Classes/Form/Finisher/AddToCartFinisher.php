<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Finisher;

use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use WapplerSystems\Commerce\Cart\CartService;
use WapplerSystems\Commerce\Cart\Exception\CartException;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Form\Factory\ProductOptionsFormFactory;

/**
 * Puts the product with the chosen variant, download links and custom options into the cart and goes to the cart
 * page. The cart checks everything again (stock, options); a refusal goes back to the product with a message.
 */
final class AddToCartFinisher extends AbstractFinisher
{
    public function __construct(
        private readonly CartService $cart,
        private readonly FlashMessageService $flashMessageService,
    ) {}

    protected function executeInternal()
    {
        $context = $this->finisherContext->getFormRuntime()->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $values = $this->finisherContext->getFormValues();
        $options = [];
        foreach ($values as $identifier => $value) {
            if (!str_starts_with((string)$identifier, ProductOptionsFormFactory::OPTION_PREFIX)) {
                continue;
            }
            $uid = (int)substr((string)$identifier, strlen(ProductOptionsFormFactory::OPTION_PREFIX));
            $options[$uid] = match (true) {
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                is_array($value) => array_values($value),
                default => (string)$value,
            };
        }
        try {
            $this->cart->add(
                (int)($context['product'] ?? 0),
                max(1, (int)($values['quantity'] ?? 1)),
                (int)($values['variant'] ?? 0),
                [],
                $options,
                array_map('intval', (array)($values['links'] ?? [])),
            );
        } catch (CartException $e) {
            $message = LocalizationUtility::translate('cart.notice.' . $e->reason, 'WsCommerce', $e->arguments) ?? $e->reason;
            $this->flashMessageService->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'))
                ->enqueue(new FlashMessage($message, '', ContextualFeedbackSeverity::ERROR, true));
            throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1765960201);
        }
        throw new PropagateResponseException(new RedirectResponse((string)($context['cartUrl'] ?? '/'), 303), 1765960202);
    }
}
