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
use WapplerSystems\Commerce\Checkout\CheckoutSubmission;
use WapplerSystems\Commerce\Customer\AddressBook;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;

/** Stores the address of the address book form and goes back to the address book with a message. */
final class SaveAddressFinisher extends AbstractFinisher
{
    public function __construct(
        private readonly AddressBook $addresses,
        private readonly FlashMessageService $flashMessageService,
    ) {}

    protected function executeInternal()
    {
        $context = $this->finisherContext->getFormRuntime()->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $values = $this->finisherContext->getFormValues();
        $feUser = CheckoutSubmission::feUser($this->finisherContext->getRequest());
        $countries = array_keys((array)($context['countries'] ?? []));
        $saved = in_array((string)($values['country'] ?? ''), array_map('strval', $countries), true)
            ? $this->addresses->save($feUser, (int)($context['address'] ?? 0), $values, (bool)($values['default_billing'] ?? false), (bool)($values['default_shipping'] ?? false))
            : 0;
        $message = LocalizationUtility::translate($saved > 0 ? 'address.saved' : 'address.error', 'WsCommerce') ?? '';
        $this->flashMessageService->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'))
            ->enqueue(new FlashMessage($message, '', $saved > 0 ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR, true));
        throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1765960301);
    }
}
