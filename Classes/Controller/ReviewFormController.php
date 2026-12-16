<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use WapplerSystems\Commerce\Catalog\CatalogRepository;
use WapplerSystems\Commerce\Form\Factory\AbstractCommerceFormFactory;
use WapplerSystems\Commerce\Form\Factory\ReviewFormFactory;
use WapplerSystems\Commerce\Review\ReviewRepository;
use WapplerSystems\Commerce\Review\ReviewSettings;

/**
 * "Write a review" on the detail page: not cached inside the cached page (lib.commerceReviewForm, data "product").
 * Shows the EXT:form form (Review.form.yaml) to whoever may review (commerce.reviews.who), else why not – a login
 * hint, "only buyers", or "you already reviewed".
 */
final class ReviewFormController extends ActionController
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly ReviewRepository $reviews,
    ) {}

    public function formAction(): ResponseInterface
    {
        $site = $this->request->getAttribute('site');
        $settings = ReviewSettings::fromSite($site);
        // in the detail page: data "product"; loaded on its own (page type 1797440): the plugin argument
        $uid = (int)($this->request->getAttribute('currentContentObject')?->data['product'] ?? 0)
            ?: ($this->request->hasArgument('product') ? (int)$this->request->getArgument('product') : 0);
        $row = $uid > 0 && $settings->enabled ? $this->catalog->findByUid($uid) : null;
        if ($row === null) {
            return $this->htmlResponse('');
        }
        // reviews belong to the default language product
        $product = (int)($row['l10n_parent'] ?? 0) ?: (int)$row['uid'];
        // back to the product page (also when the form came through its own page type)
        $redirect = (string)$this->uriBuilder->reset()->setCreateAbsoluteUri(true)->setTargetPageType(0)
            ->uriFor('show', ['product' => (int)$row['uid']], 'Product', 'WsCommerce', 'ProductDetail');
        $user = $this->request->getAttribute('frontend.user');
        $userRow = $user instanceof FrontendUserAuthentication && is_array($user->user) ? $user->user : [];
        $feUser = (int)($userRow['uid'] ?? 0);
        $bought = $this->reviews->hasBought($product, $feUser, $site->getIdentifier());
        $state = match (true) {
            $settings->who !== 'everyone' && $feUser === 0 => 'login',
            $settings->who === 'buyers' && !$bought => 'buyersOnly',
            $feUser > 0 && $this->reviews->hasReviewed($product, $feUser) => 'already',
            default => 'form',
        };
        $author = trim((string)($userRow['first_name'] ?? '') . ' ' . mb_substr((string)($userRow['last_name'] ?? ''), 0, 1) . ((string)($userRow['last_name'] ?? '') !== '' ? '.' : ''))
            ?: (string)($userRow['name'] ?? '') ?: (string)($userRow['username'] ?? '');
        $this->view->assignMultiple([
            'state' => $state,
            'accountPid' => (int)($this->settings['accountPid'] ?? 0),
            'reviewForm' => $state !== 'form' ? null : [
                'persistenceIdentifier' => (string)\WapplerSystems\Commerce\Store\StoreSettings::of($site)->get('commerce.forms.review', 'EXT:ws_commerce/Resources/Private/Forms/Review.form.yaml'),
                'factory' => ReviewFormFactory::class,
                'override' => [
                    // post back to the URL the form came from (page type 1797440 with the product), not the bare page
                    'renderingOptions' => ['addQueryString' => 'untrusted', 'argumentsToBeExcludedFromQueryString' => ['cHash']],
                    AbstractCommerceFormFactory::CONTEXT => [
                        'product' => $product,
                        'productTitle' => (string)$row['title'],
                        'pid' => (int)$row['pid'],
                        'loggedIn' => $feUser > 0,
                        'author' => $author,
                        'verified' => $bought,
                        'redirect' => $redirect . '#reviews',
                        'flashQueue' => $this->getFlashMessageQueue()->getIdentifier(),
                    ],
                ],
            ],
        ]);
        return $this->htmlResponse()->withHeader('Cache-Control', 'private, no-store');
    }
}
