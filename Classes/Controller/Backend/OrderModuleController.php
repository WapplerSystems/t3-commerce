<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Checkout\CheckoutSettings;
use WapplerSystems\Commerce\Order\OrderMailer;
use WapplerSystems\Commerce\Order\OrderCsvExporter;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use WapplerSystems\Commerce\Download\DownloadService;
use WapplerSystems\Commerce\Order\Exception\OrderTransitionException;
use WapplerSystems\Commerce\Order\OrderRepository;
use WapplerSystems\Commerce\Order\OrderStatus;
use WapplerSystems\Commerce\Order\OrderWorkflow;

/**
 * Backend module "Shop > Orders": the orders of the folder chosen in the page tree.
 * list (filters: status, payment status, search; 50 per page) → show (customer, items, totals, history, actions)
 * → change (POST, through OrderWorkflow) → back to show with a flash message.
 * Reading needs show access to the folder and select access to the table; changing is checked by OrderWorkflow.
 */
#[AsController]
final class OrderModuleController
{
    private const ROUTE = 'commerce_orders';
    private const PER_PAGE = 50;
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:';

    public function __construct(
        private readonly \Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher,
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ConnectionPool $connectionPool,
        private readonly OrderRepository $orders,
        private readonly OrderWorkflow $workflow,
        private readonly UriBuilder $uriBuilder,
        private readonly FlashMessageService $flashMessageService,
        private readonly DownloadService $downloads,
        private readonly OrderMailer $mailer,
        private readonly OrderCsvExporter $exporter,
        private readonly SiteFinder $siteFinder,
        private readonly \WapplerSystems\Commerce\Invoice\InvoiceRenderer $invoices,
        private readonly \WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator $zugferd,
        private readonly \WapplerSystems\Commerce\Refund\CreditMemoService $creditMemos,
        private readonly \WapplerSystems\Commerce\Refund\CreditMemoRepository $memoRepository,
        private readonly \WapplerSystems\Commerce\Returns\ReturnService $returnService,
        private readonly \WapplerSystems\Commerce\Returns\ReturnRepository $returnRepository,
        private readonly \WapplerSystems\Commerce\Withdrawal\WithdrawalService $withdrawals,
        private readonly \WapplerSystems\Commerce\Quote\QuoteService $quotes,
        private readonly \WapplerSystems\Commerce\Payment\OnlineRefundService $onlineRefunds,
        private readonly \WapplerSystems\Commerce\Shipping\ShipmentService $shipmentService,
        private readonly \WapplerSystems\Commerce\Shipping\ShipmentRepository $shipmentRepository,
        private readonly \WapplerSystems\Commerce\Order\BackendOrderService $backendOrders,
        private readonly \TYPO3\CMS\Backend\Template\Components\ComponentFactory $componentFactory,
    ) {}

