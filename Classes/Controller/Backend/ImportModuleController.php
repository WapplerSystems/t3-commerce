<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use WapplerSystems\Commerce\ImportExport\ProductExporter;
use WapplerSystems\Commerce\ImportExport\ProductImporter;

/**
 * Backend module "Shop > Import/Export" (Magento: System > Data Transfer): products of the folder chosen in the page
 * tree as CSV – download, or upload with "check only" (default) or import / delete. Writes go through the DataHandler
 * as the current user, so page and table permissions apply; the module itself needs show access to the folder and
 * modify access to the product table.
 */
#[AsController]
final class ImportModuleController
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:';
    private const PRODUCT = 'tx_wscommerce_domain_model_product';
    private const MAX_BYTES = 50 * 1024 * 1024;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ProductImporter $importer,
        private readonly ProductExporter $exporter,
        private readonly UriBuilder $uriBuilder,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $params = array_merge($request->getQueryParams(), (array)($request->getParsedBody() ?? []));
        $id = (int)($params['id'] ?? 0);
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($GLOBALS['LANG']->sL(self::LL . 'mlang_import.title'));
        $page = $id > 0 ? BackendUtility::readPageAccess($id, $this->user()->getPagePermsClause(Permission::PAGE_SHOW)) : false;
        if ($page !== false && $page !== []) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($page);
        }
        if ($page === false || $page === [] || !$this->user()->check('tables_modify', self::PRODUCT)) {
            $view->assign('noAccess', $id > 0);
            return $view->renderResponse('Backend/Import/Index');
        }
        $action = $request->getMethod() === 'POST' ? (string)($params['action'] ?? '') : '';
        if ($action === 'export') {
            return $this->export($id, (string)($params['delimiter'] ?? ';'));
        }
        $result = null;
        $error = '';
        if ($action === 'import') {
            $file = $request->getUploadedFiles()['file'] ?? null;
            $behavior = ($params['behavior'] ?? '') === 'delete' ? 'delete' : 'update';
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK || $file->getSize() === 0) {
                $error = 'import.error.noFile';
            } elseif ($file->getSize() > self::MAX_BYTES) {
                $error = 'import.error.tooLarge';
            } else {
                $temp = GeneralUtility::tempnam('wsc_import_', '.csv');
                try {
                    // copy the stream (moveTo() only handles PHP uploads, not files handed in by code)
                    $source = $file->getStream();
                    $source->rewind();
                    $target = fopen($temp, 'wb');
                    while (!$source->eof()) {
                        fwrite($target, $source->read(1048576));
                    }
                    fclose($target);
                    $result = $this->importer->import($temp, $id, (bool)($params['dryRun'] ?? false), $behavior);
                } finally {
                    GeneralUtility::unlink_tempfile($temp);
                }
                $this->user()->writelog(
                    \TYPO3\CMS\Core\SysLog\Type::DB,
                    \TYPO3\CMS\Core\SysLog\Action\Database::UPDATE,
                    \TYPO3\CMS\Core\SysLog\Error::MESSAGE,
                    null,
                    'Product import {file} ({behavior}{dry}): {created} created, {updated} updated, {deleted} deleted, {errors} problems',
                    ['file' => mb_substr($file->getClientFilename() ?? '', 0, 100), 'behavior' => $behavior, 'dry' => $result->dryRun ? ', check only' : '', 'created' => $result->created, 'updated' => $result->updated, 'deleted' => $result->deleted, 'errors' => count($result->messages())],
                    self::PRODUCT,
                    0,
                    null,
                    $id,
                );
            }
            $view->assignMultiple(['behavior' => $behavior, 'dryRun' => (bool)($params['dryRun'] ?? false), 'fileName' => $file instanceof UploadedFileInterface ? $file->getClientFilename() : '']);
        }
        $view->assignMultiple([
            'id' => $id,
            'formUrl' => (string)$this->uriBuilder->buildUriFromRoute('commerce_import', ['id' => $id]),
            'result' => $result,
            'messages' => $result?->messages() ?? [],
            'error' => $error,
            'products' => $this->countProducts($id),
            'maxMegabytes' => self::MAX_BYTES / 1024 / 1024,
        ]);
        return $view->renderResponse('Backend/Import/Show');
    }

    private function export(int $id, string $delimiter): ResponseInterface
    {
        $stream = fopen('php://temp', 'w+');
        $this->exporter->export($id, $stream, $delimiter === ',' ? ',' : ';');
        rewind($stream);
        return (new Response())
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="products-' . $id . '-' . date('Y-m-d') . '.csv"')
            ->withBody(new Stream($stream));
    }

    private function countProducts(int $id): int
    {
        $qb = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class)->getQueryBuilderForTable(self::PRODUCT);
        return (int)$qb->count('uid')->from(self::PRODUCT)->where(
            $qb->expr()->eq('pid', $qb->createNamedParameter($id, \TYPO3\CMS\Core\Database\Connection::PARAM_INT)),
            $qb->expr()->eq('sys_language_uid', 0),
        )->executeQuery()->fetchOne();
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
