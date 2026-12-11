<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Form\Factory\WithdrawalFormFactory;
use WapplerSystems\Commerce\Store\StoreSettings;
use WapplerSystems\Commerce\Withdrawal\WithdrawalSettings;

/**
 * Plugin "Withdrawal" (content element): the withdrawal function – reachable without login (link "Withdraw from
 * contract" in the footer, commerce.withdrawal.pid) and from the order in the customer account (order number
 * prefilled). Never cached.
 */
final class WithdrawalController extends ActionController
{
    public function formAction(?string $order = null): ResponseInterface
    {
        $site = $this->request->getAttribute('site');
        $settings = WithdrawalSettings::fromSite($site);
        $user = $this->request->getAttribute('frontend.user');
        $row = $user instanceof FrontendUserAuthentication && is_array($user->user) ? $user->user : [];
        $this->view->assignMultiple([
            'enabled' => $settings->enabled,
            'days' => $settings->days,
            'withdrawalForm' => !$settings->enabled ? null : [
                'persistenceIdentifier' => (string)StoreSettings::of($site)->get('commerce.forms.withdrawal', 'EXT:ws_commerce/Resources/Private/Forms/Withdrawal.form.yaml'),
                'factory' => WithdrawalFormFactory::class,
                'override' => [
                    AbstractCommerceFormFactory::CONTEXT => [
                        'orderNumber' => mb_substr(trim((string)$order), 0, 64),
                        'name' => trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')) ?: (string)($row['name'] ?? ''),
                        'email' => (string)($row['email'] ?? ''),
                        'loggedIn' => $row !== [],
                        'redirect' => (string)$this->uriBuilder->reset()->setCreateAbsoluteUri(true)->build(),
                        'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                    ],
                ],
            ],
        ]);
        return $this->htmlResponse()->withHeader('Cache-Control', 'private, no-store');
    }
}