    /** the current request, for ModifyOrderModuleViewEvent */
    private ?ServerRequestInterface $request = null;

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $this->request = $request;
        $params = array_merge($request->getQueryParams(), (array)($request->getParsedBody() ?? []));
        $id = (int)($params['id'] ?? 0);
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($this->label('mlang_orders.title'));
        // amounts in the language of the backend user
        $locale = (string)($this->languageService()->getLocale() ?? 'en');
        $view->assign('locale', $locale === 'default' ? 'en' : $locale);
        $page = $id > 0 ? BackendUtility::readPageAccess($id, $this->user()->getPagePermsClause(Permission::PAGE_SHOW)) : false;
        if ($page !== false && $page !== []) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($page);
        }
        if ($page === false || $page === [] || !$this->user()->check('tables_select', OrderRepository::TABLE)) {
            $view->assign('noAccess', $id > 0);
            return $view->renderResponse('Backend/Order/Index');
        }

        return match ((string)($params['action'] ?? '')) {
            'show' => $this->show($view, $id, (int)($params['order'] ?? 0)),
            'change' => $this->change($request, $id, $params),
            'renewDownloads' => $this->renewDownloads($request, $id, (int)($params['order'] ?? 0)),
            'resendConfirmation' => $this->resendConfirmation($request, $id, (int)($params['order'] ?? 0)),
            'invoice', 'invoicePdf', 'xrechnung', 'creditNote', 'creditNotePdf', 'creditNoteXml' => $this->invoice($request, $id, (int)($params['order'] ?? 0), (string)$params['action'], (int)($params['memo'] ?? 0)),
            'createCreditMemo' => $this->createCreditMemo($request, $id, $params),
            'createShipment' => $this->createShipment($request, $id, $params),
            'create' => $this->createOrder($view, $request, $id, $params),
            'reorder' => $this->createOrder($view, $request, $id, $this->reorderParams((int)($params['order'] ?? 0), $id)),
            'returnStep' => $this->returnStep($request, $id, $params),
            'withdrawalProcessed' => $this->withdrawalProcessed($request, $id, $params),
            'quotes' => $this->quotesList($view, $id, $params),
            'quoteAnswered' => $this->quoteAnswered($request, $id, $params),
            'export', 'exportItems' => $this->export($request, $id, $params),
            default => $this->list($view, $id, $params),
        };
    }

    /** @return array{status: string, payment: string, search: string, returns: string} */
    private function filter(array $params): array
    {
        return [
            'status' => in_array($params['status'] ?? '', OrderStatus::all(), true) ? $params['status'] : '',
            'payment' => in_array($params['payment'] ?? '', OrderStatus::PAYMENT_STATUSES, true) ? $params['payment'] : '',
            'search' => mb_substr(trim((string)($params['search'] ?? '')), 0, 100),
            // only orders with open return requests
            'returns' => ($params['returns'] ?? '') === '1' ? '1' : '',
        ];
    }

    private function list(ModuleTemplate $view, int $id, array $params): ResponseInterface
    {
        $filter = $this->filter($params);
        $count = (int)$this->listQuery($id, $filter)->count('uid')->executeQuery()->fetchOne();
        $pages = max(1, (int)ceil($count / self::PER_PAGE));
        $current = min($pages, max(1, (int)($params['page'] ?? 1)));
        $rows = $this->listQuery($id, $filter)
            ->select('uid', 'order_number', 'crdate', 'status', 'payment_status', 'email', 'billing_first_name', 'billing_last_name', 'billing_company', 'grand_total', 'currency', 'shipping_title', 'payment_title')
            ->orderBy('crdate', 'DESC')->addOrderBy('uid', 'DESC')
            ->setMaxResults(self::PER_PAGE)
            ->setFirstResult(($current - 1) * self::PER_PAGE)
            ->executeQuery()
            ->fetchAllAssociative();
        $openReturns = $this->returnRepository->countOpen(array_map('intval', array_column($rows, 'uid')));
        $openWithdrawals = $this->withdrawals->countOpen(array_map('intval', array_column($rows, 'uid')));
        foreach ($rows as &$row) {
            $row['url'] = $this->url(['id' => $id, 'action' => 'show', 'order' => $row['uid']]);
            $row['openReturns'] = $openReturns[(int)$row['uid']] ?? 0;
            $row['openWithdrawals'] = $openWithdrawals[(int)$row['uid']] ?? 0;
        }
        unset($row);
        // withdrawals without a matching order (wrong number or e-mail): to clarify, shown above the list
        try {
            $folderSite = $this->siteFinder->getSiteByPageId($id)->getIdentifier();
        } catch (\TYPO3\CMS\Core\Exception\SiteNotFoundException) {
            $folderSite = '';
        }
        $unmatched = $folderSite !== '' ? $this->withdrawals->unmatched($folderSite) : [];
        $newQuotes = $folderSite !== '' ? count($this->quotes->find([$folderSite], 'new')) : 0;
        $view->assignMultiple([
            'id' => $id,
            'unmatchedWithdrawals' => $unmatched,
            'newQuotes' => $newQuotes,
            'quotesUrl' => $this->url(['id' => $id, 'action' => 'quotes']),
            'createUrl' => $this->user()->check('tables_modify', OrderRepository::TABLE) ? $this->url(['id' => $id, 'action' => 'create']) : '',
            'canProcessWithdrawals' => $this->user()->check('tables_modify', OrderRepository::TABLE),
            'orders' => $rows,
            'count' => $count,
            'filter' => $filter,
            'statuses' => OrderStatus::all(),
            'paymentStatuses' => OrderStatus::PAYMENT_STATUSES,
            'formUrl' => $this->url(['id' => $id]),
            'pagination' => [
                'current' => $current,
                'pages' => $pages,
                'previous' => $current > 1 ? $this->url(['id' => $id, 'page' => $current - 1] + array_filter($filter)) : null,
                'next' => $current < $pages ? $this->url(['id' => $id, 'page' => $current + 1] + array_filter($filter)) : null,
            ],
        ]);
        $extension = $this->eventDispatcher->dispatch(new Event\ModifyOrderModuleViewEvent('list', $rows, $id, $this->request));
        $view->assign('extraColumns', $extension->getColumns());
        return $view->renderResponse('Backend/Order/List');
    }

    private function show(ModuleTemplate $view, int $id, int $uid): ResponseInterface
    {
        $order = $this->orders->findByUid($uid);
        if ($order === null || (int)$order['pid'] !== $id) {
            $this->flash($this->label('error.not_found'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->url(['id' => $id]));
        }
        $history = $this->workflow->findHistory($uid);
        foreach ($history as &$entry) {
            $entry['user'] = (string)(BackendUtility::getRecord('be_users', (int)$entry['be_user'], 'username', '', false)['username'] ?? '');
        }
        $actions = [];
        foreach ([OrderStatus::FIELD_STATUS, OrderStatus::FIELD_PAYMENT] as $field) {
            foreach (OrderStatus::next($field, (string)$order[$field]) as $to) {
                $actions[$field][] = ['to' => $to, 'mail' => OrderWorkflow::hasMail($field, $to)];
            }
        }
        $backButton = $this->componentFactory->createLinkButton()
            ->setHref($this->url(['id' => $id]))
            ->setTitle($this->label('back'))
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory()->getIcon('actions-view-go-back', \TYPO3\CMS\Core\Imaging\IconSize::SMALL));
        $view->getDocHeaderComponent()->getButtonBar()->addButton($backButton);
        $view->assignMultiple([
            'id' => $id,
            'order' => $order,
            'items' => $this->orders->findItems($uid),
            'taxLines' => json_decode((string)$order['tax_breakdown'], true) ?: [],
            'history' => $history,
            'actions' => $actions,
            'canChange' => $this->workflow->canChange($order, $this->user()),
            'changeUrl' => $this->url(['id' => $id]),
            'invoiceUrl' => $this->url(['id' => $id, 'action' => 'invoice', 'order' => $uid]),
            'reorderUrl' => $this->url(['id' => $id, 'action' => 'reorder', 'order' => $uid]),
            'createdBy' => (int)$order['created_by'] > 0 ? (string)(BackendUtility::getRecord('be_users', (int)$order['created_by'], 'username')['username'] ?? '#' . $order['created_by']) : '',
            'invoicePdfUrl' => $this->url(['id' => $id, 'action' => 'invoicePdf', 'order' => $uid]),
            'xrechnungUrl' => $this->url(['id' => $id, 'action' => 'xrechnung', 'order' => $uid]),
            'creditMemos' => array_map(fn(array $memo) => $memo + [
                'url' => $this->url(['id' => $id, 'action' => 'creditNote', 'order' => $uid, 'memo' => $memo['uid']]),
                'pdfUrl' => $this->url(['id' => $id, 'action' => 'creditNotePdf', 'order' => $uid, 'memo' => $memo['uid']]),
                'xmlUrl' => $this->url(['id' => $id, 'action' => 'creditNoteXml', 'order' => $uid, 'memo' => $memo['uid']]),
            ], $this->memoRepository->findForOrder($uid)),
            'refundable' => $refundable = $this->creditMemos->refundable($order),
            'returns' => $this->returnRepository->findForOrder($uid),
            'onlineRefund' => $this->onlineRefunds->options($order),
            'shippable' => $shippable = $this->shipmentService->shippable($order),
            'canShip' => !in_array($order['status'], OrderStatus::NOT_SHIPPABLE, true) && array_sum(array_column($shippable, 'remaining')) > 0,
            'shipments' => array_map(fn(array $s) => $s + ['trackingUrl' => $this->trackingUrl($order, (string)$s['carrier'], (string)$s['tracking_number'])], $this->shipmentRepository->findForOrder($uid)),
            'carriers' => array_keys($this->carriersOf($order)),
            'withdrawals' => $this->withdrawals->forOrder($uid),
            'canRefund' => bccomp((string)$order['refunded_total'], (string)$order['grand_total'], 2) < 0
                && (array_filter(array_column($refundable['items'], 'quantity')) !== [] || bccomp($refundable['shipping'], '0', 2) > 0 || bccomp($refundable['fee'], '0', 2) > 0),
            // prepayment not paid yet: shipping is possible, but worth a warning
            'warnUnpaid' => $order['payment_provider'] === 'prepayment' && $order['payment_status'] !== 'paid',
            'downloads' => $downloads = $this->downloads->findForOrder($uid),
            'hasActiveDownloads' => in_array('active', array_column($downloads, 'status'), true),
            'hasDownloadItems' => array_filter($this->orders->findItems($uid), static fn(array $i) => (string)$i['downloadable_links'] !== '') !== [],
        ]);
        $view->assign('extraPanels', $this->eventDispatcher->dispatch(new Event\ModifyOrderModuleViewEvent('show', [$order], $id, $this->request))->getPanels());
        return $view->renderResponse('Backend/Order/Show');
    }

    private function change(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $uid = (int)($params['order'] ?? 0);
        $back = $this->url(['id' => $id, 'action' => 'show', 'order' => $uid]);
        if ($request->getMethod() !== 'POST') {
            return new RedirectResponse($back);
        }
        $order = $this->orders->findByUid($uid);
        if ($order === null || (int)$order['pid'] !== $id) {
            $this->flash($this->label('error.not_found'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->url(['id' => $id]));
        }
        $field = (string)($params['field'] ?? '');
        $to = (string)($params['to'] ?? '');
        try {
            $result = $this->workflow->change(
                $uid,
                $field,
                $to,
                $this->user(),
                (string)($params['comment'] ?? ''),
                (bool)($params['notify'] ?? false),
                (string)($params['tracking'] ?? ''),
                (string)($params['expected'] ?? ''),
            );
            $custom = $field === OrderStatus::FIELD_STATUS ? \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\WapplerSystems\Commerce\Order\OrderStatusRepository::class)->find($to) : null;
            $this->flash(sprintf($this->label('changed'), $custom !== null ? $custom['label'] : $this->label($field . '.' . $to)), ContextualFeedbackSeverity::OK);
            if ($field === OrderStatus::FIELD_STATUS && $to === 'canceled' && (int)$order['paid_at'] > 0) {
                // canceled after payment: say where the money is (credit memo listener, online refund if possible)
                $after = $this->orders->findByUid($uid) ?? $order;
                $memos = $this->memoRepository->findForOrder($uid);
                if (bccomp((string)$after['refunded_total'], (string)$after['grand_total'], 2) < 0) {
                    $this->flash($this->label('refund.cancel.open'), ContextualFeedbackSeverity::WARNING);
                } elseif ($memos !== [] && (string)end($memos)['refund_status'] === '') {
                    $this->flash($this->label('refund.cancel.offline'), ContextualFeedbackSeverity::INFO);
                } elseif ($memos !== []) {
                    $this->flashOnlineRefund(end($memos));
                }
            }
            if ($result['mailError'] !== null) {
                $this->flash(sprintf($this->label('error.mail'), $result['mailError']), ContextualFeedbackSeverity::WARNING);
            } elseif ((bool)($params['notify'] ?? false) && OrderWorkflow::hasMail($field, $to)) {
                $this->flash(sprintf($this->label('mailSent'), (string)$order['email']), ContextualFeedbackSeverity::INFO);
            }
        } catch (OrderTransitionException $e) {
            $this->flash($this->label('error.' . $e->reason), ContextualFeedbackSeverity::ERROR);
        }
        return new RedirectResponse($back);
    }

    /**
     * A withdrawal is handled; for a declaration without a matching order, the order number entered in the module
     * assigns it (an order of this folder).
     */
    private function withdrawalProcessed(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $orderUid = (int)($params['order'] ?? 0);
        $back = $orderUid > 0 ? $this->url(['id' => $id, 'action' => 'show', 'order' => $orderUid]) : $this->url(['id' => $id]);
        if ($request->getMethod() !== 'POST' || !$this->user()->check('tables_modify', OrderRepository::TABLE)) {
            return new RedirectResponse($back);
        }
        $assign = 0;
        $number = trim((string)($params['assign'] ?? ''));
        if ($number !== '') {
            $qb = $this->connectionPool()->getQueryBuilderForTable(OrderRepository::TABLE);
            $assign = (int)$qb->select('uid')->from(OrderRepository::TABLE)->where(
                $qb->expr()->eq('order_number', $qb->createNamedParameter($number)),
                $qb->expr()->eq('pid', $qb->createNamedParameter($id, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)),
            )->executeQuery()->fetchOne();
            if ($assign === 0) {
                $this->flash($this->label('withdrawal.error.orderNotFound'), ContextualFeedbackSeverity::ERROR);
                return new RedirectResponse($back);
            }
        }
        $done = $this->withdrawals->markProcessed((int)($params['withdrawal'] ?? 0), (int)($this->user()->user['uid'] ?? 0), $assign);
        $this->flash($this->label($done ? 'withdrawal.processed' : 'error.not_found'), $done ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR);
        return new RedirectResponse($back);
    }

    /** Quote requests of the folder's site; "new" first, then answered. */
    private function quotesList(ModuleTemplate $view, int $id, array $params): ResponseInterface
    {
        try {
            $site = $this->siteFinder->getSiteByPageId($id)->getIdentifier();
        } catch (\TYPO3\CMS\Core\Exception\SiteNotFoundException) {
            $site = '';
        }
        $status = in_array($params['status'] ?? '', \WapplerSystems\Commerce\Quote\QuoteService::STATUSES, true) ? (string)$params['status'] : 'new';
        $backButton = $this->componentFactory->createLinkButton()
            ->setHref($this->url(['id' => $id]))
            ->setTitle($this->label('back'))
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory()->getIcon('actions-view-go-back', \TYPO3\CMS\Core\Imaging\IconSize::SMALL));
        $view->getDocHeaderComponent()->getButtonBar()->addButton($backButton);
        $view->assignMultiple([
            'id' => $id,
            'status' => $status,
            'quotes' => $site !== '' ? $this->quotes->find([$site], $status) : [],
            'formUrl' => $this->url(['id' => $id]),
            'newUrl' => $this->url(['id' => $id, 'action' => 'quotes', 'status' => 'new']),
            'answeredUrl' => $this->url(['id' => $id, 'action' => 'quotes', 'status' => 'answered']),
            'canAnswer' => $this->user()->check('tables_modify', OrderRepository::TABLE),
        ]);
        return $view->renderResponse('Backend/Order/Quotes');
    }

    private function quoteAnswered(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $back = $this->url(['id' => $id, 'action' => 'quotes']);
        if ($request->getMethod() === 'POST' && $this->user()->check('tables_modify', OrderRepository::TABLE)) {
            $done = $this->quotes->markAnswered((int)($params['quote'] ?? 0), (int)($this->user()->user['uid'] ?? 0));
            $this->flash($this->label($done ? 'quote.answered' : 'error.not_found'), $done ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR);
        }
        return new RedirectResponse($back);
    }

    private function connectionPool(): \TYPO3\CMS\Core\Database\ConnectionPool
    {
        return \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class);
    }

    /** New tokens for all active downloads of the order, mailed to the customer (lost mail, forwarded link). */
    private function renewDownloads(ServerRequestInterface $request, int $id, int $uid): ResponseInterface
    {
        $back = $this->url(['id' => $id, 'action' => 'show', 'order' => $uid]);
        $order = $this->orders->findByUid($uid);
        if ($request->getMethod() !== 'POST' || $order === null || (int)$order['pid'] !== $id) {
            return new RedirectResponse($back);
        }
        if (!$this->workflow->canChange($order, $this->user())) {
            $this->flash($this->label('error.no_access'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $count = $this->downloads->renew($order);
        $this->flash(
            $count > 0 ? sprintf($this->label('downloads.renewed'), $count) : $this->label('downloads.nothingToRenew'),
            $count > 0 ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::INFO
        );
        $this->user()->writelog(
            \TYPO3\CMS\Core\SysLog\Type::DB,
            \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
            \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
            null,
            'Order {number}: {count} new download links sent',
            ['number' => $order['order_number'], 'count' => $count],
            OrderRepository::TABLE,
            $uid,
            null,
            $id,
        );
        return new RedirectResponse($back);
    }

    /** The printable invoice (same page as for the customer), in a new window. */
    private function invoice(ServerRequestInterface $request, int $id, int $uid, string $format, int $memoUid = 0): ResponseInterface
    {
        $order = $this->orders->findByUid($uid);
        if ($order === null || (int)$order['pid'] !== $id) {
            $this->flash($this->label('error.not_found'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->url(['id' => $id]));
        }
        $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
        $memo = null;
        if (str_starts_with($format, 'creditNote')) {
            $memo = $this->memoRepository->findByUid($memoUid);
            if ($memo === null || (int)$memo['order_uid'] !== $uid) {
                return new RedirectResponse($this->url(['id' => $id, 'action' => 'show', 'order' => $uid]));
            }
        }
        $format = match ($format) {
            'creditNote' => 'invoice',
            'creditNotePdf' => 'invoicePdf',
            'creditNoteXml' => 'xrechnung',
            default => $format,
        };
        if ($format === 'invoicePdf') {
            // the PDF also without e-invoice (then a plain PDF)
            return (new \TYPO3\CMS\Core\Http\Response())
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', 'attachment; filename="' . \WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator::fileName($order, 'pdf', $memo) . '"')
                ->withHeader('Cache-Control', 'no-store, private')
                ->withBody((new StreamFactory())->createStream($this->zugferd->pdf($order, $site, $memo)));
        }
        if ($format !== 'invoice') {
            $missing = \WapplerSystems\Commerce\Invoice\EInvoiceBuilder::missingSettings(\WapplerSystems\Commerce\Invoice\InvoiceSettings::fromSite($site), CheckoutSettings::fromSite($site));
            if ($missing !== []) {
                $this->flash(sprintf($this->label('einvoice.missing'), implode(', ', array_map(static fn(string $k) => 'commerce.invoice.' . $k, $missing))), ContextualFeedbackSeverity::ERROR);
                return new RedirectResponse($this->url(['id' => $id, 'action' => 'show', 'order' => $uid]));
            }
            $pdf = $format === 'invoicePdf';
            return (new \TYPO3\CMS\Core\Http\Response())
                ->withHeader('Content-Type', $pdf ? 'application/pdf' : 'application/xml; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="' . \WapplerSystems\Commerce\Invoice\ZugferdPdfGenerator::fileName($order, $pdf ? 'pdf' : 'xrechnung.xml', $memo) . '"')
                ->withHeader('Cache-Control', 'no-store, private')
                ->withBody((new StreamFactory())->createStream($pdf ? $this->zugferd->pdf($order, $site, $memo) : $this->zugferd->xrechnung($order, $site, $memo)));
        }
        $html = $this->invoices->render($order, $site, $request, false, '', $memo);
        return (new \TYPO3\CMS\Core\Http\HtmlResponse($html))->withHeader('Cache-Control', 'no-store, private');
    }

    /**
     * Credit memo for chosen quantities (and shipping / payment fee) of the order, optionally back into stock and
     * mailed to the customer.
     */
    private function createCreditMemo(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $uid = (int)($params['order'] ?? 0);
        $back = $this->url(['id' => $id, 'action' => 'show', 'order' => $uid]);
        $order = $this->orders->findByUid($uid);
        if ($request->getMethod() !== 'POST' || $order === null || (int)$order['pid'] !== $id) {
            return new RedirectResponse($back);
        }
        if (!$this->workflow->canChange($order, $this->user())) {
            $this->flash($this->label('error.no_access'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $quantities = [];
        foreach ((array)($params['qty'] ?? []) as $item => $quantity) {
            $quantities[(int)$item] = max(0, (int)$quantity);
        }
        try {
            $memo = $this->creditMemos->create(
                $uid,
                $quantities,
                (string)($params['shipping'] ?? '0'),
                (bool)($params['restock'] ?? false),
                (string)($params['comment'] ?? ''),
                (int)($this->user()->user['uid'] ?? 0),
                0,
                (string)($params['fee'] ?? '0'),
                (bool)($params['online'] ?? false),
            );
        } catch (\WapplerSystems\Commerce\Refund\Exception\RefundException $e) {
            $this->flash(vsprintf($this->label('refund.error.' . $e->reason), $e->arguments), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $this->flash(sprintf($this->label('refund.created'), $memo['number'], $memo['grand_total'] . ' ' . $order['currency']), ContextualFeedbackSeverity::OK);
        $this->flashOnlineRefund($memo);
        if ((bool)($params['notify'] ?? false)) {
            $error = $this->creditMemos->sendMail($memo);
            $this->flash(
                $error === null ? sprintf($this->label('mailSent'), (string)$order['email']) : sprintf($this->label('error.mail'), $error),
                $error === null ? ContextualFeedbackSeverity::INFO : ContextualFeedbackSeverity::WARNING
            );
        }
        $this->user()->writelog(
            \TYPO3\CMS\Core\SysLog\Type::DB,
            \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
            \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
            null,
            'Order {number}: credit memo {memo} over {amount}',
            ['number' => $order['order_number'], 'memo' => $memo['number'], 'amount' => $memo['grand_total']],
            OrderRepository::TABLE,
            $uid,
            null,
            $id,
        );
        return new RedirectResponse($back);
    }

    /**
     * New order in the backend (phone / mail order, Magento "Create New Order"): products by SKU, customer, addresses,
     * methods; "calculate" shows prices and totals as the shop would, "place" stores the order (OrderService).
     */
    private function createOrder(ModuleTemplate $view, ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        if (!$this->user()->check('tables_modify', OrderRepository::TABLE)) {
            $this->flash($this->label('error.no_access'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->url(['id' => $id]));
        }
        try {
            $site = $this->siteFinder->getSiteByPageId($id);
        } catch (\TYPO3\CMS\Core\Exception\SiteNotFoundException) {
            $this->flash($this->label('create.error.site'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->url(['id' => $id]));
        }
        $settings = \WapplerSystems\Commerce\Checkout\CheckoutSettings::fromSite($site);
        $lines = [];
        foreach ((array)($params['lines'] ?? []) as $line) {
            $lines[] = ['sku' => trim((string)($line['sku'] ?? '')), 'quantity' => max(0, (int)($line['quantity'] ?? 0))];
        }
        $lines = array_values(array_filter($lines, static fn(array $l) => $l['sku'] !== ''));
        $form = [
            'email' => trim((string)($params['email'] ?? '')),
            'phone' => trim((string)($params['phone'] ?? '')),
            'billing' => array_map('strval', (array)($params['billing'] ?? [])) + ['country' => $settings->countries[0] ?? ''],
            'shipping' => array_map('strval', (array)($params['shipping'] ?? [])) + ['country' => $settings->countries[0] ?? ''],
            'shipping_same' => (bool)($params['shipping_same'] ?? true),
            'shipping_method' => (int)($params['shipping_method'] ?? 0),
            'payment_method' => (int)($params['payment_method'] ?? 0),
            'coupon' => trim((string)($params['coupon'] ?? '')),
            'comment' => trim((string)($params['comment'] ?? '')),
            'buyer_vat_id' => trim((string)($params['buyer_vat_id'] ?? '')),
            'buyer_reference' => trim((string)($params['buyer_reference'] ?? '')),
            'notify' => (bool)($params['notify'] ?? ($request->getMethod() !== 'POST')),
        ];
        $customer = $this->backendOrders->findCustomer($form['email']);
        $data = \WapplerSystems\Commerce\Checkout\CheckoutData::fromArray([
            'email' => $form['email'], 'phone' => $form['phone'], 'terms' => 1,
            'shipping_same' => $form['shipping_same'] ? 1 : 0, 'shipping_method' => $form['shipping_method'], 'payment_method' => $form['payment_method'],
            'coupon' => $form['coupon'], 'comment' => $form['comment'], 'buyer_vat_id' => $form['buyer_vat_id'], 'buyer_reference' => $form['buyer_reference'],
            'billing' => $form['billing'], 'shipping' => $form['shipping'],
        ]);
        $errors = [];
        $result = null;
        $submit = $request->getMethod() === 'POST' ? (string)($params['submit'] ?? '') : '';
        if ($submit !== '') {
            foreach ($this->missingFields($form, $settings) as $field) {
                $errors[] = sprintf($this->label('create.error.required'), $this->label('create.field.' . $field));
            }
            // with missing fields only calculate, so every problem (SKUs, stock, methods) is reported at once
            $result = $submit === 'place' && $errors === []
                ? $this->backendOrders->place($site, $lines, $data, (int)($customer['uid'] ?? 0), (int)($this->user()->user['uid'] ?? 0), $form['notify'])
                : $this->backendOrders->preview($site, $lines, $data, (int)($customer['uid'] ?? 0));
            foreach ($result['errors'] ?? [] as $error) {
                $message = vsprintf($this->label($error['key']), $error['arguments']);
                if (isset($error['cart'])) {
                    $message .= ' ' . vsprintf($GLOBALS['LANG']->sL('LLL:EXT:ws_commerce/Resources/Private/Language/locallang.xlf:cart.error.' . $error['cart']['reason']) ?: $error['cart']['reason'], array_map('strval', $error['cart']['arguments']));
                }
                $errors[] = $message;
            }
            if (isset($result['order'])) {
                $order = $result['order'];
                $this->flash(sprintf($this->label('create.created'), $order['order_number']), ContextualFeedbackSeverity::OK);
                if ($form['notify']) {
                    $this->flash(sprintf($this->label('mailSent'), $form['email']), ContextualFeedbackSeverity::INFO);
                }
                $this->user()->writelog(\TYPO3\CMS\Core\SysLog\Type::DB, \TYPO3\CMS\Core\SysLog\Action\Database::INSERT, \TYPO3\CMS\Core\SysLog\Error::MESSAGE, null,
                    'Order {number} entered in the backend', ['number' => $order['order_number']], OrderRepository::TABLE, (int)$order['uid'], null, (int)$order['pid']);
                return new RedirectResponse($this->url(['id' => (int)$order['pid'], 'action' => 'show', 'order' => (int)$order['uid']]));
            }
        }
        $backButton = $this->componentFactory->createLinkButton()
            ->setHref($this->url(['id' => $id]))
            ->setTitle($this->label('back'))
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory()->getIcon('actions-view-go-back', \TYPO3\CMS\Core\Imaging\IconSize::SMALL));
        $view->getDocHeaderComponent()->getButtonBar()->addButton($backButton);
        // at least 8 product rows, 3 empty ones below the entered lines
        $rows = $lines;
        while (count($rows) < max(8, count($lines) + 3)) {
            $rows[] = ['sku' => '', 'quantity' => 1];
        }
        $summary = $result['summary'] ?? null;
        $view->assignMultiple([
            'id' => $id,
            'formUrl' => $this->url(['id' => $id, 'action' => 'create']),
            'form' => $form,
            'rows' => $rows,
            'customer' => $customer,
            'errors' => $errors,
            'summary' => $summary,
            'calculated' => $submit === 'calculate' && $summary !== null && $errors === [],
            'countries' => $settings->countries,
            'products' => $this->productChoices($settings->storagePids),
            'shippingMethods' => $summary?->shippingMethods ?? $this->methodRows('tx_wscommerce_domain_model_shippingmethod', $settings->storagePids),
            'paymentMethods' => $this->backendOrders->offlineMethods($summary?->paymentMethods ?? $this->methodRows('tx_wscommerce_domain_model_paymentmethod', $settings->storagePids)),
            'currency' => $settings->currency,
        ]);
        return $view->renderResponse('Backend/Order/Create');
    }

    /** @return list<string> required fields left empty */
    private function missingFields(array $form, \WapplerSystems\Commerce\Checkout\CheckoutSettings $settings): array
    {
        $missing = [];
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $missing[] = 'email';
        }
        foreach (['first_name', 'last_name', 'street', 'zip', 'city'] as $field) {
            if (trim($form['billing'][$field] ?? '') === '') {
                $missing[] = 'billing_' . $field;
            }
            if (!$form['shipping_same'] && trim($form['shipping'][$field] ?? '') === '') {
                $missing[] = 'shipping_' . $field;
            }
        }
        if (!in_array($form['billing']['country'] ?? '', $settings->countries, true)) {
            $missing[] = 'billing_country';
        }
        // state / province where the country has them (USA, Canada)
        foreach (['billing', 'shipping'] as $type) {
            if ($type === 'shipping' && $form['shipping_same']) {
                continue;
            }
            if (\WapplerSystems\Commerce\Address\Regions::has((string)($form[$type]['country'] ?? '')) && trim($form[$type]['region'] ?? '') === '') {
                $missing[] = $type . '_region';
            }
        }
        return $missing;
    }

    /** Form values from an existing order (reorder): customer, addresses, methods and the lines by SKU. */
    private function reorderParams(int $uid, int $id): array
    {
        $order = $this->orders->findByUid($uid);
        if ($order === null || (int)$order['pid'] !== $id) {
            return [];
        }
        $address = static function (array $order, string $prefix): array {
            $result = [];
            foreach (\WapplerSystems\Commerce\Checkout\CheckoutData::ADDRESS_FIELDS as $field) {
                $result[$field] = (string)($order[$prefix . $field] ?? '');
            }
            return $result;
        };
        return [
            'email' => $order['email'], 'phone' => $order['phone'],
            'billing' => $address($order, 'billing_'), 'shipping' => $address($order, 'shipping_'),
            'shipping_same' => (int)$order['shipping_same'], 'shipping_method' => (int)$order['shipping_method'], 'payment_method' => (int)$order['payment_method'],
            'buyer_vat_id' => $order['buyer_vat_id'], 'buyer_reference' => $order['buyer_reference'],
            'lines' => \WapplerSystems\Commerce\Order\BackendOrderService::linesOf($this->orders->findItems($uid)),
        ];
    }

    /** SKUs for the product rows (datalist). @return list<array{sku: string, title: string}> */
    private function productChoices(array $storagePids): array
    {
        if ($storagePids === []) {
            return [];
        }
        $qb = $this->connectionPool()->getQueryBuilderForTable('tx_wscommerce_domain_model_product');
        return $qb->select('sku', 'title')->from('tx_wscommerce_domain_model_product')->where(
            $qb->expr()->in('pid', $qb->createNamedParameter($storagePids, \TYPO3\CMS\Core\Database\Connection::PARAM_INT_ARRAY)),
            $qb->expr()->eq('sys_language_uid', 0),
            $qb->expr()->neq('sku', $qb->createNamedParameter('')),
            $qb->expr()->notIn('product_type', $qb->createNamedParameter(['configurable', 'grouped'], \TYPO3\CMS\Core\Database\Connection::PARAM_STR_ARRAY)),
        )->orderBy('sku')->setMaxResults(1000)->executeQuery()->fetchAllAssociative();
    }

    /** @return list<array<string, mixed>> */
    private function methodRows(string $table, array $storagePids): array
    {
        if ($storagePids === []) {
            return [];
        }
        $qb = $this->connectionPool()->getQueryBuilderForTable($table);
        return $qb->select('*')->from($table)->where(
            $qb->expr()->in('pid', $qb->createNamedParameter($storagePids, \TYPO3\CMS\Core\Database\Connection::PARAM_INT_ARRAY)),
            $qb->expr()->eq('sys_language_uid', 0),
        )->orderBy('sorting')->executeQuery()->fetchAllAssociative();
    }

    /** Shipment of chosen pieces with carrier and tracking number, optionally mailed to the customer. */
    private function createShipment(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $uid = (int)($params['order'] ?? 0);
        $back = $this->url(['id' => $id, 'action' => 'show', 'order' => $uid]);
        $order = $this->orders->findByUid($uid);
        if ($request->getMethod() !== 'POST' || $order === null || (int)$order['pid'] !== $id) {
            return new RedirectResponse($back);
        }
        if (!$this->workflow->canChange($order, $this->user())) {
            $this->flash($this->label('error.no_access'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $quantities = [];
        foreach ((array)($params['qty'] ?? []) as $item => $quantity) {
            $quantities[(int)$item] = max(0, (int)$quantity);
        }
        $notify = (bool)($params['notify'] ?? false);
        try {
            $result = $this->shipmentService->create($uid, $quantities, (string)($params['carrier'] ?? ''), (string)($params['tracking'] ?? ''), (string)($params['comment'] ?? ''), $notify, $this->user());
        } catch (\WapplerSystems\Commerce\Shipping\Exception\ShipmentException $e) {
            $this->flash(vsprintf($this->label('shipment.error.' . $e->reason), $e->arguments), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $this->flash(sprintf($this->label($result['complete'] ? 'shipment.created.complete' : 'shipment.created'), $result['shipment']['number']), ContextualFeedbackSeverity::OK);
        if ($result['mailError'] !== null) {
            $this->flash(sprintf($this->label('error.mail'), $result['mailError']), ContextualFeedbackSeverity::WARNING);
        } elseif ($notify) {
            $this->flash(sprintf($this->label('mailSent'), (string)$order['email']), ContextualFeedbackSeverity::INFO);
        }
        $this->user()->writelog(
            \TYPO3\CMS\Core\SysLog\Type::DB,
            \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
            \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
            null,
            'Order {number}: shipment {shipment}',
            ['number' => $order['order_number'], 'shipment' => $result['shipment']['number']],
            OrderRepository::TABLE,
            $uid,
            null,
            $id,
        );
        return new RedirectResponse($back);
    }

    /** @return array<string, string> */
    private function carriersOf(array $order): array
    {
        try {
            return \WapplerSystems\Commerce\Shipping\ShipmentService::carriers($this->siteFinder->getSiteByIdentifier((string)$order['site']));
        } catch (\Throwable) {
            return [];
        }
    }

    private function trackingUrl(array $order, string $carrier, string $number): string
    {
        try {
            return \WapplerSystems\Commerce\Shipping\ShipmentService::trackingUrl($this->siteFinder->getSiteByIdentifier((string)$order['site']), $carrier, $number);
        } catch (\Throwable) {
            return '';
        }
    }

    /** @param array<string, mixed> $memo */
    private function flashOnlineRefund(array $memo): void
    {
        match ((string)($memo['refund_status'] ?? '')) {
            'refunded' => $this->flash(sprintf($this->label('refund.online.refunded'), $memo['refund_reference']), ContextualFeedbackSeverity::OK),
            'pending' => $this->flash(sprintf($this->label('refund.online.pending'), $memo['refund_reference']), ContextualFeedbackSeverity::WARNING),
            default => null,
        };
    }

    /** Return request: approve, reject or complete (credit memo over the returned pieces). */
    private function returnStep(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $uid = (int)($params['order'] ?? 0);
        $back = $this->url(['id' => $id, 'action' => 'show', 'order' => $uid]);
        $order = $this->orders->findByUid($uid);
        $return = $this->returnRepository->findByUid((int)($params['return'] ?? 0));
        if ($request->getMethod() !== 'POST' || $order === null || (int)$order['pid'] !== $id || $return === null || (int)$return['order_uid'] !== $uid) {
            return new RedirectResponse($back);
        }
        if (!$this->workflow->canChange($order, $this->user())) {
            $this->flash($this->label('error.no_access'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $userUid = (int)($this->user()->user['uid'] ?? 0);
        $notify = (bool)($params['notify'] ?? false);
        $step = (string)($params['step'] ?? '');
        try {
            $result = match ($step) {
                'approve' => $this->returnService->approve((int)$return['uid'], (string)($params['answer'] ?? ''), $userUid, $notify),
                'reject' => $this->returnService->reject((int)$return['uid'], (string)($params['answer'] ?? ''), $userUid, $notify),
                'complete' => $this->returnService->complete((int)$return['uid'], (bool)($params['restock'] ?? false), (string)($params['shipping'] ?? '0'), $userUid, $notify, (bool)($params['online'] ?? false)),
                default => throw new \WapplerSystems\Commerce\Returns\Exception\ReturnException('changed_meanwhile'),
            };
        } catch (\WapplerSystems\Commerce\Returns\Exception\ReturnException $e) {
            $key = str_starts_with($e->reason, 'refund.') ? 'refund.error.' . substr($e->reason, 7) : 'return.error.' . $e->reason;
            $this->flash(vsprintf($this->label($key), $e->arguments), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $message = $step === 'complete'
            ? sprintf($this->label('return.completed'), $return['number'], $result['memo']['number'])
            : sprintf($this->label('return.changed'), $return['number'], $this->label('return.status.' . $result['return']['status']));
        $this->flash($message, ContextualFeedbackSeverity::OK);
        if ($step === 'complete') {
            $this->flashOnlineRefund($result['memo']);
        }
        if ($result['mailError'] !== null) {
            $this->flash(sprintf($this->label('error.mail'), $result['mailError']), ContextualFeedbackSeverity::WARNING);
        } elseif ($notify) {
            $this->flash(sprintf($this->label('mailSent'), (string)$order['email']), ContextualFeedbackSeverity::INFO);
        }
        $this->user()->writelog(
            \TYPO3\CMS\Core\SysLog\Type::DB,
            \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
            \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
            null,
            'Order {number}: return {return} {step}',
            ['number' => $order['order_number'], 'return' => $return['number'], 'step' => $step],
            OrderRepository::TABLE,
            $uid,
            null,
            $id,
        );
        return new RedirectResponse($back);
    }

    /** The confirmation mail once more to the customer. */
    private function resendConfirmation(ServerRequestInterface $request, int $id, int $uid): ResponseInterface
    {
        $back = $this->url(['id' => $id, 'action' => 'show', 'order' => $uid]);
        $order = $this->orders->findByUid($uid);
        if ($request->getMethod() !== 'POST' || $order === null || (int)$order['pid'] !== $id) {
            return new RedirectResponse($back);
        }
        if (!$this->workflow->canChange($order, $this->user())) {
            $this->flash($this->label('error.no_access'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        try {
            $site = $this->siteFinder->getSiteByIdentifier((string)$order['site']);
            $this->mailer->resendConfirmation($order, $this->orders->findItems($uid), CheckoutSettings::fromSite($site), $site);
            $this->flash(sprintf($this->label('mailSent'), (string)$order['email']), ContextualFeedbackSeverity::OK);
        } catch (\Throwable $e) {
            $this->flash(sprintf($this->label('error.mail'), $e->getMessage()), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($back);
        }
        $this->user()->writelog(
            \TYPO3\CMS\Core\SysLog\Type::DB,
            \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
            \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
            null,
            'Order {number}: confirmation sent again to {email}',
            ['number' => $order['order_number'], 'email' => $order['email']],
            OrderRepository::TABLE,
            $uid,
            null,
            $id,
        );
        return new RedirectResponse($back);
    }

    /**
     * The orders of the current filter as CSV (all pages), one row per order or per item. POST from the filter form.
     * Personal data: only for users who may read the table, logged in sys_log.
     */
    private function export(ServerRequestInterface $request, int $id, array $params): ResponseInterface
    {
        $filter = $this->filter($params);
        if ($request->getMethod() !== 'POST') {
            return new RedirectResponse($this->url(['id' => $id]));
        }
        $rows = $this->listQuery($id, $filter)
            ->select('*')
            ->orderBy('crdate', 'ASC')->addOrderBy('uid', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();
        $withItems = ($params['action'] ?? '') === 'exportItems';
        $csv = $withItems ? $this->exporter->items($rows, fn(int $uid) => $this->orders->findItems($uid)) : $this->exporter->orders($rows);
        $this->user()->writelog(
            \TYPO3\CMS\Core\SysLog\Type::DB,
            \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
            \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
            null,
            'Orders exported as CSV ({count} orders, {kind})',
            ['count' => count($rows), 'kind' => $withItems ? 'items' : 'orders'],
            OrderRepository::TABLE,
            0,
            null,
            $id,
        );
        $name = sprintf('%s-%d-%s.csv', $withItems ? 'order-items' : 'orders', $id, date('Ymd-His'));
        return (new Response())
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withBody((new StreamFactory())->createStream($csv));
    }

    /** @param array{status: string, payment: string, search: string} $filter */
    private function listQuery(int $id, array $filter): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable(OrderRepository::TABLE);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $qb->from(OrderRepository::TABLE)->where($qb->expr()->eq('pid', $qb->createNamedParameter($id, Connection::PARAM_INT)));
        if ($filter['status'] !== '') {
            $qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($filter['status'])));
        }
        if ($filter['payment'] !== '') {
            $qb->andWhere($qb->expr()->eq('payment_status', $qb->createNamedParameter($filter['payment'])));
        }
        if ($filter['search'] !== '') {
            $like = '%' . $qb->escapeLikeWildcards($filter['search']) . '%';
            $qb->andWhere($qb->expr()->or(
                ...array_map(
                    static fn(string $field) => $qb->expr()->like($field, $qb->createNamedParameter($like)),
                    ['order_number', 'email', 'billing_last_name', 'billing_first_name', 'billing_company', 'billing_city']
                )
            ));
        }
        if ($filter['returns'] === '1') {
            $qb->andWhere('EXISTS (SELECT 1 FROM ' . \WapplerSystems\Commerce\Returns\ReturnRepository::TABLE . ' r WHERE r.order_uid = ' . $qb->quoteIdentifier(OrderRepository::TABLE . '.uid') . " AND r.status IN ('requested', 'approved'))");
        }
        return $qb;
    }

    private function url(array $parameters): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute(self::ROUTE, $parameters);
    }

    private function flash(string $message, ContextualFeedbackSeverity $severity): void
    {
        $this->flashMessageService->getMessageQueueByIdentifier()->enqueue(
            new FlashMessage($message, '', $severity, true)
        );
    }

    private function label(string $key): string
    {
        return $this->languageService()->sL(self::LL . $key) ?: $key;
    }

    private function iconFactory(): \TYPO3\CMS\Core\Imaging\IconFactory
    {
        return \TYPO3\CMS\Core\Utility\GeneralUtility::makeInstance(\TYPO3\CMS\Core\Imaging\IconFactory::class);
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    private function languageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
