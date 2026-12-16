<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Backend\Form\Element;

use TYPO3\CMS\Backend\Form\Element\AbstractFormElement;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Localization\LanguageService;
use WapplerSystems\Commerce\Product\ProductRowRepository;
use WapplerSystems\Commerce\Product\VariantMatrix;

/**
 * Tab "Variants" of a configurable product (renderType "wscommerceVariantList", virtual field without a column): its
 * variants with axis values, price, stock and status, links to each variant, to the variant matrix of the product
 * module (editing several at once) and to a new variant with the product's set. Read only: one way to save.
 */
final class VariantListElement extends AbstractFormElement
{
    private const LL = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product.variantList.';
    private const TABLE = ProductRowRepository::TABLE;

    public function __construct(
        private readonly VariantMatrix $matrix,
        private readonly UriBuilder $uriBuilder,
    ) {}

    public function render(): array
    {
        $result = $this->initializeResultArray();
        $row = $this->data['databaseRow'];
        $uid = (int)($this->data['vanillaUid'] ?? 0);
        if (($this->data['command'] ?? '') !== 'edit' || $uid <= 0) {
            $result['html'] = $this->wrapWithFieldsetAndLegend('<div class="callout callout-info"><div class="callout-body">' . $this->h('saveFirst') . '</div></div>');
            return $result;
        }
        $set = is_array($row['attribute_set'] ?? null) ? (int)($row['attribute_set'][0] ?? 0) : (int)($row['attribute_set'] ?? 0);
        $pid = (int)($this->data['effectivePid'] ?? $row['pid'] ?? 0);
        $returnUrl = (string)($GLOBALS['TYPO3_REQUEST']?->getAttribute('normalizedParams')?->getRequestUri() ?? '');
        $matrix = $this->matrix->build(['uid' => $uid, 'attribute_set' => $set]);

        $html = '<div class="d-flex flex-wrap gap-2 mb-3">';
        $html .= sprintf('<a class="btn btn-default" href="%s">%s</a>', htmlspecialchars($this->url('commerce_products', ['id' => $pid, 'action' => 'variants', 'product' => $uid, 'returnUrl' => $returnUrl])), $this->h('matrix'));
        $html .= sprintf('<a class="btn btn-default" href="%s">%s</a>', htmlspecialchars($this->url('record_edit', [
            'edit' => [self::TABLE => [$pid => 'new']],
            'defVals' => [self::TABLE => ['product_type' => 'simple', 'parent' => $uid, 'attribute_set' => $set, 'visibility' => 1]],
            'returnUrl' => $returnUrl,
        ])), $this->h('new'));
        $html .= '</div>';
        if ($matrix['variants'] === []) {
            $html .= '<p class="text-body-secondary">' . $this->h('none') . '</p>';
        } else {
            $html .= '<div class="table-fit"><table class="table table-striped table-hover align-middle mb-0"><thead><tr>';
            foreach ($matrix['axes'] as $axis) {
                $html .= '<th scope="col">' . htmlspecialchars($axis) . '</th>';
            }
            $html .= '<th scope="col">' . $this->h('sku') . '</th><th scope="col" class="text-end">' . $this->h('price') . '</th><th scope="col" class="text-end">' . $this->h('stock') . '</th><th scope="col">' . $this->h('status') . '</th></tr></thead><tbody>';
            foreach ($matrix['variants'] as $variant) {
                $html .= '<tr>';
                foreach ($variant['options'] as $option) {
                    $html .= '<td>' . htmlspecialchars($option) . '</td>';
                }
                $edit = $this->url('record_edit', ['edit' => [self::TABLE => [$variant['uid'] => 'edit']], 'returnUrl' => $returnUrl]);
                $price = htmlspecialchars($variant['price']) . ($variant['specialPrice'] !== '' ? '<br><small class="text-body-secondary">' . $this->h('special') . ' ' . htmlspecialchars($variant['specialPrice']) . '</small>' : '');
                $stock = $variant['stock'] > 0 ? (string)$variant['stock'] : '<span class="badge badge-danger">' . $variant['stock'] . '</span>';
                $status = $variant['hidden'] ? '<span class="badge badge-warning">' . $this->h('hidden') . '</span>' : $this->h('active');
                $html .= sprintf('<td><a href="%s"><code>%s</code></a></td><td class="text-end">%s</td><td class="text-end">%s</td><td>%s</td></tr>', htmlspecialchars($edit), htmlspecialchars($variant['sku']), $price, $stock, $status);
            }
            $html .= '</tbody></table></div>';
        }
        $result['html'] = $this->wrapWithFieldsetAndLegend($html);
        return $result;
    }

    private function url(string $route, array $parameters): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute($route, $parameters);
    }

    private function h(string $key): string
    {
        return htmlspecialchars($this->languageService()->sL(self::LL . $key) ?: $key);
    }

    private function languageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
