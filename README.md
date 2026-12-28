# ws_commerce — E-commerce for TYPO3 v14

**Status: alpha.** Catalog, pricing, cart, checkout, order processing, invoices, customer account, payment
providers and the Meilisearch product search are in place and covered by functional tests; the data model can still
change between versions.
Not for production use yet.

A shop extension for TYPO3 v14 with a catalog as flexible as Magento's: freely definable attributes grouped in
attribute sets, values stored in typed tables (EAV), product listing and faceted search via Meilisearch, all six
Magento product types, and a payment layer that is extended through a provider interface and PSR-14 events.

- Composer: `wapplersystems/commerce`
- Extension key: `ws_commerce`
- TYPO3 `^14.3`, PHP `^8.3`
- Demo shop: **https://t3-commerce.wappler.systems** – three languages, PayPal and Stripe in sandbox mode, reset to its
  initial state every hour (nothing is charged, orders and accounts are removed again). Built with T3Bootstrap.

## Hosting

A shop needs more than a TYPO3 instance: a database, the Meilisearch search engine for listing and search, and
regular updates of TYPO3, ws_commerce and the search engine. [betterH](https://betterh.de), the hosting service of
WapplerSystems, provides the instances a ws_commerce shop needs and keeps them up to date – you run the shop, not the
servers.

## Data model

**Products** keep their *static* attributes as real columns — SKU, price, special price, stock, weight,
attribute set, parent — because checkout, sorting and stock need them fast and typed.

**Attributes, options, attribute sets and groups** are regular TCA records, so translation, permissions,
history and the reference index work out of the box. An attribute defines its input type (text, textarea,
integer, decimal, yes/no, date, select, multiselect), a unit and flags: required, value per language,
filterable, searchable, sortable, comparable, variant axis. Groups become tabs when editing a product.

**The product form** is organised by task, each type showing only what applies: General (type, set, title, SKU,
URL, texts, categories), Prices (price, MSRP, tax class, price on request, special price with period, tier and store
prices), Stock and shipping (stock, backorders, quantity limits, stock per warehouse, weight and dimensions), for
configurable products Variants (overview with axis values, price and stock; links to the variant matrix and to a new
variant with parent and set filled in), then the attribute tabs of the set, Media, the type's own parts (bundle
options, downloads, grouped products), custom options, linked products, SEO and reviews, Availability (status,
visibility, period, stores, language). A group named like one of these tabs ("General" / "Allgemein", compared in the
editor's language and in English) puts its attributes into that tab instead of a second tab of the same name – as in
Magento, where the "General" group holds the base data.

**Products** are managed in the module **Shop > Products** (folder chosen in the page tree, Magento's
Catalog > Products): main products with image, SKU, type, attribute set, price (configurable: range of the variants),
stock and visibility; search by title or SKU – also the SKU of a variant –, filters for type, set, category, stock,
visibility and status, sorting by title, SKU, price, stock or date. The **variant matrix** of a configurable product
shows its variants as a grid of its two axes (rows × columns, one row per variant with more axes) with price and stock.
The module only shows – values are edited in the product form ("Edit", "New product" and every variant open it with
the tabs of the product's attribute set); there is no quick edit and no mass action.

**Attribute sets** are edited in the module **Shop > Attribute sets** (folder chosen in the page tree), like
Magento's attribute set editor: the list shows groups, attributes and the products using each set; a new set can be
based on an existing one (groups and attributes copied); a set in use cannot be deleted. The editor shows the groups
with their attributes in order and the unassigned attributes beside them – drag and drop, or without a mouse the
arrow buttons and "Move to"; groups are renamed, moved, added and removed (their attributes become unassigned).
Removing attributes that products of the set have values for asks first – the values stay stored and come back when
the attribute is added again. Everything is written through the DataHandler (`Attribute\AttributeSetEditor`).

**Editing values in the backend:** the product form shows every group of the product's attribute set as a tab
(after "General") with one field per attribute, typed after its input type – text, textarea, number, decimal, yes/no,
date, select, multiselect; units in the label, required attributes marked. Changing the attribute set reloads the
form; configurable products leave out their variant axes. In a translation record only translatable attributes
appear, each with "use the default-language value". Attributes with "Value per store" get one tab per store with
"use the general value" (Magento "Use Default Value"). The fields are virtual (`Backend\Form\ProductAttributeFields`,
a FormEngine data provider); `Hooks\ProductAttributeDataHandlerHook` saves them through `ProductValueService` –
access check, validation (an invalid value leaves that save untouched and shows a message), history, cache and
reindex. Values cannot be edited in a workspace.

**Attribute values** live in six fixed tables, one per backend type:

| Table | Value column |
|---|---|
| `tx_wscommerce_product_value_varchar` | `varchar(255)` |
| `tx_wscommerce_product_value_int` | `int` |
| `tx_wscommerce_product_value_decimal` | `decimal(20,6)` |
| `tx_wscommerce_product_value_text` | `mediumtext` |
| `tx_wscommerce_product_value_datetime` | `datetime` |
| `tx_wscommerce_product_value_option` | one row per chosen option (instead of comma-separated IDs) |

Each row is `(product, attribute, site, language, value)` with `UNIQUE (product, attribute, site, language)`;
language `0` is the fallback for all languages, site `''` the value for all stores (see "Multi-store").

### Why the schema is fixed

The TYPO3 database analyzer manages *every* table of the default connection. Anything created at runtime — a
table per attribute, a column per attribute, Magento-style flat tables — is proposed for removal
(`zzz_deleted_…`). So a new attribute is always a new **row**, never a new column or table; flat read models are
replaced by Meilisearch. There are no foreign keys; cleanup happens in code. The dev command
`wscommerce:schema:check` prints what the analyzer would change (and with `--apply=<filter>` applies only
matching ADD/CHANGE statements); after installing, it must report nothing for `wscommerce`.

## Product types

| Type | Behaviour |
|---|---|
| `simple` | Own price, stock, weight; may be a variant of a configurable product |
| `configurable` | Parent product; the customer picks values of the variant-axis attributes, the matching child is sold |
| `virtual` | Like simple, without shipping and weight |
| `downloadable` | Virtual plus files released after payment through a personal, expiring, counted token link |
| `grouped` | Collection of independent products with suggested quantities; each becomes its own cart line |
| `bundle` | Options (dropdown, radio, checkbox, multi; required/optional) with selections; price dynamic or fixed plus surcharges |

For all types: product links (related, up-sell, cross-sell — same table as grouped), custom options per product
(text, textarea, file, date, dropdown, radio, checkbox, multi; fixed or percentage surcharge, SKU suffix) and
tier / customer-group prices.

Each type will be a class registered by DI tag (`ws_commerce.product_type`) that defines shippability, stock
handling, backend field groups, price calculation, how it is added to the cart, its search document and what
happens after payment. New types (subscription, rental, voucher) plug in without touching the core.

## Frontend

Content elements (group "Commerce"): **Product list**, **Product detail**, **Cart** and **Mini cart**. Cart, account
and wishlist links for the page header of your own template: see [Header elements](#header-elements-in-your-own-template).

**Visibility** per product (Magento's values): catalog and search (default), catalog only, search only, or not
individually – no listing, no search result, no page; such products are still sold as parts of a bundle or grouped
product. Related / up-sell / cross-sell links leave them out.

1. Add the site set `wapplersystems/commerce` to the site. Site settings: currency (`commerce.currency`),
   detail page (`commerce.detailPid`), cart page (`commerce.cartPid` – without it there is no "Add to cart"),
   products per page (`commerce.itemsPerPage`).
2. Import the routes in `config/sites/<site>/config.yaml` for URLs like `/shop/product/<slug>` and `/shop/page-2`:
   ```yaml
   imports:
     - { resource: 'EXT:ws_commerce/Configuration/Routes/Default.yaml' }
   ```
3. Put a *Product detail* element on a page, a *Product list* element on another. In the list element choose the
   folders with the products ("Record Storage Page"), optionally categories, sorting, products per page and a
   detail page (empty fields use the site settings). As a teaser (home page, "popular products") switch off
   *Page through the products*: the element shows the first products only and, with *Link "All products"*, a
   button to e.g. the product search.

The listing reads the database directly until the Meilisearch index exists: sorting by folder order, title or
date, no facets and no price sorting yet. Variants are not listed on their own; configurable products show a
"from" price, colour swatches and the variant count, grouped products the price of the cheapest part.
The detail page shows the attribute groups of the set, the variant table, grouped parts and related, up-sell and
cross-sell products. Prices depend on the customer's frontend groups (the page cache is kept per group
combination). Cache tags: the product table for listings, `tx_wscommerce_domain_model_product_<uid>` for detail
pages.

**Variant choice:** colour swatches on the detail page choose a variant in that colour (keeping the size if
possible), and the chosen variant's own picture replaces the main image. On phones a **buy bar** with title, price
and "Add to cart" appears at the bottom once the add-to-cart button has scrolled away (`commerce.detail.buyBar`).

Templates are framework independent (`.wsc-*` classes, CSS custom properties for colours; light and dark theme
via `data-theme`/`data-bs-theme="dark"`). Override them with `plugin.tx_wscommerce.view.*RootPaths`.

Demo: `vendor/bin/typo3 wscommerce:demo --pid=<page>` creates a sysfolder with a catalog covering every product
type plus a shop page, one listing page per category and a detail page; `--remove` deletes it all again.

### Header elements in your own template

Search box, mini cart, account link and wishlist link belong in the page header, where visitors look for them – at the right,
cart rightmost. ws_commerce brings them in three levels; pick the one that fits your template. All of them are the same
for every visitor and keep the page cacheable: count, subtotal and "Sign in" / "My account" are filled in by
`cart-sync.js` from the summary endpoint. Links come from the site settings (`commerce.cartPid`, `commerce.accountPid`,
`commerce.wishlist`, `commerce.searchPid` – the page with the content element "Product search"); an element whose
page is not set is left out. The search box suggests products and categories while typing when Meilisearch is on
(`commerce.search.enabled`), otherwise it is a plain search field.

**1. One line, styled** – TypoScript objects for any template:

```html
<f:cObject typoscriptObjectPath="lib.commerce.headerActions" />   <!-- account, wishlist, cart -->
<f:cObject typoscriptObjectPath="lib.commerce.miniCart" />        <!-- or each on its own: -->
<f:cObject typoscriptObjectPath="lib.commerce.account" />
<f:cObject typoscriptObjectPath="lib.commerce.wishlist" />
<f:cObject typoscriptObjectPath="lib.commerce.searchBox" />       <!-- search box with suggestions -->
<f:cObject typoscriptObjectPath="lib.commerce.currencySwitcher" /> <!-- display currency, e.g. in a topbar -->
```

Classes of your framework and icons only (texts stay for screen readers), e.g. inside a Bootstrap 5 navbar:

```typoscript
lib.commerce.headerActions.settings {
    class = navbar-nav flex-row
    itemClass = nav-link
    showLabels = 0
}
```

`lib.commerceMiniCart` (older name) still works.

**2. Fluid components** – your markup around ws_commerce's logic. The prefix `wsc` is registered globally, no `xmlns`
needed (the namespace is `http://typo3.org/ns/WapplerSystems/Commerce/Components`):

```html
<wsc:headerActions class="navbar-nav flex-row" itemClass="nav-link" showLabels="{false}" />

<wsc:miniCart class="btn btn-outline-primary" showLabel="{false}">
    <f:fragment name="icon"><i class="bi bi-bag" aria-hidden="true"></i></f:fragment>
</wsc:miniCart>
<wsc:account />
<wsc:wishlist />
```

| Component | Arguments | Slots |
|---|---|---|
| `wsc:headerActions` | `class` (group), `itemClass` (each link), `showLabels` | – |
| `wsc:miniCart` | `class`, `showLabel` | `icon`, `label` |
| `wsc:account` | `class`, `showLabel` | `icon` |
| `wsc:wishlist` | `class`, `showLabel` | `icon` |
| `wsc:searchBox` | `id` (unique per page), `class`, `placeholder` | `button` |
| `wsc:currencySwitcher` | `id`, `class`, `selectClass` (e.g. `form-select form-select-sm`), `showLabel` | – |

To change a component completely, add a template path with a higher key to the collection in your sitepackage's
`Configuration/Fluid/ComponentCollections.php` and copy the file (e.g. `MiniCart.fluid.html`) there:

```php
return [
    'WapplerSystems\\Commerce\\Components' => ['templatePaths' => [20 => 'EXT:my_sitepackage/Resources/Private/Components/Commerce']],
];
```

**3. Your own markup** – only the data attributes are needed; `{commerce:header()}` gives the URLs
(`summaryUrl`, `cartUrl`, `accountUrl`, `wishlistUrl`):

```html
<html xmlns:commerce="http://typo3.org/ns/WapplerSystems/Commerce/ViewHelpers" data-namespace-typo3-fluid="true">
<f:variable name="shop" value="{commerce:header()}" />
<f:asset.script identifier="ws-commerce-cart-sync" src="EXT:ws_commerce/Resources/Public/JavaScript/cart-sync.js" defer="1" />
<a href="{shop.cartUrl}" data-wsc-minicart data-wsc-summary-url="{shop.summaryUrl}">
    Cart <span class="badge" data-wsc-cart-count hidden></span>
</a>
<a href="{shop.accountUrl}" data-wsc-account data-wsc-summary-url="{shop.summaryUrl}"
   data-wsc-text-guest="Sign in" data-wsc-text-customer="My account"><span data-wsc-account-text>Sign in</span></a>
```

| Attribute | Filled with |
|---|---|
| `data-wsc-cart-count` (inside `data-wsc-minicart`) | number of items, `hidden` while 0 |
| `data-wsc-cart-text` | "Cart: 2 items, CHF 29.00" (`data-wsc-text-template`, `data-wsc-empty-text` on the link) |
| `data-wsc-account-text` (inside `data-wsc-account`) | `data-wsc-text-guest` or `data-wsc-text-customer` |
| `data-wsc-wishlist-count` (inside `data-wsc-wishlist`) | remembered products of the logged-in customer |

**Mini cart as drawer** (site setting `commerce.miniCart.drawer`): the mini cart opens a panel at the side with the
cart lines, subtotal, "View cart" and "Checkout"; "Add to cart" on the product page then stays on the page and opens
the drawer with the notices of that change ("added", "only 3 in stock"). The markup is a `<template>` in the
`MiniCart` component – override the component to change it; `minicart-drawer.js` only fills in lines and numbers.
Data: the summary endpoint with `&lines=1` (and `&notices=1`, which hands the notices over once).

**Styles:** `header.css` is small, prefixed `wsc-header-*` and written with `:where()` (zero specificity), so every
rule of your theme or framework wins. Colours are inherited from the header; set `--wsc-header-badge-bg`,
`--wsc-header-badge-text`, `--wsc-header-focus` and `--wsc-header-gap` on your header, or switch the file off with the
site setting `commerce.header.css` and style the classes yourself. If your theme puts its CSS into cascade layers,
write the overrides for these elements outside the layers – unlayered CSS wins over layered CSS.

### Breadcrumb and mega menu

Two data processors for the page template, both reading the relation between categories and pages from the plugins
you already placed: a page whose product list or product search is limited to exactly one category is that category's
page (`CategoryPages`; a plugin with several categories is the fallback). There is no extra "category page" field.

- **Product breadcrumb**: the detail page is usually hidden in menus, so the theme's breadcrumb shows nothing there.
  `ProductBreadcrumbProcessor` replaces the breadcrumb variable on detail pages with the rootline of the page of the
  product's most specific category plus the product (home › category › sub category › product), in the
  MenuProcessor item shape – the theme's breadcrumb partial renders it unchanged.
- **Mega menu**: `CategoryMenuProcessor` adds `item.commerce = {category, count, products: [{uid, title, link}]}` to the
  items of an existing page menu whose page lists a category. The template decides the layout (columns of sub
  categories with their first products, a teaser …). Products in backend order, links to `commerce.detailPid`.

```typoscript
# after the theme's menu and breadcrumb processors (T3Bootstrap: 2001 mainMenu, 2008 breadcrumb)
page.10.dataProcessing.2010 = WapplerSystems\Commerce\DataProcessing\ProductBreadcrumbProcessor
page.10.dataProcessing.2010.as = breadcrumb
page.10.dataProcessing.2011 = WapplerSystems\Commerce\DataProcessing\CategoryMenuProcessor
page.10.dataProcessing.2011 {
  menu = mainMenu
  products = 4
  levels = 2
}
```

Sub categories: assign products to the sub category **and** its main category (like Magento's anchor categories) –
the main category page keeps listing everything and its category facet offers the sub categories.

### Languages

Labels in English, German and French. German (`de`) is written for Germany (ß, "Mit freundlichen Grüßen");
`de_CH.*.xlf` carries only the Swiss spellings (Strasse, abschliessen, "Freundliche Grüsse") – a site language with
locale `de_CH` takes those and falls back to `de` for everything else.

### SEO

- The detail page gets the product title as page title and **schema.org Product** JSON-LD: SKU, images, description
  and brand (from attributes `short_description`/`description` and `brand`/`manufacturer`), and an `Offer` (simple,
  virtual, downloadable) or `AggregateOffer` with low/high price over the variants (configurable) or the "from" price
  (grouped), with availability.
- **XML sitemap** (EXT:seo, set `typo3/seo-sitemap`): the site set registers `wscommerceProducts` – one URL per visible
  top-level product with a page of its own (parts of bundles and grouped products – "not visible individually" – have
  none) on the detail page `commerce.detailPid`, in other languages only translated products; folders via
  `commerce.sitemap.productPids` (with subfolders, empty = all).
- **Product feed** for Google Merchant Center and price portals (idealo, billiger.de, …): with `commerce.feed.enabled`
  the site serves `<language base>_commerce/feed/products.xml` (Google RSS 2.0, `g:` attributes) and `…/products.csv`
  (same attributes as columns), one per language – e.g. `/en/_commerce/feed/products.xml`. One item per product a guest
  can buy on its own: per variant for configurable products (`item_group_id` = the parent's SKU, the variant named in the
  title, its own images and weight), simple, virtual and downloadable products and bundles with a single price; left
  out are grouped products, bundles priced "from", products on request and those without a page of their own. Items
  carry `id` (SKU), `title`, `description`, `link`, `image_link` + `additional_image_link`, `availability` (`in_stock`,
  `out_of_stock`, `backorder`), `price` and – when reduced – `sale_price` (what a guest pays, with tax: net-price shops
  add the rate of `commerce.tax.originCountry`), `brand`, `gtin`, `mpn` (attributes `brand`/`manufacturer`,
  `gtin`/`ean`/`gtin13`/`upc`/`isbn`, `mpn`/`manufacturer_sku`; without GTIN and MPN `identifier_exists` = `no`),
  `condition`, `product_type` (category path) and `shipping_weight`. `ModifyProductFeedItemEvent` changes or drops items
  (e.g. `google_product_category`, `custom_label_0`, shipping). Built once per `commerce.feed.lifetime` seconds (default
  3600, cache `ws_commerce_feed`, emptied by `cache:flush`); `commerce.feed.token` restricts it to URLs with
  `?token=…`.

### Matomo e-commerce tracking

With `commerce.analytics.matomo` the shop reports to Matomo what its e-commerce reports need: product views
(`setEcommerceView` with SKU, name, categories, price), category views (pages whose product list or search is limited to
one category, see "Breadcrumb and mega menu"), cart updates (`trackEcommerceCartUpdate`) and orders
(`trackEcommerceOrder` on the confirmation page: order number, grand total, subtotal, tax, shipping, discount, items).
Turn on "Ecommerce" for the site in Matomo.

- The shop only fills `window._paq` – the site loads the tracker itself (own snippet, Tag Manager or an extension). It
  sets no cookies of its own; with `disableCookies` in the snippet no consent banner is needed.
- `matomo.js` is put in the `<head>` with asset priority and without `defer`, so it runs before the page's own scripts:
  Matomo only takes a product view together with the page view, and `setEcommerceView` must be in the queue before the
  snippet calls `trackPageView`. If the snippet ran earlier anyway, the view is put in front of its `trackPageView`
  while the queue is still waiting for the tracker. The data travels in data attributes of the script tag (no inline
  script, CSP) and is cached with the page.
- Cart: when `cart-sync.js` announces a cart version the browser has not reported yet, the cart comes from the summary
  endpoint (`&analytics=1`); the last reported version is kept in `localStorage` (`wsc-matomo-cart`), so open tabs
  report a change once. This needs the header elements or the cart page (they carry `data-wsc-summary-url`).
- Names and categories are those of the default language (one product, one row in the reports, whatever language was
  browsed); a variant has the categories of its configurable parent. At most five categories, Matomo's limit.
- Matomo counts an order id once per site: reloading the confirmation page does not count twice. Products on request are
  left out of the cart.

## Cart

Magento's quote model: a cart (`tx_wscommerce_cart`) with lines (`tx_wscommerce_cart_item`), no TCA.

- **Who owns it:** a guest through a random token in the cookie `wsc_cart` (HttpOnly, SameSite=Lax, Secure on
  https, 30 days; the database stores only its sha256), a logged-in customer through the frontend user, per site.
  On login a guest cart is merged into the customer's cart. The middleware `wapplersystems/commerce/cart` sets this
  up and touches the database only when the cookie is present.
- **What is bought:** simple, virtual and downloadable products as they are; the chosen variant of a configurable
  product; every part with a quantity of a grouped product as its own line; a bundle with the customer's choice
  (see "Bundles" below).
  Custom options (text, text area, date, dropdown, radio, checkbox, multiple; fixed or percentage surcharge) are
  validated and stored per line; file uploads are not supported yet.
- **Prices are never stored:** every display calculates again – tier prices with the line quantity, customer group
  prices, special prices, option surcharges. Lines of products that disappeared or ran out of stock are removed,
  quantities above the stock reduced, and the customer is told once.
- **Forms:** add, update and remove are POST-only with a redirect to the cart page (post/redirect/get); action and
  controller travel in the POST body, so no cHash is involved. The SameSite=Lax cookie keeps cross-site POSTs out.
- **All open windows stay in sync:** a change in one tab updates the mini carts and cart pages of all other tabs
  without reload (`cart-sync.js`, localStorage/`storage` event, BroadcastChannel as fallback). A cart page with
  unsaved quantities only shows a hint. When a tab becomes visible again it asks
  `<site base>_commerce/cart/summary` (not cached, own cart only), which also catches changes from another device.
  The mini cart stays in the page cache and is filled from that endpoint.
- `vendor/bin/typo3 wscommerce:coupon:generate --rule=<uid> --count=<n> [--length=10] [--prefix=] [--uses=1]` generates a
  coupon series for a cart rule and prints the codes;
- `vendor/bin/typo3 wscommerce:cart:cleanup [--guest-days=30] [--customer-days=180]` deletes abandoned carts;
  run it daily. PSR-14: `CartChangedEvent` (add, update, remove, merge).

### Cart reminder

With `commerce.cartReminder.enabled` the checkout offers "Remind me by e-mail if I do not complete my order" – not
pre-checked: a reminder is advertising and needs the customer's consent. Ticking it stores address, consent time and
language on the cart (unticking removes them). `vendor/bin/typo3 wscommerce:cart:remind` (scheduler/cron every
15–60 minutes; `--dry-run`, `--site`) sends **one** mail per cart once it has been untouched for
`commerce.cartReminder.delayHours` (default 4; carts older than 7 days are left alone). A placed order deletes the cart,
so buyers are never reminded.

The mail (template `CartReminder`) lists the items without prices and links to
`<site base>_commerce/cart/remind/<token>` – an own token (only its sha256 is stored), valid 14 days – which restores the
cart in any browser and opens the cart page. Every mail has an unsubscribe link (also `List-Unsubscribe` with
one-click POST): the address is blocked for good, stored as sha256 only.

### Stock

- Products with own stock (simple, variants) cannot be put into the cart beyond it. **Backorders** (product field):
  orderable without limit, the stock goes below 0, the product shows "available with delivery time".
- **Manage stock** (product field `manage_stock`, on by default, CSV column of the same name): off for licences,
  vouchers, courses and services – always available, nothing is booked or given back, no stock line on the card, the
  detail page or the variant choice. A configurable product shows no stock when none of its variants keeps stock.
- Placing an order books the stock in the order transaction (no overselling); canceling gives it back.
- **Low-stock mail** (`commerce.lowStockThreshold`, 0 = off): when an order brings a product to the threshold or below,
  the shop e-mail gets a message – once per crossing, not for every further order.
- **Hide sold out** (`commerce.hideSoldOut`): listings leave out products that cannot be bought for lack of stock
  (configurable: no available variant); the detail page stays reachable.
- **Stock per store** (simplified Magento MSI): records "Stock" (warehouse) name the sites that sell from them; a
  product keeps a quantity per stock ("Quantity per stock" below its stock field). In a site with a stock, that quantity
  counts everywhere – availability, cart, listings, index, booking (a missing entry is 0); sites without one use the
  product's own quantity. One stock per site: the first in the list that names it. The order remembers the stock
  (`inventory_stock`), so canceling and credit memos put pieces back where they came from even if the assignment
  changes later. Backorders stay a product setting. `Inventory\StockRepository` is the API.

## Checkout and orders

Content element **Checkout** on its own page (site setting `commerce.checkoutPid`; the cart then shows "Proceed to
checkout"). Two steps: **your details** – contact, billing address, shipping method, shipping address, payment method,
coupon (input and "Apply" in one row), comment, with the totals beside them – and **review and order**: everything the
order will contain (contact, addresses, methods, comment, items, totals) in one view, the terms and the "Place order"
button directly below, "Change details" goes back with all entries kept (§ 312j BGB: the customer sees the order
before the button that makes it binding). The fields are an EXT:form form (see *Shop forms* below); the review is the
element `CommerceReview` (partial `Resources/Private/Forms/Partials/CommerceReview.fluid.html`, items and totals from
`Partials/Checkout/Summary.html`). Works without JavaScript ("recalculate" button); `checkout.js` recalculates on every
change of country or method, EXT:form's live conditions fold the shipping address away.

- **Configuration records** in a folder (site setting `commerce.storagePid`): shipping methods (flat price or weight
  steps "up to kg = price" – heavier parcels do not get the method –, order value steps "from value = price", free from
  a goods value, countries, pickup without
  shipping address, tax class), payment methods (provider invoice / prepayment / cash,
  fee fixed or percent, min/max total, currencies, countries, customer groups, "only with shipping methods" – e.g. cash
  only with pickup; a method restricted this way is not offered for orders without shipping) and tax rates (tax class + country,
  optionally a state / province, "all countries" as fallback). Products have a tax class (standard, reduced, special,
  exempt).
- **States and provinces:** for the USA and Canada (`Address\Regions`) addresses have a state / province – required in
  the checkout, the account's address book and the backend order form, stored as code ("Michigan" → `MI`). The
  fields only appear when the shop delivers to such a country. A tax rate with a region (US sales tax) wins over the
  country's rate; the region also goes into e-invoices, the order API and the CSV export.
- **Shipping by size:** products have dimensions as shipped (length, width, height in cm, packaging included). The
  shippable lines form a shipment (`Shipping\Shipment`: weight, volume, longest edge, girth = longest edge + 2 × the
  others, heaviest piece). A shipping method can set limits – max. total weight, weight per piece, length, girth,
  volume – and is not offered when the shipment exceeds one, so bulky or heavy goods end up with freight. Rates: weight
  steps (with a volumetric divisor, e.g. 5000, per piece the higher of real and volumetric weight) and/or volume steps
  "up to m³ = price" (freight, pallets); with both, the higher price applies. Pieces without dimensions count with
  their weight only. `ModifyShippingMethodsEvent` carries the shipment for own rules (pallet count, carrier APIs).
- **Tax:** prices including tax by default (`commerce.pricesIncludeTax`). The tax country is the delivery address
  (billing address for pickup and goods without shipping). Tax per rate is calculated on the total and shared out to
  lines, shipping and fee by delta rounding, so the shares always add up to the invoice total.
- **Minimum order value** (`commerce.minimumOrderTotal`, goods without shipping): below it the cart shows a hint, the
  checkout a hint and a disabled order button, and placing is refused on the server.
- **Placing the order** is one transaction: stock is booked with a conditional UPDATE (no overselling when two
  customers buy the last piece), the gapless order number is drawn from the order number range (see below), order and
  lines are written with copies of addresses, method titles, prices and tax rates, the cart is deleted. The form carries
  the cart version and the total it showed; if either changed (e.g. a second tab added a product while the review was
open), the review page shows the new state with a notice and the customer has to confirm again.
- After the commit: `OrderPlacedEvent`, the payment provider is initiated, confirmation mail to the customer and a copy
  to `commerce.mail.shopEmail` (FluidEmail, templates in `Resources/Private/Templates/Email/`, overridable).
  The confirmation page is reached through a random token (only its hash is stored), with `Referrer-Policy: no-referrer`.
- **Legal texts with the confirmation** (`commerce.mail.legalPages`, page uids, e.g. `29,30` for terms and withdrawal
  policy): each page goes as PDF with the customer's confirmation (not the shop copy) – the durable medium § 312f BGB
  asks for, a link to a page that can change later is not enough. Built from the page's text elements (header + body
  text; links keep their text, images and plugins are left out) in the order language, with the default content as
  fallback; hidden and access-restricted pages are skipped. `Order\LegalTextsPdf` builds them, if one fails the mail
  goes without it and the error is logged.
- **Bank details for prepayment** (`commerce.bankDetails`): shown on the confirmation page and in the mail.
- **SEPA direct debit collected by the shop** (provider `sepa`, no payment service involved): set
  `commerce.sepa.creditorId` (Gläubiger-ID), `creditorName` and `iban` (name and IBAN fall back to the invoice creditor),
  optionally `bic` and `leadDays` (pre-notification period in working days, default 2). The method is offered in euro
  only and once those are valid. When it is selected the checkout asks for account holder, IBAN (check digits and a
  SEPA country are checked) and the mandate (checkbox with the mandate text, creditor name and id; never pre-checked,
  given anew for every order). The order keeps holder, IBAN, mandate reference (`WSC-<order number>`) and mandate date;
  confirmation page, mail, account and invoice show the pre-notification (amount, earliest collection date, creditor id,
  mandate reference, masked IBAN). `wscommerce:sepa:export --site=main --output=debits.xml` writes the open debits as
  pain.008.001.08 (CORE, one-off mandates, one collection date that respects every order's pre-notification) for upload
  to your bank; each order goes into one file only, `--mark-paid` sets them paid, `--dry-run` only lists them.
- **Orders** (`tx_wscommerce_order`, `tx_wscommerce_order_item`) are records in the order folder
  (`commerce.orderStoragePid`). The tables are `readOnly`: FormEngine, list module and DataHandler cannot edit, hide or
  delete them (accounting data).

### Number ranges

Order, invoice and credit memo numbers come from gapless number ranges per site (Magento: sequences), set in the site
settings under *Commerce › Number ranges* (`commerce.numbers.<order|invoice|creditmemo|return>.*`):

| Setting | Meaning |
|---|---|
| `prefix`, `suffix` | text around the counter; `{Y}` `{y}` `{m}` `{d}` = date of the document, e.g. `RE-{Y}-` |
| `start`, `step` | first value of a new counter, increment |
| `padLength` | digits of the counter (leading zeros), 1–12 |
| `reset` | `never`, `yearly`, `monthly` – a new counter per period (put `{Y}`/`{m}` into prefix or suffix) |

The counter row is locked inside the transaction of the document, a rolled-back order gives its number back. Invoices
carry the order number unless `commerce.numbers.invoice.separate` is on – then every order also gets an invoice number
from its own range. Credit memos default to the prefix `GS-`. The old `commerce.orderNumberPrefix` is still read while
the order prefix is empty; switching to number ranges continues the old counter.

## Shop forms (EXT:form)

The forms with fields – checkout, return request and the add-to-cart block of products with custom options – are
EXT:form forms of **wapplersystems/form** (the EXT:form
fork, required): its validators, its spam protection and its Bootstrap markup, so a Bootstrap site styles them without
extra CSS (`commerce.css` only carries a zero-specificity fallback). Each form is

- a **YAML definition** in `Resources/Private/Forms/` (`Checkout.form.yaml`, `Return.form.yaml`,
  `ProductOptions.form.yaml`). The site settings `commerce.forms.checkout` / `.return` / `.productOptions` point to an
  own copy (an extension path or
  `1:/form_definitions/…`), which can also be edited in the form editor;
- a **factory** (`Form\Factory\*FormFactory`) that adds the runtime parts (countries, shipping and payment methods
  with price and description, order lines, default values) and resolves `LLL:` labels;
- a **finisher** that does the work (`CommercePlaceOrder`, `CommerceReturnRequest`, `CommerceAddToCart`) and form level validators
  (`CommerceCheckout`: cart unchanged since it was shown, methods still available, coupon, countries).

**Extending a form** – the event `Form\Event\ModifyCommerceFormEvent` is dispatched by every factory before the form is
built (`formType` `checkout` / `return` / `productOptions` / `address` / `review`, the definition as array, the runtime data, the request):

```php
#[AsEventListener]
public function __invoke(ModifyCommerceFormEvent $event): void
{
    if ($event->formType === 'checkout') {
        $event->configuration['renderables'][0]['renderables'][] = [
            'type' => 'Text', 'identifier' => 'cost_center', 'label' => 'Cost centre',
            'validators' => [['identifier' => 'NotEmpty']],
        ];
    }
}
```

Fields of the checkout the shop does not know are stored with the order as **additional fields** (label and value,
column `additional_fields`; select, radio and multi fields keep the option key as `raw` next to the label) and shown on the confirmation page, in the account, in the order mail, in the order
module and in the CSV export – no further code. Fields with `NotEmpty` get the HTML `required` attribute.

Field rules without code (site settings, comma-separated identifiers): `commerce.checkout.requiredFields`,
`commerce.checkout.optionalFields`, `commerce.checkout.hiddenFields` (e.g. `phone`, `comment`, `buyer_reference`;
email, names, country, methods and terms cannot be hidden).

The review page lists the integrator's fields (label and value, option labels) and leaves out the delivery address when
nothing is shipped. Fields a `ModifyCommerceFormEvent` listener adds keep the entered values like the shop's own.

### B2B order form

For trade portals the checkout can replace cart and review page:

- `commerce.checkout.singlePage`: one page – the terms and the order button stand below the entries, no review page.
- `commerce.checkout.editItems`: the checkout lists the items (item no., product, quantity, regular and unit price, row
  total) with quantity fields, "remove" per line and "discard order" (asks first, empties items and entries). A changed
  quantity recalculates at once; a change sent with the order button is applied and the form shown again – nothing is
  ordered with the old items. "Add to cart" on product pages then returns to the checkout instead of the cart page
  (element `CommerceItems`, partial `Resources/Private/Forms/Partials/CommerceItems.fluid.html`).
- **Locked account data** (`Checkout\Event\CollectLockedCheckoutValuesEvent`): a listener locks values by form
  identifier, e.g. the billing company, names, country and e-mail from an ERP or identity provider. The fields are shown
  read-only (a select offers only the locked option); the server takes the locked value whatever is submitted – review
  page, validation and order. Fields the account does not need go with `commerce.checkout.hiddenFields`.
- **Company orders** (`Order\Event\ResolveCustomerOrderScopeEvent`, see *Customer account*).

### Newsletter sign-up at checkout

The shop has no newsletter of its own on purpose: sending, double opt-in, unsubscribe and statistics belong to the
newsletter service and its extension (CleverReach, Mailchimp, Brevo, …). What the shop contributes is the consent at
checkout, and that needs no change in the extension – a checkbox in the checkout form plus a listener:

```php
// 1. the checkbox (site package) – an own copy of Checkout.form.yaml (commerce.forms.checkout) works as well
#[AsEventListener]
public function addNewsletterCheckbox(ModifyCommerceFormEvent $event): void
{
    if ($event->formType !== 'checkout') {
        return;
    }
    foreach ($event->configuration['renderables'][0]['renderables'] as &$section) {
        if (($section['identifier'] ?? '') === 'contact') {
            $section['renderables'][] = [
                'type' => 'Checkbox',
                'identifier' => 'newsletter',
                'label' => 'LLL:EXT:my_site/Resources/Private/Language/locallang.xlf:checkout.newsletter',
            ];
        }
    }
}

// 2. hand the address to the newsletter extension once the order is placed
#[AsEventListener]
public function subscribe(OrderPlacedEvent $event): void
{
    $fields = json_decode((string)($event->order['additional_fields'] ?? ''), true) ?: [];
    foreach ($fields as $field) {
        if ($field['identifier'] === 'newsletter' && $field['value'] === '1') {
            // the provider's extension sends its double opt-in mail
            $this->newsletter->subscribe(
                (string)$event->order['email'],
                trim($event->order['billing_first_name'] . ' ' . $event->order['billing_last_name']),
                (string)$event->order['site'],
                (int)$event->order['order_language'],
            );
        }
    }
}
```

The checkbox is stored with the order as an additional field (`newsletter`, value `1` and type `checkbox` when
ticked, with its label) – proof of when and with which order the customer agreed – and appears as "yes" on the
confirmation, in the order mail, in the order module and in the export like every additional field. An unticked
checkbox, like any additional field left empty, is not stored. For slow or unreliable provider APIs handle the asynchronous
`OrderPlacedMessage` (Symfony Messenger, carries `orderUid`; load the order with `OrderRepository::findByUid()`)
instead of the event, so a provider outage never delays the checkout. Segments such as "bought product X" come from the same event/message or from the order export.

**Products with custom options**: the detail page stays cached; its add-to-cart block is the plugin `ProductOptions`,
rendered not cached through `lib.commerceProductOptions` (`<f:cObject typoscriptObjectPath="lib.commerceProductOptions"
data="{product: uid}" />`), so EXT:form validates on the product page and shows errors at the fields. Option types map
to elements (text → Text, area → Textarea, date → Date, dropdown → SingleSelect, radio → RadioButton,
checkbox/multiple → MultiCheckbox), surcharges are part of the labels. Products without custom options keep the light
add-to-cart form (cached, AJAX cart).

Own element types for the shop forms (Form Set `wapplersystems/commerce-forms`): `CommerceMethod` (radio group with
description and price), `CommerceDetails` (fieldset folded away), `CommerceFieldset` (fieldset that live conditions
can hide), `CommerceRecalculate` (the "recalculate" button), `CommerceCoupon` (coupon code with the "apply" button in
one input group) and `CommerceReview` (the order overview on the checkout's review page).

## Multi-store (sites)

Magento's scopes map onto TYPO3 like this:

| Magento | ws_commerce |
|---|---|
| Global | the installation: products, attributes, customer groups |
| Website / store | **site** – site settings `commerce.*`, store-scoped records (field "Stores") |
| Store view | **site language** – translations, mails and documents in the order language, one search index each |

The current store is the site of the request: the middleware `wapplersystems/commerce/store` sets the context aspect
`commerce.store` (`StoreScope::site($context)`), the search indexer switches it per site. Backend and CLI have no
store, so there every record applies.

Records with a **"Stores"** field (empty = all sites):

- **Products** – listed, shown, found, sold and in the XML sitemap only in the ticked sites (Magento "product in
  websites"). Variants follow their configurable product.
- **Price rules** – catalog and cart rules.

**Quantity limits** (Magento "minimum/maximum qty allowed in shopping cart", "qty increments"): minimum, maximum and
quantity steps on the product, per cart line; a variant without own values uses its configurable product's. Adding
more than the maximum is refused; otherwise the cart adjusts to the nearest allowed quantity with a notice (raised to
the minimum, up to the next step, down to the maximum or the stock), and removes a line whose minimum is not in stock.
The quantity fields (detail page, options form, cart) carry min/max/step and a hint. CSV columns `min_sale_qty`,
`max_sale_qty`, `qty_increments`.

**Special price period** (Magento special from/to date): "Special price from/until" on the product (empty = open;
from inclusive, until exclusive). The period also governs the store special prices. Cached pages with prices expire
at the next start or end; CSV import/export columns `special_from` / `special_to` (`YYYY-MM-DD` or
`YYYY-MM-DD HH:MM`, server time zone). Prices in the search index follow with the next reindex.

**Prices per store** (Magento price scope "website"): tab "Store prices" of a product with an own price – one entry per
site with price and special price, in that site's currency (`commerce.currency`). It replaces base *and* special price
there; a missing special price means none in that store, not the general one. Sites without an entry use the general
price. Tier prices have a "Store" column ('' = all stores); a fixed tier for all stores is a number in no particular
currency, so shops with different currencies give their tiers a store (percent tiers fit everywhere). Without a store
(backend, CLI) the general prices apply. Custom option and download link surcharges stay global.

**Attribute values per store**: an attribute with "Value per store" can have its own value in a site (e.g. another
description or warranty), stored as rows with `site = <identifier>` next to the general rows (`site = ''`). Reading in
store S and language L takes the first of (S, L), ('', L), (S, 0), ('', 0) – the language comes first, so a
translation beats a store value in another language; for select/multiselect the store's selection replaces the
general one as a whole. `ValueRepository::save($product, $values, $language, $site)` and
`ProductValueService::save(…, $site)` write store values (attributes without the flag refuse them with
`not_site_scoped`); reading uses the current store unless a site is passed. Not meant for variant axes.

*Upgrading an existing installation:* the unique keys of the value tables now include `site`; let the database
analyzer drop the old `product_attribute_language` / `product_attribute_option` keys, otherwise a store value for an
attribute that already has a general value cannot be stored.

**Settings per store view** (site language): in the Sites module every language has a field "Shop settings for this
language" (`commerceSettings` in `config.yaml`) that overrides site settings, one per line:

```
mail.from = shop-en@example.com
mail.fromName = Example Shop
bankDetails = Example Ltd\nIBAN GB00 …
termsPid = 42
```

The prefix `commerce.` is optional, `\n` is a line break, `true`/`false` are booleans; only settings defined in a set
are taken. Currency, prices incl. tax, minimum order total, folders, order number prefix, low-stock threshold, number
ranges, search, cart reminder and downloads stay site-wide (`StoreSettings::SITE_ONLY`). Code reads settings with
`StoreSettings::of($site, $languageId)` – without a language id, the language of the current store. Order mails,
invoices and e-invoices take the order language, the cart reminder the language of the cart, also from the backend
and the CLI.

**Stock per store**: see "Stock" – warehouses assigned to sites, quantities per warehouse.

Store-scoped records still live in folders: the folder decides *which records* a site's plugins and configuration
read (`commerce.storagePid`), the "Stores" field decides *where* a shared record applies – a product folder used by
several sites does not need to be copied.

## Display currencies

Magento's base currency + display currencies. Prices are stored and every order is charged in the store's currency
(`commerce.currency`); visitors may see catalog prices converted into one of `commerce.displayCurrencies`
(e.g. `EUR,USD`) – a guide.

- **Switcher:** product list, search and detail page show "Show prices in" (partial `Currency/Switcher`, usable in
  own templates); for the header or a topbar `<wsc:currencySwitcher />` / `lib.commerce.currencySwitcher`. Several
  switchers on a page stay in sync; with a switcher in the header, turn the one above the catalog off
  (`commerce.catalogCurrencySwitcher: false`). `currency.js` fetches the rates from `<site base>_commerce/currency` (JSON, cached an hour – the
  catalog pages stay cached and never carry old rates), converts every `[data-wsc-amount]` (partial `Product/Price`)
  and notes that payment is in the store's currency. The choice is kept in the browser. Without JavaScript, or when no
  rate is known, the store's currency stays. Cart, checkout, mails and invoices always show the store's currency.
- **Rates:** `commerce.currencyRates` (`EUR=0.95; USD=1.12`, 1 unit of the store currency = x) wins; otherwise the
  ECB reference rates, stored by `vendor/bin/typo3 wscommerce:currency:update` (scheduler, daily) and crossed over EUR
  for stores in other currencies. A currency without a rate is not offered. If the ECB cannot be reached, the stored
  rates stay.

## Bundles

A bundle product (Magento "bundle") has options – dropdown or radio (one choice), checkbox or multi (any number),
required or optional – with selections: products (simple, also a variant of a configurable product, virtual,
downloadable without extra links), a default quantity, "customer may change quantity", "selected by default" and, for
fixed-price bundles, a surcharge (amount or percent of the bundle price, negative for cheaper choices).

- **Detail page:** one field per option and quantity fields where allowed; the price is "from" the cheapest choice of
  the required options (also in lists and the search index). A required option without an available selection makes
  the bundle unbuyable. "Your choice: …" shows the price of the current choice × number of bundles while choosing
  (`bundle-price.js`, prices of one piece – the cart calculates the binding price, e.g. with tier prices; the number
  format follows a price formatted by the server).
- **Price:** dynamic – the sum of the chosen products' own prices (special, tier and catalog rule prices at their total
  quantity) × their quantities; fixed – the bundle's own price plus the surcharges × quantities.
- **Cart, checkout, order:** one cart item with the choice; shown as the bundle and its parts. Every part is a line of
  its own: with a dynamic price it carries its price and **its own tax class** (a box of coffee at 2.6 % and cups at
  8.1 % is taxed per part), with a fixed price the bundle line carries the price and tax class, the parts are listed at
  0. The parts carry stock, weight and shipping; the number of bundles is limited by the parts' stock. Order items of
  parts get a detail line "Part of: <bundle> (n ×)", so mails, invoices and the backend show what they belong to.
- **Reorder** from the account puts a bundle together again: its order items keep the choice (`bundle` JSON), the
  cart gets the bundle with the same choice and number, checked like a new choice (a selection no longer sold is
  reported, not silently left out).

## Price rules and coupons

Records "Price rule" (`tx_wscommerce_domain_model_pricerule`); the order in the list is the priority, "stop further
rules" ends the evaluation after a rule that applies. Conditions: customer groups (with "not logged in"), categories,
product types, SKUs – a variant counts with type, SKU and categories of its parent. Every rule can be limited to
**stores** (sites, Magento "websites"); a coupon of another store is "invalid" there.

- **Catalog rules** lower the unit price: percent off, amount off or a fixed price, computed from the base price. They
  are one more candidate next to special and tier price – the cheapest wins, reductions do not stack. Catalog rules apply
  wherever a product is sold (any folder). Pages with prices carry the cache tag of the rule table, so saving a rule
  refreshes them; a rule's start/end time limits the page cache lifetime.
- **Cart rules** (from the configuration folder of the site) give a discount on the cart: percent or amount, on the lines
  that match the product conditions, optionally with a minimum subtotal, a maximum discount and free shipping. With a
  **coupon code** the rule applies only when the customer enters the code – in the cart or at checkout (case-insensitive).
  Limits: uses in total and per customer (fe_user, guests by e-mail); they are checked when the code is entered and again
  under a row lock when the order is placed. A canceled order gives its use back.
- **Conditions (cart rules):** besides the fixed fields, a condition tree like Magento's – groups with "all/any of
  these conditions are true/false", nested. Cart values (subtotal, total quantity, weight, delivery country and
  postcode, shipping and payment method, the customer's number of earlier orders and their revenue – e.g. a first-order
  coupon with "orders = 0"), "an item is (not) found in the cart with …" and "the total quantity/amount of
  the items with … is …"; item conditions: category, SKU, product type, price, quantity, row total and every product
  attribute (options, flags, numbers, texts; a variant also sees its parent). On the cart page delivery address and
  methods are not known yet – conditions on them are not met there, the checkout decides.
  Earlier orders: by account and e-mail for logged-in customers (guest orders with the same e-mail count), by e-mail for
  guests; canceled orders do not count, refunds are taken off the revenue, only orders of the same store.
- **Actions:** "apply to items" (a tree of item conditions) picks the lines that get the discount. Besides percent and
  a fixed amount for the cart: an amount per piece and "buy X get Y free" (Y of every X + Y pieces). "Every X pieces"
  (only whole steps count) and "max. pieces per item" limit the pieces. Free shipping for the whole shipment or only for
  the discounted items – the shipping cost is then computed for the other items (0 if none is left).
  "Also on shipping" (Magento "apply to shipping amount"): a percent rule reduces the shipping cost by the same percent,
  a fixed cart amount gives what the items could not take to the shipping cost (never below 0). The shipping methods
  show the reduced cost; "max. discount" limits the fixed part, not the percent.
- **Free items:** a cart rule can add a product (a simple product or a variant) with a quantity at price 0 while it
  applies – automatically, as an extra line in cart, checkout and order (order item `gift` = 1, detail line
  "Free item: <rule>", stock booked; a cancel gives it back). The customer cannot change or remove it; it disappears
  when the rule no longer applies. Without stock (beside what the cart holds of it) or with required options the gift is
  left out instead of failing the order. Gifts weigh in the shipment, cost nothing and carry no tax.
- Both trees are stored as JSON (`conditions`, `actions`) and normalized on save (unknown or misplaced nodes are
  dropped); the backend form shows an editor for them (`RuleConditionsElement`, `rule-conditions.js`).
- **Coupon series:** with "generated codes" a cart rule accepts a series of single codes instead of one code (records
  "Coupon code", `tx_wscommerce_domain_model_coupon`, in the folder of the rule; each code with its own number of uses,
  default 1, on top of the rule's limits). Generate them in the rule form ("number of new codes", length, prefix, uses per
  code – saving creates them) or with `wscommerce:coupon:generate --rule=12 --count=500 --prefix=XMAS-`, which prints the
  codes. The list module shows and exports them; single codes can be added, disabled or deleted. A code is unique over all
  rules and series.
- **Cart page:** a coupon field (redeem/remove). An accepted code is kept for the checkout; unknown or used-up codes are
  only reported. The cart shows the discounts of all cart rules and the subtotal after discount.
- **Tax:** each discount is spread over its lines in proportion to their value (cents by largest remainder), so the tax
  base of each line shrinks by its share – the tax per rate stays exact, with prices including or excluding tax.
  "Free from" of a shipping method looks at the goods before cart discounts.
- The order keeps a snapshot: `discount_total`, `discounts` (title, code, amount per rule), `coupon_code`, and per item
  `discount_amount`. Shown on the confirmation, in the account, the mails, the order module and the CSV export.

## Order processing (backend)

Module **Shop › Orders**: choose the order folder in the page tree. List with filters (status, payment, search for
number, name, e-mail, city), 50 per page; detail view with items, totals, tax, addresses, methods, customer comment and
history.

Status changes only through `OrderWorkflow` (also for payment provider packages):

| | allowed |
|---|---|
| status | new → processing → shipped → completed; new/processing → canceled |
| hold | new / processing / own status → on_hold → processing, own status or canceled (nothing ships while on hold) |
| own statuses | from new, processing, on hold and each other; on to processing, on hold, shipped, canceled |
| payment | pending → paid / failed; failed → paid; paid → refunded |

**On hold** (Magento "Hold"): stops an order that needs clarification (address, stock, payment) – shipments are refused
until it is released to processing; the reason goes in the comment of the change (history). Customers see "being
clarified".

**Own statuses** (Magento "Stores › Order Status"): records "Order status" on the root level (list module, page 0;
administrators): key (stored on the order), backend label and optional label for customers (text or LLL reference). They
are steps of the processing phase, e.g. "waiting for supplier" or "in production"; without a customer label the account
shows "processing", so internal steps stay internal. A hidden status cannot be chosen any more; orders keep it. Labels
everywhere through `<commerce:orderStatusLabel value="…" mode="backend|action|customer" />`.

Each change runs in a transaction with a row lock and the value the user saw (someone else faster → "changed
meanwhile"), sets the timestamp (`paid_at`, `shipped_at`, …), stores a tracking number on "shipped", gives the stock back
on "canceled", writes a history row and `sys_log`, dispatches `OrderStatusChangedEvent` / `PaymentStatusChangedEvent`
and – if ticked – mails the customer (shipped, canceled, payment received) in the language of the order.
Permission: modify access to the order table and "edit content" on the order folder, live workspace.

- **Dashboard widget "Open orders"** (when EXT:dashboard is installed): counts of new orders, paid orders still to ship
  and open prepayments, plus the newest open orders with links into the module – only from folders the user may see.
- **Send confirmation again:** button in the order detail, the confirmation goes to the customer only (logged in sys_log).
- **CSV export:** two buttons below the filter export all orders matching the filter (not only the current page) –
  one row per order or one row per item. UTF-8 with BOM, semicolon, amounts with a dot, dates `Y-m-d H:i`; cells
  starting with `= + - @` get a leading apostrophe (no formulas from customer input). Each export is logged in sys_log.

## Product alerts (back in stock, price drops)

Magento's product alerts. Site settings `commerce.alerts.stock` (default on) and `commerce.alerts.price` (default off).

- **Detail page:** an out-of-stock product (no backorders) shows "Notify me when available"; with price alerts on,
  every product with a price shows a collapsed "Price alert". The page stays cached: the form posts to
  `<site base>_commerce/alert/subscribe` (middleware). `product-alert.js` sends it in the background and shows the
  answer below the form; without JavaScript a small page answers with a link back. A honeypot field catches bots.
- **Double opt-in:** guests get a confirmation mail (link with an HMAC, no token stored); a customer logged in with
  the same address is confirmed at once. The confirmation mail goes out at most once an hour per address and product;
  unconfirmed alerts are deleted after 7 days.
- **Sending:** `vendor/bin/typo3 wscommerce:alert:send` (scheduler, e.g. every 15 minutes). Stock alerts go out once
  when the product can be bought again; price alerts whenever the guest price falls below the price at subscription
  (the new price becomes the reference). Every mail links to the product and has an unsubscribe link
  (`…/_commerce/alert/unsubscribe/<uid>/<hmac>`). Alerts of deleted products are removed.
- Table `tx_wscommerce_product_alert` (one row per product, type, address and store).

## Orders entered in the backend (phone orders, reorder)

Magento's "Create New Order": in the order module **New order** (above the list) and **Order again** (in an order).
The form takes products by SKU (suggestions while typing; for variants the variant's SKU), the customer's e-mail,
billing and delivery address, VAT number, shipping and payment method, coupon and comment.

- **Same rules as the shop:** a temporary cart (stock, purchasability), the checkout calculation (customer group prices
  when the e-mail belongs to exactly one customer account, price rules, coupon, shipping, tax, reverse charge) and
  `OrderService::place()` (numbers, stock booking, events, ERP messages). "Calculate" shows lines and totals without
  storing anything; "Place order" stores it. The temporary cart is always removed.
- **Payment:** only offline methods (invoice, prepayment, cash, …) – nobody can pay online for the customer.
- The order remembers who entered it (`created_by`, shown in the order); the confirmation mail is optional.
- Products that need a choice in the shop (bundles, custom options, download links) cannot be entered by SKU.
- Service for own code: `Order\BackendOrderService::preview()` / `place()`.

## Shipments (partial deliveries)

Magento's shipments: an order can leave the warehouse in several parts. In the order module, **Create shipment** lists
the shippable lines (virtual and downloadable products are left out) with ordered, shipped and open pieces; choose the
pieces, carrier and tracking number, optionally a comment for the customer.

- Open = ordered − shipped − refunded before shipping. One transaction with a row lock on the order: two editors
  cannot ship the same pieces twice. Each shipment gets the number `<order number>-<n>`.
- The order changes to **shipped** once nothing is open (workflow: history, events, `shipped_at`); a partial shipment
  moves a new order to **processing**. Setting the status "shipped" by hand ships whatever is open in one shipment
  (with the order's tracking number), so the shipments always add up.
- The customer gets one mail per shipment (`OrderShipment`): partial or complete, the shipped pieces, tracking number
  and link – instead of the general "shipped" status mail. The customer account lists the shipments.
- Carriers and their tracking pages: site setting `commerce.shipping.carriers`, e.g.
  `DHL|https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode={number}; Post CH|https://service.post.ch/ekp-web/ui/entry/search/{number}`
  – offered in the form, `{number}` is replaced. The order keeps all tracking numbers in `tracking_number` (export).
- Integrations: `Shipping\ShipmentService::create($order, [$orderItem => $pieces], $carrier, $tracking, $comment,
  $notify, null)` (public service, e.g. for a warehouse system) and the event `Shipping\Event\ShipmentCreatedEvent`.

## Price on request and quote requests

- **Price on request** (product field `request_only`): no price is shown ("Preis auf Anfrage", also for the variants
  of a configurable product, no price in the structured data). The product can be put into the cart, but a cart with
  such a line cannot be ordered – the cart says so, the checkout shows a hint instead of the form, and placing an order
  is refused on the server (`on_request`). The cart is sent as a quote request instead.
- **Quote requests** (Magento B2B "request a quote"): plugin "Quote request" on a page (`commerce.quotes.pid`) shows
  the cart lines and a form (company, name, e-mail, phone, message; `Resources/Private/Forms/Quote.form.yaml`, own
  copy `commerce.forms.quote`). With `commerce.quotes.enabled` every cart gets "Request a quote" next to "Proceed to
  checkout" (B2B); without it only carts with price-on-request lines. Sending stores the request
  (`tx_wscommerce_quote`, number from the quote number range `commerce.numbers.quote.*`, default `Q-`, a snapshot of
  the lines), mails the shop and the customer and empties the cart.
- **Order module:** button "Quote requests" (badge with the new ones) above the order list; the list shows lines,
  contact and message, "mark as answered". The offer itself is made where offers live (ERP, mail):
  `Quote\Event\QuoteRequestedEvent` hands the request over.

## Withdrawal function (right of withdrawal)

EU directive 2023/2673 (Art. 11a consumer rights directive; in Germany § 356a BGB) requires, from 19 June 2026, a
withdrawal function for contracts concluded online with consumers: a button "Withdraw from contract", a form for name,
contract and e-mail address, a button "Confirm withdrawal", and an acknowledgement of receipt with the content, date and
time on a durable medium.

- **Plugin "Withdrawal function"** on a page that is linked in the footer (reachable without login); site settings
  `commerce.withdrawal.enabled` and `commerce.withdrawal.pid`. Form `Resources/Private/Forms/Withdrawal.form.yaml`
  (own copy: `commerce.forms.withdrawal`), submit button "Widerruf bestätigen".
- **Customer account:** orders get the button "Vertrag widerrufen" (form prefilled with order number, name, e-mail)
  until shipping and for `commerce.withdrawal.days` after it; afterwards a note that the order was withdrawn.
- **Never refused:** every declaration is stored (`tx_wscommerce_withdrawal`) and acknowledged – also with a wrong
  order number or a period that seems over; the shop decides. An order only counts as matched when number and e-mail
  address (or the logged-in customer) belong together, so the form tells nothing about other orders. No spam filter
  that needs JavaScript or judges the wording – only the form's honeypot.
- **Mails:** acknowledgement to the customer (declaration, entered data, remarks, received date and time incl. time
  zone) in the language of the page; the declaration to the shop e-mail, flagged when no order matched.
- **Order module:** open withdrawals as a badge in the list and a red box on the order ("mark as processed" after
  refund/return); declarations without a matching order above the list, with a field to assign the order.
- Event `Withdrawal\Event\WithdrawalReceivedEvent` (withdrawal, order or null) for ERP and ticket systems.

## Legal guarantee notice (EU 2025/1960)

From 27 September 2026, traders selling goods to consumers in the EU show the harmonised notice on the legal guarantee
(Implementing Regulation (EU) 2025/1960, Annex I) – unaltered and, online, in colour. `commerce.legalGuarantee.enabled`
shows a short hint "At least 2 years legal guarantee · Your rights at a glance" at the buy box of the product page and
in cart and checkout, the official notice folds out. `commerce.legalGuarantee.productDisplay = full` shows it on the
product page as an own section instead (short text plus the notice, open) – for shops that want it more prominent. The images are the official
colour versions from EUR-Lex (de, en, fr, nl, es in `Resources/Public/Images/LegalGuarantee/`, © European Union, reuse
authorised); the page language picks the image, English if there is none. Further languages: put the file next to
them or point `commerce.legalGuarantee.imagePath` (with `{language}`) to an own folder. The GARAN label (Annex II) is
only for a voluntary commercial durability guarantee and is not part of this.

## Credit memos (refunds)

In the order module, *Create credit memo* refunds chosen quantities of the order lines, part or all of the shipping
costs and the payment fee, optionally puts the pieces back into stock and mails the credit memo (with the ZUGFeRD PDF)
to the customer. Several partial credit memos per order are possible; each gets a number from the credit memo range.

- Amounts follow the order: the refunded share of a line is its value after discounts and its tax in proportion to
  the quantity; the last pieces of a line take the exact remainder, so all credit memos add up to the order to the cent,
  tax per rate included.
- One transaction with a row lock on the order: two editors cannot refund the same pieces twice; more than the order
  total is refused.
- Downloads of fully refunded lines are revoked. Once everything is refunded, the payment status changes to "refunded".
- Canceling a paid order or setting its payment to "refunded" creates a credit memo over whatever is left (the
  cancellation books the stock back, without booking pieces twice that a credit memo already restocked).
- Each credit memo is a credit note (type 381) referring to the invoice: HTML, ZUGFeRD PDF and XRechnung, in the order
  module and in the customer account (`…/credit-note/<n>`).
- **Online refund** (Magento: "Refund" vs. "Refund Offline"): if the order was paid online through a provider that
  implements `RefundingProviderInterface` (built in: PayPal, Stripe, Mollie), the form offers *Refund the amount through …* (checked by
  default; also when completing a return). The credit memo total is then refunded at the provider inside the same
  transaction – if the provider refuses, no credit memo is written and the error is shown. Each refund is a row of type
  `refund` in `tx_wscommerce_payment_transaction` (parent = the sale); the credit memo stores `refund_status`
  (`refunded`, `pending`, or empty = offline) and the provider's refund id. The sum of online refunds never exceeds the
  paid amount; the request id (`wsc-refund-<order>-<memo number>-<amount>`) keeps a retry from paying twice.
- Canceling an order paid online refunds the remainder online as well; if the provider refuses, no credit memo is
  created and the module says so – the remainder stays refundable. Setting the payment to "refunded" by hand means the
  money went back elsewhere: that credit memo is offline.
- Offline credit memos do not move money: refund by bank transfer or at the provider, or automate it in a listener
  for `CreditMemoCreatedEvent` / a handler for `CreditMemoCreatedMessage`.

## Returns (RMA)

With `commerce.returns.enabled` the customer account offers a return form for shipped orders, within
`commerce.returns.days` after shipping (0 = no limit): quantities of the shippable items (not downloads or services),
a reason (`commerce.returns.reasons`, labels `return.reason.<key>`) and a comment. Every return gets a number from its
own number range (default `RMA-`), customer and shop get a mail.

In the order module (filter "only orders with open returns", badge in the list) the shop

- **approves** the return with a message (how and where to send the goods) – mailed to the customer,
- **rejects** it with a reason (required) – mailed to the customer, the pieces can be requested again,
- **completes** it once the goods are back: a credit memo over the returned pieces (as far as they are still
  refundable), optionally with shipping refund and back into stock, mailed with the ZUGFeRD PDF.

Pieces in an open return or already refunded cannot be requested twice; the request runs with a row lock on the order,
"complete" claims the return first, so a double click does not create two credit memos. `ReturnStatusChangedEvent`
and `ReturnStatusChangedMessage` report every step (e.g. for return labels or the warehouse).

## Reports (backend)

Module "Shop > Reports" (page tree, same access as the order module): for a period (this/last month, last 30 days,
this/last year, from–to) the order folder's revenue per currency, number of orders, average order, discounts, shipping,
payment fees, tax per rate, revenue by day (by month for longer periods), payment methods, status and the top 20 best
sellers (pieces, orders, revenue after cart discounts). Canceled orders are listed but not counted. Amounts are summed
with bcmath per currency, never mixed.

- **Previous period:** revenue, orders and average are compared with the previous period (change in percent).
  Running periods are compared with the same elapsed days – this month on the 14th with the 1st–14th of last month,
  this year with the same days of last year; last month with the month before, last year with the year before, 30
  days and from–to with the same number of days right before (in whole days, unaffected by DST).
- **CSV:** revenue by day/month, payment methods and best sellers (up to 1000) of the period as CSV – same format as
  the order export (UTF-8 with BOM, semicolon, amounts with a dot, one revenue column per currency).

Below, for the store of the folder (`Report\InventoryReport`):

- **Low stock:** products with own stock at or below a threshold (default `commerce.lowStockThreshold`, at least 5,
  changeable in the module), with the stock of the store's inventory, pieces sold in the last 30 days and how many
  days the stock lasts at that pace; backorders and hidden products are marked.
- **Abandoned carts:** carts last changed in the period and untouched for an hour (an order removes its cart): how
  many, of customer accounts, with reminder consent / reminder sent, pieces and value at list prices, and the products
  found most often in them.

## Downloads

Downloadable products have download links (file, optional public sample, price, max. downloads, days valid).
Links without price are part of the product; links with a price are extras the customer ticks on the detail page
(charged on top, stored on the cart line and the order item).

- **Release on payment:** when the payment status becomes "paid" (in the order module or by a payment provider),
  one purchase per bought link is created and the customer gets a mail with personal links
  `<site base>_commerce/download/<token>`. Only the sha256 of the token is stored. Canceling the order or refunding the
  payment revokes the links; "Send new links" in the order module replaces all active tokens (lost mail, forwarded link).
- **Delivery:** the endpoint checks the token, counts the download in one UPDATE (limit, expiry, revoked – parallel
  requests cannot exceed the limit) and streams the file as attachment (`no-store`, `noindex`, no referrer). HEAD
  requests are not counted. Errors are small pages in the site language (404 invalid/revoked, 410 expired/limit).
- **Protected storage – required in production:** put the files into a FAL storage that is *not public*, otherwise
  they are reachable by their plain URL (logged as a warning on every download). For example outside the web root:
  ```php
  // config/system/settings.php
  'BE' => ['lockRootPath' => ['/var/www/html/var/commerce-downloads/']],
  ```
  then create a file storage (List module, root page): driver Local, path type absolute, base path
  `/var/www/html/var/commerce-downloads/`, "Is publicly available" off.
- **Validity** (`commerce.downloads.expiryStart`): the "days valid" of a link run from the release (default) or from
  the first download (the expiry is set by the counting UPDATE).
- **Samples** in a protected storage are delivered through `<site base>_commerce/download/sample/<link uid>` (only for
  visible products, not counted); samples in a public storage keep their file URL.
- Demo: `wscommerce:demo --pid=<page> --download-storage=<storage uid>` creates small PDFs for the demo links there.

## Customer account

Content element "Customer account" (`wscommerce_account`, not cached) for logged-in frontend users; the login itself
is a felogin element on the same page. Set the page as `commerce.accountPid` – the confirmation page then links to it.

- **Orders:** list of the customer's orders on the current site (newest first, 20 per page) with status and payment
  badges; detail with items, totals, addresses, methods, tracking number and – for pending prepayment – the bank details.
  Only orders placed while logged in belong to the account (`order.fe_user`); guest orders with the same e-mail address
  are *not* attached, the address was never verified. B2B: `Order\Event\ResolveCustomerOrderScopeEvent` widens this
  to the company – `setScope('tx_myext_customer_no', '10042')` shows every order with that value in an own order column
  (list, detail, invoice and download links). The checkout prefill keeps using the customer's own last order.
- **Downloads:** every released file with usage, limit and expiry. The button posts to
  `<site base>_commerce/download/account/<purchase uid>`: the download middleware checks that the logged-in customer
  owns the order (no token needed – the mail tokens are stored as hashes only), counts and streams the file. POST only and
  a foreign `Origin` is refused, so a link on another page cannot use up downloads.
- **Order again:** puts the items of an old order into the cart at today's prices (variants and download extras
  included). Items with custom options are skipped with a notice – the order keeps their text, not the choice.
- **Checkout prefill:** a logged-in customer's next checkout starts with the contact data and addresses of the last
  order on the site; without an order the fe_users fields are used.
- Pages are sent with `Cache-Control: no-store, private`.

### Product comparison

Magento's compare list: content element **Compare products** (plugin `ProductCompare`, not cached) on a page, set as
`commerce.comparePid`. Product pages then show "Compare"; the button posts to that page (action in the POST body, no
cHash). The page shows up to 4 products side by side: price, availability and every attribute with the flag
"comparable" that at least one of them has a value for; rows whose values differ are marked. The list lives in a cookie
of the visitor (`wsc_compare`, product uids, 30 days) – no login, no server state; a fifth product replaces the
oldest. "Remove" per product and "Clear comparison" post to the page as well.

"Compare" also sits on every product tile (icon top right) and works without leaving the page (`compare.js`): a notice
links to the comparison, products already in it are marked and their button opens the comparison. The header
component `<wsc:compare>` (part of `<wsc:headerActions>`) links to the compare page with the number of products; it
stays hidden while the list is empty. The count comes from the summary endpoint (`compare`), the page stays cached.
The compare page shows images, the short description and, for simple products in stock, an "Add to cart" button;
the others link to their product page to choose options.

### My data (GDPR)

Customer account › **My data** (`AccountController::privacyAction`):

- **Download my data** (Art. 15/20): a POST button that returns one JSON file with everything the shop keeps about the
  account – account data, address book, orders with items, returns, withdrawals, quotes, product alerts, wishlist,
  reviews, coupon uses, bought downloads, open carts (`CustomerDataService::export`). Passwords, token hashes and
  technical columns are left out.
- **Delete my account** (Art. 17, site setting `commerce.account.selfDelete`, default on): after the password and a
  confirmation checkbox, `CustomerDataService::erase` deletes the account, address book, wishlist, product alerts,
  carts and sessions; reviews stay without the author's name. Orders and the records hanging on them (returns,
  withdrawals, coupon uses, downloads, quotes) are business records with a statutory retention period: they stay, no
  longer linked to an account. The customer is logged out and sees a confirmation.
- Deleting a frontend user in the backend runs the same erasure (the DataHandler removes the account row).

### Recently viewed products

Magento's "recently viewed": site setting `commerce.recentlyViewed` (default off – it stores something on the
visitor's device, mention it in the privacy policy). Product pages then add their product to a cookie of the visitor
(`wsc_recent`, product uids newest first, at most 12, 30 days) with a small script, so the detail page stays cached for
everybody. The content element **Recently viewed products** (plugin `RecentlyViewed`, not cached) shows them as product
cards (4 by default, `plugin.tx_wscommerce.settings.limit`), leaves out the product of the current detail page and
renders nothing when the list is empty.

### Wishlist

Magento's wishlist (site setting `commerce.wishlist`, default on; needs `commerce.accountPid`). Product pages show
"Add to wishlist": a small form posting to the account page (action `wishlistAdd` in the POST body, so the detail
page stays cached and needs no cHash). Guests are asked to log in. The account page links **Wishlist**: the remembered
products as product cards with today's price and availability, each with "Remove". Per customer and store, at most
200 products; products that are gone or no longer sold in the store drop out. Table `tx_wscommerce_wishlist_item`.

### Address book

Customer accounts have an address book (account → *Address book*): add, edit (EXT:form form `Address.form.yaml`,
site setting `commerce.forms.address`), delete and choose the default billing and delivery address. The first address
becomes the default for both; a deleted default passes to the newest address.

In the checkout a logged-in customer

- starts with the default addresses (without address book: the addresses of the last order, else fe_users),
- can pick an address from the address book for billing and delivery (`billing_book` / `shipping_book`),
- stores the order's addresses with "Save the addresses in my address book" (checked by default, no duplicates).

Deleting a frontend user deletes their address book (DataHandler); orders keep their own copy of the addresses.
`Customer\AddressBook` is a public service for imports and project code.

## EU reverse charge and VAT number check

For B2B deliveries within the EU (Magento: VAT ID validation + customer group by VAT status). Site settings
`commerce.tax.reverseCharge` (on/off), `commerce.tax.originCountry` (shop country, default: first of
`commerce.countries`) and `commerce.tax.viesCheck`.

- **When:** reverse charge is on, the shop country is an EU member state, the customer entered a VAT number
  (`buyer_vat_id`) of another member state, and the goods go to an EU country other than the shop country (without
  delivery: the billing country). Deliveries outside the EU follow the tax rates per country as before.
- **Check:** format per member state, then the EU service VIES (REST). Valid and invalid answers are cached for a day;
  if VIES or the member state's service does not answer, VAT is charged and the checkout says why (the customer can
  try again later). Wrong numbers: notice "could not be confirmed", VAT is charged. `Tax\VatIdValidator` is a service
  for own code (e.g. checking numbers in the customer account).
- **Amounts:** no VAT. With gross prices (`commerce.pricesIncludeTax`), every amount – lines, discounts, shipping,
  payment fee – is first reduced to net with the rate of the shop country (Magento without "cross border trade"),
  then the order is stored as a net order (`prices_include_tax` 0). Net-price shops simply charge 0 %.
- **Documents:** the order is marked (`reverse_charge`); checkout, confirmation, mails, customer account and invoice say
  "reverse charge – VAT owed by the recipient"; the e-invoice (ZUGFeRD/XRechnung) uses tax category `AE` with the
  exemption reason `VATEX-EU-AE` and the buyer's VAT number (BT-48). Credit memos follow the order.

## Invoice and Swiss QR bill

Every order has a printable invoice (A4 HTML with print CSS; invoice number = order number or its own number range)
and the same invoice as **PDF** (`….pdf`, PDF/A via dompdf; with e-invoice on it is the ZUGFeRD PDF, see below):
linked from the confirmation page and mail (`<site base>_commerce/invoice/<token>`, the confirmation token), from the
customer account (`…/invoice/account/<uid>`, owner only) and from the order module.

- `commerce.invoice.enabled` (default on): the shop issues invoices and credit notes. **Off when invoices come from an
  ERP** – then no invoice or credit note links on the confirmation page, in the mails or the account, no PDF
  attachments, and the invoice URLs answer 404; the customer only gets the order confirmation. The order module keeps
  its print/PDF buttons for the staff.
- `commerce.invoice.send` – when the customer gets the PDF by mail: `none`, `confirmation` (attached to the order
  confirmation, not to the shop copy), `paid` (own mail "Your invoice …" when the payment status becomes paid) or
  `shipped` (when the order becomes shipped or completed). Once per order: the order's `invoice_sent_at` is claimed
  with a conditional update before sending (a failed mail gives it back). The old switch
  `commerce.invoice.attachToConfirmation` still means `confirmation` while `send` is `none`.
- Invoices are generated from the order data on every request (not archived as files).
- Credit memos mailed to the customer carry their PDF (ZUGFeRD credit note 381 with e-invoice), customers with an
  account also get the link.

Site settings `commerce.invoice.*`: creditor name and address, payment term, footer (VAT number, bank, contact), own
template root path. With `commerce.invoice.qrBill` and an IBAN from CH/LI, unpaid invoice/prepayment orders in CHF or
EUR get a **QR bill payment part** on its own page (receipt + payment part, 210 × 105 mm, Swiss QR code with error
correction M and Swiss cross, rendered as SVG with `bacon/bacon-qr-code`, which ships with the TYPO3 core):

- QR-IBAN (institution id 30000–31999) → QR reference (27 digits from the order number, modulo 10 recursive),
- ordinary IBAN → ISO 11649 creditor reference (`RF…`).

### E-invoice: ZUGFeRD and XRechnung

With `commerce.invoice.eInvoice` and complete seller data (name, address, `commerce.invoice.vatId`, contact e-mail;
optional contact name and phone) every invoice is also available as

- **ZUGFeRD / Factur-X PDF** (`…/invoice/<token>.pdf`, account `…/account/<uid>.pdf`, order module – without
  e-invoice the same URL gives the plain PDF): the printed invoice as PDF/A-3B (dompdf, fonts embedded – Liberation Sans, metric-compatible with Arial and allowed by the QR bill
  style guide, bundled under SIL OFL) with the EN 16931 XML embedded as `factur-x.xml` (profile EN 16931). Sent as set in
  `commerce.invoice.send` (see above).
- **XRechnung 3.0** (CII XML, `….xml`, order module).

The XML is built with horstoeko/zugferd. EN 16931 works with net amounts: line net = row total − discount share − tax
share (gross shops), shipping and payment fee are document-level charges with their stored tax share, the tax per rate
is the stored one – lines, charges and tax add up exactly to the grand total. Credit memos are credit notes (381) with
their own lines and totals and a reference to the invoice (BT-25/26). Paid orders carry the amount as prepaid
(due 0). The buyer reference (BT-10) is the order number; a public-sector routing id (Leitweg-ID) is not collected.

## API (REST)

The shop API for ERPs and other systems runs on **its own TYPO3 site** (e.g. `https://api.example.com/`), so the
host can be protected on its own – firewall / IP allowlist, VPN, client certificates, own rate limits and logs.

- **Set-up:** a site with an empty root page and only the set `wapplersystems/commerce-api` (no templates). The
  middleware answers every request of that site as JSON – never a page, errors as `application/problem+json`
  (RFC 9457). Shop sites do not answer API paths. `commerce.api.enabled` switches the site off (503),
  `commerce.api.rateLimit` limits requests per minute and key (default 300, 429 above).
- **Keys:** records "API key" on the root level (administrators). The secret (`wsc_…`) is shown once after saving and
  stored as sha256 only; "generate a new secret" replaces it. Per key: **permissions** (`orders:read`,
  `orders:write`, `stock:write`, `prices:write`, `products:read`, `products:write`, plus own ones an extension adds
  to the TCA select `tx_wscommerce_apikey.scopes` for its endpoints, see `CollectApiRoutesEvent`), **stores**, allowed addresses
  (lines, CIDR / wildcards), valid until, disabled. Sent as `Authorization: Bearer wsc_…`. A missing permission is a
  403 naming it; a store the key may not see is a 403 in the path and a 404 for its orders (no hint they exist).
- **Paths:** `/v1/…` for a key with one store, `/v1/stores/{store}/…` to name the store (site identifier).
- **Writes** go through the same services as the backend (same transitions, locks, history, events and customer
  mails; the history names the key). `Idempotency-Key` header on POST/PUT/PATCH: the same request again within 24
  hours gets the stored answer (`Idempotent-Replayed: true`) instead of being done twice; the same key with another
  request is a 422.
- Amounts are decimal strings with two places, times ISO 8601.

| Endpoint | Permission | |
|---|---|---|
| `GET /v1/orders` | orders:read | filters `status`, `payment_status` (comma lists), `created_since`, `updated_since`; `limit` 1–200, `cursor` → `next_cursor` |
| `GET /v1/orders/{number}` | orders:read | addresses, methods, items (bundle group, gift), discounts, taxes, shipments |
| `POST /v1/orders/{number}/status` | orders:write | `{"field": "status"\|"payment_status", "value", "comment", "notify", "expected"}` – 422 not allowed, 409 if `expected` is outdated |
| `POST /v1/orders/{number}/shipments` | orders:write | `{"items": [{"id"\|"sku", "quantity"}], "carrier", "tracking", "notify"}`; without items: everything still open |
| `PATCH /v1/stock` | stock:write | `{"items": [{"sku", "quantity"} \| {"sku", "adjust"}]}` up to 1000 – the store's warehouse (the product's own stock without one) |
| `PATCH /v1/prices` | prices:write | `{"items": [{"sku", "price", "special_price", "special_from", "special_to", "scope": "global"\|"store"}]}` – only given fields change, `null` empties; `store` = the store price |
| `GET /v1/products`, `/v1/products/{sku}` | products:read | products of the store in the CSV import format plus `stores`, `translations`, `store_stock`; `updated_since`, `type`, `limit`, `cursor` |
| `PUT /v1/products/{sku}`, `PUT /v1/products` | products:write | the same format (batch up to 200); runs the CSV importer as the key's backend user into its product folder |

Batch writes handle every item on its own: the answer lists what was written and, in `errors`, the failed items with
their index; only when nothing could be written is it a 422. Stock and price writes flush the products' cached pages
and update the search index (stock only where availability flips between 0 and more). Product writes need
"Acts as backend user" and "Product folder" on the key – permissions and history are that user's.

## Webhooks

Shop events as signed POST requests to other systems (ERP, warehouse, chat): records "Webhook" on the root level
(administrators) with URL, events and stores (none = all).

- **Events:** `order.placed`, `order.status_changed`, `order.payment_status_changed`, `shipment.created`,
  `credit_memo.created`, `return.status_changed`, `product.stock_low`; `ping` from "Send test event".
- **Body:** `{"id": "evt_…", "type", "created_at", "store", "data"}` – order events carry the order in the format of
  `GET /v1/orders/{number}` (state after the change), status events also `from` / `to`.
- **Signature:** [Standard Webhooks](https://www.standardwebhooks.com/) – headers `webhook-id`, `webhook-timestamp`,
  `webhook-signature` (`v1,<base64 HMAC-SHA256 of "id.timestamp.body">`, key = the secret `whsec_…`); the libraries of
  standardwebhooks.com verify it. Receivers should also reject old timestamps and use `webhook-id` against duplicates.
- **Delivery:** the event is only queued in the request that caused it; `vendor/bin/typo3 wscommerce:webhooks:send`
  (scheduler or cron, every minute) sends. Any 2xx counts as delivered; otherwise retries after 1 min, 5 min, 30 min,
  2 h, 6 h, 12 h and 24 h, then "failed" (the webhook shows every delivery with answer; "Send again" queues it anew).
  `410 Gone` switches the webhook off. Redirects are not followed, only `http(s)://` URLs. Delivered entries are
  removed after 30 days, failed ones after 90 (`--keep-days`).

## Tests

PHPUnit with the TYPO3 testing framework (`require-dev`), run inside the ddev project the package lives in:

```bash
Build/Scripts/runTests.sh -s unit
Build/Scripts/runTests.sh -s functional     # own databases func_* on the ddev db service
Build/Scripts/runTests.sh -s functional --filter Webhook
```

The suites fail on deprecations, notices and warnings (also those of the core about this extension's TCA).

Functional tests extend `Tests/Functional/CommerceTestCase`: it creates the demo catalog of `wscommerce:demo` once per
test class (database snapshot, restored before every test) below a root page with the site `main`, and offers
`placeOrder()` (cart → checkout → OrderService like the shop), `frontendRequest()`, `backendUser('de')`,
`changeSiteSettings()` / `siteSettings()` / `siteLanguages()`, `writeSecondSite()` and `sentMails()` /
`mailSubjects()` (a recording mail transport, Bcc included). `Fixtures/product_types.csv` adds one product per type.

## Payment

Payment providers implement `PaymentProviderInterface` (DI tag `ws_commerce.payment_provider`: identifier, label,
availability). Built in: invoice, prepayment, cash on pickup (offline) and a simulated test provider. Every
registered provider appears in the payment method record's provider select.

**PayPal** (built in, provider `paypal`): PayPal Checkout through the Orders API v2. Create a REST app at
developer.paypal.com (*Apps & Credentials*; sandbox for tests with the generated sandbox buyer account) and set
`commerce.paypal.clientId`, `commerce.paypal.secret` (better `%env(PAYPAL_SECRET)%`) and `commerce.paypal.sandbox`
per site, then a payment method with provider "PayPal". Flow: the order is created at PayPal (amount, order number,
`PayPal-Request-Id` for idempotency), the customer approves on PayPal's page, on return the shop captures and checks
amount and currency of the capture before the order counts as paid. Webhooks (`<site base>_commerce/payment/webhook/paypal`)
need `commerce.paypal.webhookId` (the id PayPal shows for the webhook); PayPal verifies the signature, unverifiable
calls are refused. Subscribe to `PAYMENT.CAPTURE.COMPLETED`, `.DENIED`, `.PENDING`, `.REFUNDED`, `.REVERSED` and
`CHECKOUT.ORDER.APPROVED`. Without a webhook the return alone settles the payment. Credit memos refund online through
`/v2/payments/captures/{id}/refund` (partial refunds possible, see *Credit memos*, the request id goes along as
`custom_id`). With webhooks, a refund PayPal first reports as pending gets its final result on the credit memo;
without them check it in the PayPal account. Refunds made directly in the PayPal account and chargebacks
(`REVERSED`) are recorded on the order – see *Refunds reported by the provider* below.

Local payment methods PayPal processes – eps, Bancontact, BLIK, Przelewy24, iDEAL, MyBank – each become a payment
method of their own: provider "PayPal", *Payment methods at the provider* set to `eps` (`bancontact`, `blik`, `p24`,
`ideal`, `mybank`). The order then goes to PayPal with that payment source instead of the PayPal login, the customer
confirms at the bank, and PayPal completes the order on approval (no capture step). Account holder and country come
from the billing address, BLIK and Przelewy24 also get the e-mail. Set the currency condition (EUR; BLIK and
Przelewy24: PLN) and usually the country. Which methods work depends on the PayPal account (in the sandbox: eps,
Bancontact, BLIK, Przelewy24). The completion often arrives a moment after the customer is back – with webhooks the
order becomes paid by itself.

**Stripe** (built in, provider `stripe`): Stripe Checkout, the hosted payment page. Set `commerce.stripe.secretKey`
per site (better `%env(STRIPE_SECRET_KEY)%`; a `sk_test_…` key is test mode with test cards, `sk_live_…` is live),
then a payment method with provider "Stripe". Which methods the customer sees (cards, SEPA debit, Klarna, Apple Pay,
…) is chosen in the Stripe dashboard. To offer one of them as its own payment method in the shop, set *Stripe payment
methods* on the payment method to Stripe type names: a method "Wero" with `wero` (and the currency condition `EUR` –
Wero takes euros only) leads straight to Wero, a method "Credit card" with `card` only to cards; empty = every method
enabled in the dashboard. The shop sends them as `allowed_payment_method_types`. Flow: a Checkout Session is created for the order total as one line
(`Idempotency-Key` per transaction), the customer pays on Stripe's page, on return the shop reads the session and
checks amount and currency before the order counts as paid. A session that is complete but unpaid is a delayed method
(SEPA debit) and stays pending until the webhook brings the result – so delayed methods need the webhook.
Webhook endpoint `<site base>_commerce/payment/webhook/stripe` with its signing secret in
`commerce.stripe.webhookSecret` (`whsec_…`); the signature is checked locally over the body as sent, older than five
minutes or unsigned calls are refused. Events: `checkout.session.completed`, `.async_payment_succeeded`,
`.async_payment_failed`, `.expired`, `refund.created`, `refund.updated`, `refund.failed` (or the older
`charge.refund.updated`) and `charge.dispute.created`. Credit memos refund online through `/v1/refunds` (partial
refunds possible, the request id is the idempotency key and goes along in the refund's metadata). Refunds made in the
Stripe dashboard and disputes are recorded on the order – see *Refunds reported by the provider* below. Locally,
`stripe listen --events checkout.session.completed,refund.created,… --forward-to https://<site>/_commerce/payment/webhook/stripe`
forwards test webhooks without a public URL (since CLI 1.57 the events must be named) and prints the signing secret
to use; `STRIPE_API_KEY` with the test key spares `stripe login`.

**Mollie** (built in, provider `mollie`): Mollie Payments API v2 with its hosted checkout. Set `commerce.mollie.apiKey`
per site (better `%env(MOLLIE_API_KEY)%`; `test_…` = test mode, `live_…` = live), then a payment method with provider
"Mollie". *Payment methods at the provider* takes Mollie method ids: one (`ideal`) skips Mollie's selection screen,
several (`bancontact,eps`) limit it, empty = every method enabled in the Mollie dashboard. Flow: a payment is created for
the order total (`Idempotency-Key` per transaction) with the return, cancel and webhook URL; on return the shop reads
the payment and checks amount and currency. Mollie's webhook (`<site base>_commerce/payment/webhook/mollie`, sent with
every payment – it must be reachable from the internet, so locally only with a tunnel) posts nothing but the payment
id, without status or signature: the shop reads the payment with its own key, including refunds and chargebacks, and
records every state it finds once (event ids `<id>:<status>`); an id unknown to the account is answered with 200, an
unreachable API with an error, so Mollie delivers again. Authorized, pending and open bank-transfer payments count as
on their way for `wscommerce:payment:expire`. Credit memos refund online through `/v2/payments/{id}/refunds`
(partial refunds possible, request id as idempotency key and in the refund's metadata); refunds made in the Mollie
dashboard and chargebacks are recorded on the order.

**Listing the payment methods** (footer, info page): `{commerce:paymentMethods()}` returns the visible payment
methods of the site's storage folders in the page's language – `uid`, `title`, `description`, `provider` – without
those whose provider cannot take a payment here (PayPal, Stripe or Mollie without access data, a provider that does not take
the shop currency). Limits only the checkout knows (countries, shipping methods, order total, customer groups) do not
hide a method: the list says what the shop accepts at all.

```html
<html xmlns:commerce="http://typo3.org/ns/WapplerSystems/Commerce/ViewHelpers" data-namespace-typo3-fluid="true">
<f:variable name="paymentMethods" value="{commerce:paymentMethods()}" />
<ul><f:for each="{paymentMethods}" as="method"><li>{method.title}</li></f:for></ul>
```

**Online providers** implement `OnlinePaymentProviderInterface` – usually in a package of their own:

1. `start(PaymentRequest)`: create the payment at the provider and answer with `PaymentResult::redirect($url,
   $providerReference)`. The request carries amount, currency, order number, e-mail, language and the URLs
   `<site base>_commerce/payment/return/<order token>`, `…/cancel/<order token>` and `…/webhook/<provider>`.
2. The customer pays or cancels and comes back; `verify()` asks the provider for the real status.
3. The provider calls the webhook; `parseWebhook()` checks the signature and names reference and status.
4. Optional: `RefundingProviderInterface` (`canRefund()`, `refund()` → `RefundResult::refunded/pending/failed`) makes
   the provider available for online credit memos. `refund()` must be idempotent per request id.
5. Optional: refund and chargeback events – `parseWebhook()` returns a `WebhookNotification` with a `RefundNotice`
   (refund id, status, amount, currency, reversal, the shop's request id if the shop started it, creation time) and
   the sale's reference.

**Refunds reported by the provider** (`RefundNoticeHandler`):

- The result of a pending refund of the shop: the refund row and the credit memo become refunded or failed; a
  failed one is noted in the order history ("pay it back by hand") and the amount can be refunded online again.
- A refund made in the provider's account, or a chargeback: the shop gets a refund row – later online refunds
  cannot exceed what is left – and a note in the order history. No credit memo is created (the merchant decides
  whether the invoice must be corrected); everything refunded → payment status "refunded".
- The shop's own refund can be reported before its credit memo is stored (the refund is requested inside that
  database transaction). Within 15 minutes the webhook then answers 503 and the provider delivers again; later it is
  recorded as a refund without credit memo, with a note to check the credit memos.

`PaymentService` keeps one transaction row per attempt (`tx_wscommerce_payment_transaction`) and finishes it once
with a conditional UPDATE – return and webhook arriving at the same time book the payment once; a late "failed"
after "paid" changes nothing; a payment that arrives after the customer canceled is still booked. Webhook events are
stored with a unique event id (`tx_wscommerce_payment_event`) and processed once. The order's payment status changes
through `OrderWorkflow::changeBySystem()` (lock, allowed transitions, history, events, payment mail, downloads).

The order is stored before the payment. The confirmation page shows paid / being checked / not completed, with
"pay now" for a new attempt (`POST …/retry/<order token>`, same origin only; an open attempt is checked first).
`wscommerce:payment:expire --hours=24` (scheduler, hourly) cancels unpaid online orders – stock and coupon uses go back.
Each order is checked with the provider first: paid meanwhile (a webhook got lost) makes it paid, a payment still on
its way (SEPA debit, a PayPal capture under review) keeps it; if the provider cannot be reached, the next run asks again.

**Test provider:** `$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['ws_commerce']['testPaymentProvider'] = true` (never in
production) offers a payment method with provider "test": a simulated hosted payment page
(`…/payment/test/<reference>`) to pay, pay without return (signed webhook only), fail or cancel.
`TestProvider::refundWebhookRequest()` builds signed refund/chargeback webhooks for tests.

Tables: payment methods (TCA: provider, fee fixed/percent, min/max order total, currencies, billing countries,
customer groups), payment transactions (one row per authorize/capture/sale/refund) and webhook events with
`UNIQUE (provider, event_id)` so duplicate deliveries are processed once. API credentials belong in site
settings or environment variables, never in records.

## Events (PSR-14)

Register listeners with `#[AsEventListener]`. Namespace prefix `WapplerSystems\Commerce\`.

| Event | When | What a listener can do |
|---|---|---|
| `Pricing\Event\ModifyCalculatedPriceEvent` | every unit price (list, detail, cart, checkout) | replace the price result (ERP prices) |
| `Pricing\Event\CollectPriceGroupsEvent` | building the price and search index | add customer groups your price listener prices differently, so listings and filters show them their price |
| `Pricing\Event\ModifyDisplayPriceEvent` | listing / "from" price / price index | change or remove the shown price (e.g. leave free trial variants out of the "from" price) |
| `Catalog\Event\ModifyCatalogQueryEvent` | product listing query (count and page) | add conditions or joins (alias `p`) |
| `Cart\Event\CartChangedEvent` | add, update, remove, merge on login | react (tracking, ERP reservation) |
| `Promotion\Event\ModifyCartDiscountEvent` | result of the cart rules | add/remove discounts, free shipping |
| `Checkout\Event\ModifyShippingMethodsEvent` | shipping methods with costs | remove, reprice, sort |
| `Checkout\Event\ModifyPaymentMethodsEvent` | payment methods with fees | remove (e.g. invoice for new customers), change fees |
| `Checkout\Event\AfterCheckoutCalculatedEvent` | finished calculation | read only (logging, tracking) |
| `Order\Event\BeforeOrderPlacedEvent` | before the order transaction | `refuse()` with a reason (a label key below `checkout.error.cart.` or the text as it is), `addFields()` for own order columns, `addItemFields()` for own order item columns |
| `Order\Event\ResolveCustomerOrderScopeEvent` | account orders, invoices, downloads | orders per company instead of per fe_users account |
| `Checkout\Event\CollectLockedCheckoutValuesEvent` | checkout display, validation, order | lock values (account data from an ERP): read-only, enforced on the server |
| `Order\Event\OrderPlacedEvent` | order committed, before payment and mails | ERP export, notifications |
| `Order\Event\AfterStockBookedEvent` | after the commit | remaining stock, sold out, low stock |
| `Order\Event\OrderStatusChangedEvent` | status change (module, API) | follow-up actions |
| `Order\Event\PaymentStatusChangedEvent` | payment status change | follow-up actions (downloads use it) |
| `Order\Event\BeforeOrderMailSentEvent` | before every shop mail | change recipients, BCC, attachments (`$event->email` is the FluidEmail), `skip()` |
| `Invoice\Event\ModifyInvoiceVariablesEvent` | before the invoice is rendered | add/change template variables, remove the QR bill |
| `Download\Event\DownloadsReleasedEvent` | new download purchases after payment | licence keys, ERP |
| `Product\Event\ProductValuesChangedEvent` | attribute values saved | reindex |
| `Refund\Event\CreditMemoCreatedEvent` | credit memo created (after the commit) | refund at the payment provider, ERP |
| `Api\Event\CollectApiRoutesEvent` | every API request | own endpoints below `/v1/` with the shop's keys, IP allowlist, rate limit and Idempotency-Key |
| `Controller\Backend\Event\ModifyOrderModuleViewEvent` | list and order page of Shop › Orders | extra list columns and panels (e.g. ERP transfer state with a "send again" button) |
| `Returns\Event\ReturnStatusChangedEvent` | return requested, approved, rejected, completed | return label, warehouse, ERP |

A refusal reason of `BeforeOrderPlacedEvent` is shown on the checkout page: translated if
`checkout.error.cart.<reason>` exists in the extension's labels, otherwise as given. Public services for project code (besides the form factories, finishers and validators):
`CheckoutCalculator`, `OrderService`, `OrderRepository`, `OrderWorkflow`, `DownloadService`, `PriceCalculator`,
`CatalogRepository`, `PriceRuleRepository`, `CouponUsageService`, `InvoiceRenderer`, `ZugferdPdfGenerator`,
`CreditMemoService`, `CreditMemoRepository`, `NumberRangeService`, `ReturnService`, `ReturnRepository`.

## ERP and other integrations: asynchronous messages

Besides the PSR-14 events (synchronous, inside the request), the shop puts messages on the TYPO3 message bus (Symfony
Messenger) after the commit: `Message\OrderPlacedMessage`, `Message\OrderStatusChangedMessage` (status and payment
status, also from payment providers and the scheduler), `Message\StockChangedMessage`,
`Message\CreditMemoCreatedMessage` and `Message\ReturnStatusChangedMessage`. They carry ids – a handler
loads the current order with `OrderRepository` when it runs.

```php
#[\Symfony\Component\Messenger\Attribute\AsMessageHandler]
final readonly class ExportOrderToErp
{
    public function __construct(private \WapplerSystems\Commerce\Order\OrderRepository $orders, private ErpClient $erp) {}

    public function __invoke(\WapplerSystems\Commerce\Message\OrderPlacedMessage $message): void
    {
        $order = $this->orders->findByUid($message->orderUid);
        $this->erp->createOrder($order, $this->orders->findItems($message->orderUid)); // an exception = retry by the worker
    }
}
```

By default messages are handled synchronously. Route them to the database queue so the checkout never waits for the
ERP (measured with a 2-second handler: placing the order 2.3 s synchronously, 0.3 s with the queue):

```php
// config/system/additional.php
$GLOBALS['TYPO3_CONF_VARS']['SYS']['messenger']['routing']['WapplerSystems\Commerce\Message\*'] = 'doctrine';
```
and run a worker (systemd, supervisor or a cron with `--time-limit`): `vendor/bin/typo3 messenger:consume doctrine`.
A failing synchronous handler is logged and never breaks the checkout or a backend action. A built-in handler logs
every message (debug), so the bus works without own handlers.

## Product import and export (CSV)

Magento's catalog import: the products of a folder as one CSV file – download it, edit it in a spreadsheet, upload
it again. In the backend: **Shop > Import/Export** (folder chosen in the page tree; "check only" is preselected and
lists every problem with its line). On the command line, e.g. for nightly ERP feeds:

```bash
vendor/bin/typo3 wscommerce:product:export --pid=<folder> products.csv
vendor/bin/typo3 wscommerce:product:import --pid=<folder> products.csv --dry-run
vendor/bin/typo3 wscommerce:product:import --pid=<folder> products.csv [--category-pid=<folder>] [--behavior=delete]
```

- **Rows and columns:** a header row; one row per product, matched by `sku` in the folder (new SKUs are created).
  Fixed columns: `product_type`, `title`, `slug`, `price`, `special_price`, `tax_class`, `stock`, `backorders`,
  `weight`, `length`, `width`, `height`, `request_only`, `price_type`, `sites`, `hidden`, `visibility` (1–4), `msrp`, `short_description`,
  `description` (HTML of the rich text fields), `meta_title`, `meta_description`, `attribute_set` (title),
  `parent_sku`, `categories`, `images`, `related_skus`, `upsell_skus`, `crosssell_skus`, `grouped_skus`,
  `tier_prices`. Every other column is an attribute code. `;` or `,` as delimiter (detected), UTF-8.
- **Cells:** empty = unchanged, `__EMPTY__` = clear. Lists are separated by `|`. Select attributes use the option
  labels of the default language; dates `YYYY-MM-DD`; yes/no `1`/`0`.
- **Relations:** categories as paths (`Clothing/Shirts`; missing categories are created in `--category-pid`, like
  Magento), images as FAL identifiers (`1:/products/shirt.jpg`, they must exist), links as SKU lists, grouped parts
  `SKU:quantity`, tier prices `quantity:price` with `%` (discount in percent), `@customer group` and `#store`, e.g.
  `10:9.50|50:5%@Retailers#ch`. Lists that are given replace the existing ones.
- **Store and language rows:** a row with `store` (site identifier) sets the store price (`price`, `special_price`;
  `price` `__EMPTY__` removes it) and values of attributes with "value per store"; a row with `language`
  (sys_language_uid) the translated `title`, `slug`, descriptions and SEO fields (the translation is created if
  missing) and translatable values.
  Other columns in such rows are refused – they are the same everywhere.
- **Processing:** products first, then parents, links and tier prices (so a file can reference SKUs further down),
  then values, store rows and language rows. Records go through the DataHandler as the current user (permissions,
  history, slugs, reference index, caches), values through `ProductValueService` (attribute set, validation, value
  history, reindex). A row with a problem – unknown option, attribute set or SKU, invalid number, duplicate SKU – is
  skipped completely and reported with its line; the other rows are imported. `--behavior=delete` deletes the listed
  SKUs.
- **Not in the file:** bundle options, custom options and download links (edit them in the product). The export
  guards cells against spreadsheet formulas with a leading `'`, which the import removes again.

Services for own feeds: `ImportExport\ProductImporter::import($file, $pid, $dryRun, $behavior)` and
`ImportExport\ProductExporter::export($pid, $stream)` (public).

## Magento 2 sample data ("Luma")

`wscommerce:magento:sample` imports the Magento 2 sample data – about 2000 products (configurable clothing with size
and colour, simple gear, a bundle, a grouped product, training video downloads), 725 images, attributes with options
and colour swatches, attribute sets, categories, related / up-sell / cross-sell links, 500 reviews, a catalog rule
and four cart rules (one with coupon `H20`), the Michigan sales tax, flat rate and table rate shipping (order value
steps, own steps for Alaska and Hawaii), check / money order, the sample customer `roni_cost@example.com` with
address and wish list, and her two orders (one refunded). The data is not part of the extension (OSL 3.0 / AFL 3.0,
size); get it first:

```bash
git clone --depth 1 https://github.com/magento/magento2-sample-data.git /path/to/magento2-sample-data
# new English store: root page, a page per category, product / cart / checkout / account / search page, site (USD, USA)
vendor/bin/typo3 wscommerce:magento:sample /path/to/magento2-sample-data --create-site=luma \
  --base=https://luma.example.com/ --sets=my/theme-set --download-storage=2
# or into a folder of an existing store
vendor/bin/typo3 wscommerce:magento:sample /path/to/magento2-sample-data --folder=123 --site=main
```

Products go through the CSV import (`ProductImporter`), so they are validated and indexed like any import; Magento's
export rows (`additional_attributes`, `configurable_variations`, `base_image` …) are converted by
`Magento\MagentoSampleImporter`, rule conditions by `Magento\MagentoRuleConverter` (Magento's condition JSON →
the shop's condition trees). Categories get their products also in the parent categories (Magento "anchor"). An
attribute that already exists with another type gets its own code (e.g. `material_1`); the command lists such
problems at the end. A run takes a few minutes.

## Product reviews

With `commerce.reviews.enabled` the detail page shows the reviews (average, distribution, list with "verified
purchase" and the shop's answer) and a "Write a review" block; listings show the stars. Who may write:
`commerce.reviews.who` – `buyers` (default: customers who bought the product in an order that was not canceled),
`customers` (any logged-in customer) or `everyone` (guests with name field and the fork's spam protection). One review
per customer and product.

- **Form**: EXT:form (`Review.form.yaml`, site setting `commerce.forms.review`), finisher `CommerceSaveReview`. It
  differs per visitor, so the detail page stays fully cached and only holds a slot: `review-form.js` loads the form
  (page type `1797440`, `lib.commerceReviewForm`, product as `tx_wscommerce_reviewform[product]`) when the reviews come
  into view, sends it in the background (errors come back in place, on success the page reloads at `#reviews` with
  the thank-you note) and loads the form's own scripts (spam shield, conditions). Without JavaScript a link opens the
  form as a page of its own. A theme that embeds `lib.commerceReviewForm` itself (data `product`) still works.
- **Languages**: reviews are not translated – every language shows all of them, those written in the visitor's
  language first (field `language` of the review); average and distribution count all.
- **Moderation** (`commerce.reviews.moderation`, default on): new reviews stay hidden until approved – in the product,
  tab *Reviews* (switch "approved", the shop's answer), or in the list module. `commerce.reviews.notify` mails the shop.
- **Figures**: average and count of the approved reviews are kept on the product (`rating_average`, `rating_count`,
  also on its translations) – recalculated on every approval, change, deletion (DataHandler) and new review, together
  with flushing the product's pages.
- **Structured data**: `aggregateRating` and the latest reviews in the product's JSON-LD (stars in search results).

## Price index (performance)

Listings do not price products on every request. `tx_wscommerce_price_index` holds per product, store and customer
group with own prices (0 = guests) what a card shows: display price ("from" price of configurable products and
bundles, with special prices, tier prices from 1 piece and catalog rules), availability, swatches, number of variants
(Magento: `catalog_product_index_price`). A listing reads it in one query; its card images in two more.
Measured with the Magento sample data (11 configurable jackets, 15 variants each, page cache empty): 924 → 122
queries, 534 → 169 ms.

- **Changes** reach the index at once: saving a product, variant, tier price or value, the REST API, orders that sell
  the last piece, cancellations and credit memos that restock (`SearchIndexQueue` removes the rows, the
  `ReindexProductsMessage` recomputes them – synchronously, or by the worker when the shop messages go to a queue).
  Global changes (price rules, attributes, categories) empty the index.
- **A product without a row** – new, after a global change, not yet indexed – is priced live like before: slower,
  never wrong. A row is also used only until `valid_until`, the next moment its values change by time (special price
  from / to, start / end time of the product or a variant, start / end of a catalog rule).
- **Scheduler, every minute:** `vendor/bin/typo3 wscommerce:price:index` recomputes the rows that ran out (and updates
  search index and cached pages of these products) and fills missing rows in portions (`--limit`, default 500).
  `--rebuild` recomputes everything, `--product=1,2` single products.
- Cached pages expire at the next special price, rule or product start / end time; listings are flushed when a
  product changes. The detail page and the cart always price live (variant table, quantities, options).

## Cache warmup

After the page cache was emptied – deploy, import, `cache:flush`, a nightly reset – the first visitor of every page
waits for its rendering. `vendor/bin/typo3 wscommerce:warmup` fetches every page once over HTTP, the way a visitor
without login opens it, so the cache is full before visitors come:

- **What:** every standard page below the site root (folders, shortcuts and links are walked through, mount points
  are not) and the detail page of every product with a page of its own (no variants, not "not visible individually"),
  in each enabled language – there only translated pages and products. Hidden, timed-out and group-restricted pages
  and products are left out, and everything below a page a visitor cannot reach. Cart, checkout, account and the bare
  detail page are skipped: they depend on the visitor, a cached copy would never be served.
- **Options:** `--site=main`, `--language=1`, `--no-products`, `--concurrency=4` (requests at the same time – a cold
  page costs a full rendering, so keep it low), `--limit`, `--dry-run` (list the URLs), `-v` (every URL with status
  and time, the slowest five).
- **Exit code 1** when a URL answered with 4xx/5xx or not at all, listed at the end – so a cron job reports pages that
  fail for visitors too. Redirects are not followed.
- The server must reach its own public address (DNS and certificate as from outside). Product list pages beyond the
  first and filter combinations are not fetched.
- Run it right after whatever empties the cache: `vendor/bin/typo3 cache:flush && vendor/bin/typo3 wscommerce:warmup`.
  Measured on the demo shop (252 URLs, three languages): 51 s with an empty cache, 7.6 s when everything is cached.

## Product search (Meilisearch)

Content element **Product search** (`wscommerce_productsearch`, not in the page cache): text search with typo tolerance, filters
(facets) for every attribute flagged *filterable*, sorting (recommended, relevance, price up/down, name, newest), pages.
Folders and categories as in the product list. Site settings `commerce.search.*`: `enabled`, URL and API key (empty:
those of ws_meilisearch, `meilisearch.url` / `meilisearch.apiKey`), index prefix, product folders.

- **Index** per site and language (`<prefix>products_<site>_<language id>`): title, SKUs (incl. variants), type,
  folder, categories, start/end time, availability, the display price per customer group with own prices
  (`price_g0` for everybody, `price_g<uid>` for groups with tier prices or catalog rules), and the attributes flagged
  filterable / searchable / sortable (`a_<code>`; options as labels in the index language, a configurable product with
  the values of all variants). Settings follow the attribute flags.
- **Only ids and counts** come from Meilisearch: cards, prices and stock are read from the database (always current).
  Facets are disjunctive (other values of an active facet keep their counts); start/end times are filtered at query
  time. If Meilisearch is unreachable, the product list of the same folders is shown.
- **Updates** run as `Search\Message\ReindexProductsMessage` on the message bus – asynchronous with the queue routing
  of the shop messages: saving products, tier prices (those products), price rules, attributes, options, categories
  (everything), attribute values via the service, orders and cancellations (availability).
- `vendor/bin/typo3 wscommerce:search:index [--site=…] [--product=1,2] [--settings]`: full rebuild into a second index,
  swapped with the live one (no gap) – nightly in the scheduler, and after changing attribute flags. `--settings` only
  sends the index settings (after changing synonyms or stop words), no documents. One rebuild per site at a time
  (`Search\RebuildGuard`, a non-blocking lock across CLI and web requests): a second one – the nightly task while an
  editor saves a category, two saves at once without queue routing – only marks the site and returns, the running
  rebuild builds once more and takes the changes; product updates during a rebuild mark it the same way.
- **Synonyms and stop words** (site settings `commerce.search.synonyms` / `commerce.search.stopWords`, multi-line):
  synonyms one rule per line – `Grinder, Handmühle, Kaffeemühle` (all mean the same) or `Barista => Profi, Gastro`
  (one way); stop words separated by comma or line break. A line starting with a language code (`en: mug, cup`) only
  applies to that language's index; `#` starts a comment. Synonyms match whole words of the products: `Mühle` does not
  reach `Handmühle`, list the compound itself.
- **Category facet**: the categories of the hits with counts, disjunctive (`c[]`); the plugin's own categories are the
  frame and not offered, so the facet shows their sub categories and neighbours.
- **Price range** (`pmin` / `pmax`): filters the customer's price (the same price field as the sorting); the inputs show
  the lowest and highest price of the hits without the price limits as placeholders.
- **Category page** (switch *Category page* in the element): the element lists its folders and categories without
  the text field – the layered navigation of a category page. Filter groups fold; select attributes whose options all
  carry a swatch show round colour fields instead of check boxes; options keep their backend order. Above the cards
  the current selection stands as removable chips ("Now shopping by") with *Reset filters*, next to the count and the
  sort order. The results stand outside the search form (the cards carry their own forms; forms must not nest) – the
  sort select joins it via `form="…"`.
- **Result cache** (`ws_commerce_search`, group `pages`): a search answered by Meilisearch is kept as rendered HTML
  with the assets its templates registered, per site, language, element, plugin settings, all search arguments and
  customer groups (prices). The entries carry the tags of the cached listings, so whatever flushes those – saving
  products or price rules, the price index, orders, refunds, the API – flushes them too; the indexer empties the cache
  after every write to Meilisearch, lifetime at most one hour. The database fallback is not cached. Default backend is
  the database: run the database compare after the update (`vendor/bin/typo3 extension:setup` without `-e`) – until
  then the search runs uncached and logs a warning. Larger stores point it to Redis in `config/system/settings.php`
  (`['SYS']['caching']['cacheConfigurations']['ws_commerce_search']['backend']`, own Redis database).
- **Suggestions while typing**: `GET <site base>_commerce/search/suggest?q=…&language=…` (middleware, no page
  rendering, from two characters) answers with up to six products (title, link, customer's price) and the three
  categories with the most hits. `search.js` shows them as ARIA combobox (arrow keys, Enter, Escape, the number is
  announced); a category narrows the search. Without JavaScript the plain search field stays.

## TYPO3 v14 pitfalls found while building the schema

- Never name an index `parent`: the core adds `INDEX parent (pid)` to every TCA table → permanent diff.
- TCA `type => group` generates `longtext`; relation columns that need an index are declared as `int` in
  `ext_tables.sql`.
- `ORDER BY` inside `foreign_table_where` breaks the query (the core appends further conditions).
- A `displayCond` on a field set by `foreign_match_fields` hides it on new inline children — use
  `overrideChildTca` on the inline field instead.
- `nullable` alone is not enough: new records start with NULL only with `'default' => null`, otherwise an empty
  field is saved as `0`.
- `itemsProcFunc` items carry LLL keys; sort with `sortItems` (after translation). `itemsProcFunc` classes must
  be public services.

## License

GPL-2.0-or-later
