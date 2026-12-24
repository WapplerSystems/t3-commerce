<?php

$ll = 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:product';

// Tabs by task (Magento's product form): what the product is, what it costs, stock and shipping, then the attribute
// tabs of its set (inserted before "Images" by Backend\Form\ProductAttributeFields), images, type-specific parts,
// options, links, SEO, availability. Each type shows only what applies to it.
$general = '--div--;core.form.tabs:general, --palette--;;identity, short_description, description, categories';
$prices = '--div--;' . $ll . '.tab.prices, --palette--;;prices, --palette--;;special, tier_prices, site_prices';
$inventory = '--div--;' . $ll . '.tab.inventory, --palette--;;stock, --palette--;;quantities, stock_items';
$variants = '--div--;' . $ll . '.tab.variants, variants';
$media = '--div--;' . $ll . '.tab.media, images';
$options = '--div--;' . $ll . '.tab.custom_options, custom_options';
$links = '--div--;' . $ll . '.tab.links, links_related, links_upsell, links_crosssell';
$rest = '--div--;' . $ll . '.tab.seo, meta_title, meta_description, --palette--;;rating, reviews, '
    . '--div--;' . $ll . '.tab.availability, --palette--;;status, --palette--;;schedule, sites, --palette--;;language';

return [
    'ctrl' => [
        'title' => $ll,
        'label' => 'title',
        'label_alt' => 'sku',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'type' => 'product_type',
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'translationSource' => 'l10n_source',
        'enablecolumns' => ['disabled' => 'hidden', 'starttime' => 'starttime', 'endtime' => 'endtime'],
        'typeicon_classes' => ['default' => 'mimetypes-x-content-text'],
    ],
    'columns' => [
        'product_type' => [
            'label' => $ll . '.product_type',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.product_type.simple', 'value' => 'simple'],
                    ['label' => $ll . '.product_type.configurable', 'value' => 'configurable'],
                    ['label' => $ll . '.product_type.virtual', 'value' => 'virtual'],
                    ['label' => $ll . '.product_type.downloadable', 'value' => 'downloadable'],
                    ['label' => $ll . '.product_type.grouped', 'value' => 'grouped'],
                    ['label' => $ll . '.product_type.bundle', 'value' => 'bundle'],
                ],
                // types of other extensions (ProductTypeRegistry)
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\ProductTypeItems::class . '->addItems',
                'default' => 'simple',
            ],
        ],
        'sites' => [
            'label' => 'LLL:EXT:ws_commerce/Resources/Private/Language/locallang_db.xlf:sites',
            'description' => $ll . '.sites.description',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:parent:REQ:false',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectCheckBox',
                'itemsProcFunc' => \WapplerSystems\Commerce\Tca\SiteItems::class . '->addItems',
            ],
        ],
        'title' => [
            'label' => $ll . '.title',
            'config' => ['type' => 'input', 'size' => 50, 'max' => 255, 'required' => true],
        ],
        'visibility' => [
            'label' => $ll . '.visibility',
            'description' => $ll . '.visibility.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'default' => 4,
                'items' => [
                    ['label' => $ll . '.visibility.4', 'value' => 4],
                    ['label' => $ll . '.visibility.2', 'value' => 2],
                    ['label' => $ll . '.visibility.3', 'value' => 3],
                    ['label' => $ll . '.visibility.1', 'value' => 1],
                ],
            ],
        ],
        'msrp' => [
            'label' => $ll . '.msrp',
            'description' => $ll . '.msrp.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'range' => ['lower' => 0], 'searchable' => false],
        ],
        'short_description' => [
            'label' => $ll . '.short_description',
            'description' => $ll . '.short_description.description',
            'config' => ['type' => 'text', 'enableRichtext' => true, 'rows' => 4],
        ],
        'description' => [
            'label' => $ll . '.description',
            'config' => ['type' => 'text', 'enableRichtext' => true, 'rows' => 12],
        ],
        'meta_title' => [
            'label' => $ll . '.meta_title',
            'description' => $ll . '.meta_title.description',
            'config' => ['type' => 'input', 'size' => 60, 'max' => 255, 'searchable' => false],
        ],
        'meta_description' => [
            'label' => $ll . '.meta_description',
            'description' => $ll . '.meta_description.description',
            'config' => ['type' => 'text', 'rows' => 3, 'max' => 300, 'searchable' => false],
        ],
        'slug' => [
            'label' => $ll . '.slug',
            'config' => [
                'type' => 'slug',
                'generatorOptions' => ['fields' => ['title'], 'replacements' => ['/' => '-']],
                'fallbackCharacter' => '-',
                'eval' => 'uniqueInSite',
            ],
        ],
        'sku' => [
            'label' => $ll . '.sku',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 64, 'required' => true],
        ],
        'price' => [
            'label' => $ll . '.price',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal'],
        ],
        'special_price' => [
            'label' => $ll . '.special_price',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'nullable' => true, 'default' => null],
        ],
        'special_from' => [
            'label' => $ll . '.special_from',
            'description' => $ll . '.special_period.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'datetime'],
        ],
        'special_to' => [
            'label' => $ll . '.special_to',
            'description' => $ll . '.special_period.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'datetime'],
        ],
        'tax_class' => [
            'label' => $ll . '.tax_class',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => \WapplerSystems\Commerce\Tax\TaxClass::tcaItems(),
                'default' => 'standard',
            ],
        ],
        'stock' => [
            'label' => $ll . '.stock',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number'],
        ],
        'min_sale_qty' => [
            'label' => $ll . '.min_sale_qty',
            'description' => $ll . '.sale_qty.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'max_sale_qty' => [
            'label' => $ll . '.max_sale_qty',
            'description' => $ll . '.sale_qty.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'qty_increments' => [
            'label' => $ll . '.qty_increments',
            'description' => $ll . '.qty_increments.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'range' => ['lower' => 0]],
        ],
        'manage_stock' => [
            'label' => $ll . '.manage_stock',
            'description' => $ll . '.manage_stock.description',
            'l10n_mode' => 'exclude',
            'onChange' => 'reload',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle', 'default' => 1],
        ],
        'backorders' => [
            'displayCond' => 'FIELD:manage_stock:REQ:true',
            'label' => $ll . '.backorders',
            'description' => $ll . '.backorders.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'attribute_set' => [
            'label' => $ll . '.attribute_set',
            'l10n_mode' => 'exclude',
            // the attribute tabs depend on the set
            'onChange' => 'reload',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'tx_wscommerce_domain_model_attributeset',
                'items' => [['label' => '', 'value' => 0]],
            ],
        ],
        // virtual (no column): overview of the variants with links to the matrix (Backend\Form\Element\VariantListElement)
        'variants' => [
            'label' => $ll . '.variants',
            'config' => ['type' => 'user', 'renderType' => 'wscommerceVariantList'],
        ],
        'parent' => [
            'label' => $ll . '.parent',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'group',
                'allowed' => 'tx_wscommerce_domain_model_product',
                'size' => 1,
                'maxitems' => 1,
                'relationship' => 'manyToOne',
            ],
        ],
        'request_only' => [
            'label' => $ll . '.request_only',
            'description' => $ll . '.request_only.description',
            'l10n_mode' => 'exclude',
            'displayCond' => 'FIELD:parent:REQ:false',
            'config' => ['type' => 'check', 'renderType' => 'checkboxToggle'],
        ],
        'length' => [
            'label' => $ll . '.length',
            'description' => $ll . '.dimensions.description',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'width' => [
            'label' => $ll . '.width',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'height' => [
            'label' => $ll . '.height',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'range' => ['lower' => 0]],
        ],
        'weight' => [
            'label' => $ll . '.weight',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal'],
        ],
        'price_type' => [
            'label' => $ll . '.price_type',
            'description' => $ll . '.price_type.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => $ll . '.price_type.dynamic', 'value' => 'dynamic'],
                    ['label' => $ll . '.price_type.fixed', 'value' => 'fixed'],
                ],
                'default' => 'dynamic',
            ],
        ],
        'links_related' => [
            'label' => $ll . '.links_related',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_productlink',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'foreign_match_fields' => ['link_type' => 'related'],
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        'links_upsell' => [
            'label' => $ll . '.links_upsell',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_productlink',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'foreign_match_fields' => ['link_type' => 'upsell'],
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        'links_crosssell' => [
            'label' => $ll . '.links_crosssell',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_productlink',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'foreign_match_fields' => ['link_type' => 'crosssell'],
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        'links_grouped' => [
            'label' => $ll . '.links_grouped',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_productlink',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'foreign_match_fields' => ['link_type' => 'grouped'],
                'overrideChildTca' => ['types' => ['0' => ['showitem' => 'linked_product, default_qty']]],
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        'bundle_options' => [
            'label' => $ll . '.bundle_options',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_bundleoption',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        'downloadable_links' => [
            'label' => $ll . '.downloadable_links',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_downloadablelink',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        'custom_options' => [
            'label' => $ll . '.custom_options',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_customoption',
                'foreign_field' => 'product',
                'foreign_sortby' => 'sorting',
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        // quantity per stock (warehouse) of the stores; the "stock" field is the default stock
        'stock_items' => [
            'label' => $ll . '.stock_items',
            'description' => $ll . '.stock_items.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_stockitem',
                'foreign_field' => 'product',
                'foreign_default_sortby' => 'stock',
                'appearance' => ['collapseAll' => false, 'newRecordLinkTitle' => $ll . '.stock_items.new'],
            ],
        ],
        // prices per store (site), Magento price scope "website"; one per site – of two, the older one counts
        // (foreign_unique needs a foreign_table, sites are no records)
        'site_prices' => [
            'label' => $ll . '.site_prices',
            'description' => $ll . '.site_prices.description',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_siteprice',
                'foreign_field' => 'product',
                'foreign_default_sortby' => 'site',
                'appearance' => ['collapseAll' => false, 'newRecordLinkTitle' => $ll . '.site_prices.new'],
            ],
        ],
        'tier_prices' => [
            'label' => $ll . '.tier_prices',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_tierprice',
                'foreign_field' => 'product',
                'foreign_default_sortby' => 'customer_group, min_qty',
                'appearance' => ['useSortable' => true, 'collapseAll' => true],
            ],
        ],
        // product reviews (moderation: "approved" switch), average and count kept by ReviewRepository::recalculate()
        'reviews' => [
            'label' => $ll . '.reviews',
            'l10n_mode' => 'exclude',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_wscommerce_domain_model_review',
                'foreign_field' => 'product',
                'foreign_default_sortby' => 'crdate DESC',
                'appearance' => ['collapseAll' => true, 'enabledControls' => ['hide' => true, 'delete' => true, 'info' => true, 'new' => false, 'sort' => false, 'dragdrop' => false]],
                'overrideChildTca' => ['columns' => ['product' => ['config' => ['type' => 'passthrough']]]],
            ],
        ],
        'rating_average' => [
            'label' => $ll . '.rating_average',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'format' => 'decimal', 'readOnly' => true],
        ],
        'rating_count' => [
            'label' => $ll . '.rating_count',
            'l10n_mode' => 'exclude',
            'config' => ['type' => 'number', 'readOnly' => true],
        ],
        'images' => [
            'label' => $ll . '.images',
            'config' => ['type' => 'file', 'allowed' => 'common-image-types'],
        ],
        'categories' => [
            'label' => $ll . '.categories',
            'config' => ['type' => 'category'],
        ],
    ],
    'types' => [
        // own price, stock and weight; may be a variant of a configurable product (parent)
        'simple' => ['showitem' => implode(', ', [$general, $prices, $inventory . ', --palette--;;dimensions, parent', $media, $options, $links, $rest])],
        // price, stock and SKU live on the variants: overview and matrix in the variants tab
        'configurable' => ['showitem' => implode(', ', [$general, $variants, $media, $options, $links, $rest])],
        // no shipping, no weight
        'virtual' => ['showitem' => implode(', ', [$general, $prices, $inventory, $media, $options, $links, $rest])],
        'downloadable' => ['showitem' => implode(', ', [$general, $prices, '--div--;' . $ll . '.tab.downloads, downloadable_links', $media, $links, $rest])],
        // container for independent products, each one becomes its own cart line
        'grouped' => ['showitem' => implode(', ', [$general, '--div--;' . $ll . '.tab.grouped, links_grouped', $media, $links, $rest])],
        'bundle' => ['showitem' => implode(', ', [$general, str_replace('--palette--;;prices', 'price_type, --palette--;;prices', $prices), '--div--;' . $ll . '.tab.bundle, bundle_options', $media, $options, $links, $rest])],
    ],
    'palettes' => [
        'identity' => ['showitem' => 'product_type, attribute_set, --linebreak--, title, sku, --linebreak--, slug'],
        'prices' => ['showitem' => 'price, msrp, tax_class, --linebreak--, request_only'],
        'special' => ['label' => $ll . '.palette.special', 'showitem' => 'special_price, special_from, special_to'],
        'stock' => ['showitem' => 'manage_stock, stock, backorders'],
        'quantities' => ['label' => $ll . '.palette.quantities', 'showitem' => 'min_sale_qty, max_sale_qty, qty_increments'],
        'dimensions' => ['label' => $ll . '.dimensions', 'showitem' => 'weight, length, width, height'],
        'rating' => ['showitem' => 'rating_average, rating_count'],
        'status' => ['showitem' => 'hidden, visibility'],
        'schedule' => ['label' => $ll . '.palette.schedule', 'showitem' => 'starttime, endtime'],
        'language' => ['showitem' => 'sys_language_uid, l10n_parent'],
    ],
];
