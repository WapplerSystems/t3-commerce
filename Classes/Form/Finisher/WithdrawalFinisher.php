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
use WapplerSystems\Commerce\Withdrawal\WithdrawalService;

/** Stores the withdrawal, sends the acknowledgement and shows date and time of receipt (post/redirect/get). */
final class WithdrawalFinisher extends AbstractFinisher
{
    public function __construct(private readonly WithdrawalService $withdrawals) {}

    protected function executeInternal()
    {
        $runtime = $this->finisherContext->getFormRuntime();
        $context = $runtime->getFormDefinition()->getRenderingOptions()[AbstractCommerceFormFactory::CONTEXT] ?? [];
        $request = $this->finisherContext->getRequest();
        $values = $this->finisherContext->getFormValues();
        $user = $request->getAttribute('frontend.user');
        $feUser = $user instanceof FrontendUserAuthentication && is_array($user->user) ? (int)($user->user['uid'] ?? 0) : 0;
        $withdrawal = $this->withdrawals->submit(
            $request->getAttribute('site'),
            (int)($request->getAttribute('language')?->getLanguageId() ?? 0),
            (string)($values['name'] ?? ''),
            (string)($values['email'] ?? ''),
            (string)($values['order_number'] ?? ''),
            (string)($values['statement'] ?? ''),
            $feUser,
        );
        $message = LocalizationUtility::translate('withdrawal.received', 'WsCommerce', [
            (string)$withdrawal['order_number'],
            date('d.m.Y', (int)$withdrawal['received_at']),
            date('H:i', (int)$withdrawal['received_at']),
            (string)$withdrawal['email'],
        ]) ?? 'withdrawal.received';
        GeneralUtility::makeInstance(FlashMessageService::class)
            ->getMessageQueueByIdentifier((string)($context['flashQueue'] ?? 'core.template.flashMessages'))
            ->enqueue(new FlashMessage($message, '', ContextualFeedbackSeverity::OK, true));
        throw new PropagateResponseException(new RedirectResponse((string)($context['redirect'] ?? '/'), 303), 1766000001);
    }
}
