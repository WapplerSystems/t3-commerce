<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Finisher;

use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Form\Factory\ReturnFormFactory;
use WapplerSystems\Commerce\Returns\Exception\ReturnException;
use WapplerSystems\Commerce\Returns\ReturnService;

/**
 * Creates the return request from the form values (quantity fields, "reason", "comment") and goes back to the order
 * page with a message (post/redirect/get). The service checks owner, period and quantities again.
 */
final class ReturnRequestFinisher extends AbstractFinisher
{
    public function __construct(private readonly ReturnService $returns) {}

    protected function executeInternal()
    {
        $runtime = $this->finisherContext->getFormRuntime();
        $context = $runtime->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $request = $this->finisherContext->getRequest();
        $values = $this->finisherContext->getFormValues();
        $quantities = [];
        foreach ($values as $identifier => $value) {
            if (str_starts_with((string)$identifier, ReturnFormFactory::QUANTITY_PREFIX)) {
                $quantities[(int)substr((string)$identifier, strlen(ReturnFormFactory::QUANTITY_PREFIX))] = (int)$value;
            }
        }
        $user = $request->getAttribute('frontend.user');
        $feUser = $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
        try {
            $return = $this->returns->request((int)($context['order'] ?? 0), $feUser, $request->getAttribute('site'), $quantities, (string)($values['reason'] ?? ''), (string)($values['comment'] ?? ''));
            $this->flash('return.requested', [$return['number']], ContextualFeedbackSeverity::OK, $context);
        } catch (ReturnException $e) {
            $this->flash('return.error.' . $e->reason, $e->arguments, ContextualFeedbackSeverity::ERROR, $context);
        }
        throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1765960002);
    }

    private function flash(string $key, array $arguments, ContextualFeedbackSeverity $severity, array $context): void
    {
        $message = LocalizationUtility::translate($key, 'WsCommerce', $arguments) ?? $key;
        GeneralUtility::makeInstance(FlashMessageService::class)
            ->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'))
            ->enqueue(new FlashMessage($message, '', $severity, true));
    }
}
