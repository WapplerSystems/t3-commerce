<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use WapplerSystems\Commerce\Attribute\AttributeSetEditor;
use WapplerSystems\Commerce\Attribute\AttributeSetRepository;

/**
 * Backend module "Shop > Attribute sets" (Magento's attribute set editor) for the folder chosen in the page tree:
 * list with usage, new set (optionally based on another), delete when unused, and the editor – groups with their
 * attributes in order, the attributes not in the set beside them; drag and drop or keyboard. Writes through the
 * DataHandler (AttributeSetEditor), so table and page permissions apply.
 */
#[AsController]
final class AttributeSetModuleController
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_mod.xlf:';
    private const ROUTE = 'commerce_attributesets';

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly AttributeSetEditor $editor,
        private readonly UriBuilder $uriBuilder,
        private readonly FlashMessageService $flashMessageService,
        private readonly PageRenderer $pageRenderer,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $body = (array)($request->getParsedBody() ?? []);
        $id = (int)($query['id'] ?? $body['id'] ?? 0);
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($this->label('mlang_attributesets.title'));
        $page = $id > 0 ? BackendUtility::readPageAccess($id, $this->user()->getPagePermsClause(Permission::PAGE_SHOW)) : false;
        if ($page !== false && $page !== []) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($page);
        }
        if ($page === false || $page === [] || !$this->user()->check('tables_select', AttributeSetRepository::SET_TABLE)) {
            $view->assign('noAccess', $id > 0);
            return $view->renderResponse('Backend/AttributeSet/Index');
        }
        $canEdit = $this->user()->check('tables_modify', AttributeSetRepository::SET_TABLE)
            && $this->user()->check('tables_modify', AttributeSetRepository::GROUP_TABLE)
            && $this->user()->doesUserHaveAccess($page, Permission::CONTENT_EDIT);

        if ($request->getMethod() === 'POST' && $canEdit) {
            return $this->write($id, $body);
        }

        $this->pageRenderer->loadJavaScriptModule('@wapplersystems/commerce/attribute-set-editor.js');
        $this->pageRenderer->addCssFile('EXT:ws_commerce/Resources/Public/Css/attribute-set-editor.css');
        $set = (int)($query['set'] ?? 0);
        if ($set > 0) {
            $data = $this->editor->load($set);
            if ($data === null || $data['pid'] !== $id) {
                $this->flash($this->label('attributesets.error.not_found'), ContextualFeedbackSeverity::ERROR);
                return new RedirectResponse($this->url(['id' => $id]));
            }
            $view->assignMultiple([
                'id' => $id,
                'set' => $data,
                'canEdit' => $canEdit,
                'formUrl' => $this->url(['id' => $id]),
                'backUrl' => $this->url(['id' => $id]),
            ]);
            return $view->renderResponse('Backend/AttributeSet/Edit');
        }

        $view->assignMultiple([
            'id' => $id,
            'sets' => array_map(fn(array $s) => $s + ['editUrl' => $this->url(['id' => $id, 'set' => $s['uid']])], $this->editor->overview($id)),
            'canEdit' => $canEdit,
            'formUrl' => $this->url(['id' => $id]),
        ]);
        return $view->renderResponse('Backend/AttributeSet/List');
    }

    private function write(int $id, array $body): ResponseInterface
    {
        $action = (string)($body['action'] ?? '');
        $set = (int)($body['set'] ?? 0);
        if ($set > 0 && ($this->editor->load($set)['pid'] ?? -1) !== $id) {
            $this->flash($this->label('attributesets.error.not_found'), ContextualFeedbackSeverity::ERROR);
            return new RedirectResponse($this->url(['id' => $id]));
        }
        switch ($action) {
            case 'create':
                $result = $this->editor->create($id, (string)($body['title'] ?? ''), (int)($body['basedOn'] ?? 0), $this->label('attributesets.defaultGroup'));
                if ($result['uid'] > 0) {
                    $this->flash($this->label('attributesets.created'), ContextualFeedbackSeverity::OK);
                    return new RedirectResponse($this->url(['id' => $id, 'set' => $result['uid']]));
                }
                $this->errors($result['errors']);
                return new RedirectResponse($this->url(['id' => $id]));
            case 'save':
                $structure = json_decode((string)($body['structure'] ?? ''), true);
                if (!is_array($structure)) {
                    $this->flash($this->label('attributesets.error.structure'), ContextualFeedbackSeverity::ERROR);
                    return new RedirectResponse($this->url(['id' => $id, 'set' => $set]));
                }
                $groups = [];
                foreach ($structure as $group) {
                    if (is_array($group)) {
                        $groups[] = [
                            'uid' => (int)($group['uid'] ?? 0),
                            'title' => (string)($group['title'] ?? ''),
                            'attributes' => array_map('intval', (array)($group['attributes'] ?? [])),
                        ];
                    }
                }
                $errors = $this->editor->save($set, (string)($body['title'] ?? ''), $groups);
                $errors === [] ? $this->flash($this->label('attributesets.saved'), ContextualFeedbackSeverity::OK) : $this->errors($errors);
                return new RedirectResponse($this->url(['id' => $id, 'set' => $set]));
            case 'delete':
                $errors = $this->editor->delete($set);
                if ($errors === ['in_use']) {
                    $this->flash($this->label('attributesets.error.in_use'), ContextualFeedbackSeverity::ERROR);
                } elseif ($errors !== []) {
                    $this->errors($errors);
                } else {
                    $this->flash($this->label('attributesets.deleted'), ContextualFeedbackSeverity::OK);
                }
                return new RedirectResponse($this->url(['id' => $id]));
        }
        return new RedirectResponse($this->url(['id' => $id]));
    }

    /** @param list<string> $errors */
    private function errors(array $errors): void
    {
        foreach ($errors ?: [$this->label('attributesets.error.unknown')] as $error) {
            $this->flash($error, ContextualFeedbackSeverity::ERROR);
        }
    }

    private function url(array $parameters): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute(self::ROUTE, $parameters);
    }

    private function flash(string $message, ContextualFeedbackSeverity $severity): void
    {
        $this->flashMessageService->getMessageQueueByIdentifier()->enqueue(new FlashMessage($message, '', $severity, true));
    }

    private function label(string $key): string
    {
        return $GLOBALS['LANG']->sL(self::LL . $key) ?: $key;
    }

    private function user(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
