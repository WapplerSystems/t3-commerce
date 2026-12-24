#
# Static product attributes are real columns: checkout, sorting and stock need them fast and typed.
# Base columns (uid, pid, language, enable fields, ...) are generated from TCA.
# Do not name an index "parent": TYPO3 adds INDEX parent (pid) to every TCA table itself.
#
CREATE TABLE tx_wscommerce_domain_model_product (
	# 1 not individually, 2 catalog, 3 search, 4 catalog and search (Product\Visibility, Magento's values)
	visibility smallint(5) unsigned DEFAULT '4' NOT NULL,
	# manufacturer's suggested retail price (UVP / MSRP), shown as comparison when the price is lower
	msrp decimal(12,4) DEFAULT NULL,
	# texts: shown on the detail page (description), in listings and above the price (short_description); SEO
	short_description text,
	description mediumtext,
	meta_title varchar(255) DEFAULT '' NOT NULL,
	meta_description text,
	# approved reviews: average (1–5) and number, kept by ReviewRepository::recalculate()
	rating_average decimal(3,2) DEFAULT '0.00' NOT NULL,
	rating_count int(11) unsigned DEFAULT '0' NOT NULL,
	reviews int(11) unsigned DEFAULT '0' NOT NULL,
	# explicit: with an itemsProcFunc the core cannot derive the length and would make it longtext
	product_type varchar(255) DEFAULT 'simple' NOT NULL,
	sku varchar(64) DEFAULT '' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	special_price decimal(12,4) DEFAULT NULL,
	# special price only in this period (timestamps, 0 = open); also for a store's special price
	special_from int(11) unsigned DEFAULT '0' NOT NULL,
	special_to int(11) unsigned DEFAULT '0' NOT NULL,
	stock int(11) DEFAULT '0' NOT NULL,
	# quantity limits per cart line (0 = none / 1); a variant without own values uses its parent's
	min_sale_qty int(11) unsigned DEFAULT '0' NOT NULL,
	max_sale_qty int(11) unsigned DEFAULT '0' NOT NULL,
	qty_increments int(11) unsigned DEFAULT '0' NOT NULL,
	# may be ordered when the stock is used up (stock goes below 0, "available with delivery time")
	backorders smallint(5) unsigned DEFAULT '0' NOT NULL,
	# 0 = no stock is kept (licences, vouchers, courses): always available, nothing booked, no stock shown
	manage_stock smallint(5) unsigned DEFAULT '1' NOT NULL,
	weight decimal(12,4) DEFAULT '0.0000' NOT NULL,
	# price on request: no price shown, cannot be ordered directly – only through a quote request
	request_only smallint(5) unsigned DEFAULT '0' NOT NULL,
	# dimensions of one piece as shipped (packaging) in cm; 0 = unknown, see Shipping\Shipment
	length decimal(10,2) DEFAULT '0.00' NOT NULL,
	width decimal(10,2) DEFAULT '0.00' NOT NULL,
	height decimal(10,2) DEFAULT '0.00' NOT NULL,
	# bundle only: dynamic = sum of the chosen selections, fixed = own price plus selection surcharges
	price_type varchar(16) DEFAULT 'dynamic' NOT NULL,
	# rate per country in tx_wscommerce_domain_model_taxrate
	tax_class varchar(32) DEFAULT 'standard' NOT NULL,
	# explicit: TCA type=group would generate longtext, which cannot be indexed without a permanent diff
	parent int(11) unsigned DEFAULT '0' NOT NULL,
	# stores (site identifiers, CSV) the product is sold in, empty = all (Magento "product in websites");
	# variants follow their parent
	sites varchar(255) DEFAULT '' NOT NULL,
	KEY sku (sku),
	KEY parent_product (parent)
);

#
# EAV value tables. The schema is FIXED on purpose: a new attribute is a new row, never a new
# column or table. Anything created at runtime in the default connection is proposed for
# removal (zzz_deleted_) by the TYPO3 database analyzer. No foreign keys either; cleanup on
# delete happens in code. language = sys_language_uid, 0 is the fallback for all languages.
# site = store (site identifier) of a store value, '' = all stores (attributes with "value per store").
#
CREATE TABLE tx_wscommerce_product_value_varchar (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	value varchar(255) DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_site_language (product,attribute,site,language),
	KEY attribute_value (attribute,value(64))
);

CREATE TABLE tx_wscommerce_product_value_int (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	value int(11) DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_site_language (product,attribute,site,language),
	KEY attribute_value (attribute,value)
);

CREATE TABLE tx_wscommerce_product_value_decimal (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	value decimal(20,6) DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_site_language (product,attribute,site,language),
	KEY attribute_value (attribute,value)
);

CREATE TABLE tx_wscommerce_product_value_text (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	value mediumtext,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_site_language (product,attribute,site,language)
);

CREATE TABLE tx_wscommerce_product_value_datetime (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	value datetime DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_site_language (product,attribute,site,language),
	KEY attribute_value (attribute,value)
);

#
# select / multiselect: one row per chosen option instead of Magento's comma-separated IDs,
# so options stay indexable and countable. Options are language-independent (labels are translated).
#
CREATE TABLE tx_wscommerce_product_value_option (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	option_uid int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	sorting int(11) DEFAULT '0' NOT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_site_option (product,attribute,site,option_uid),
	KEY attribute_option (attribute,option_uid)
);

#
# Product links (Magento catalog_product_link): one table for all link types.
# link_type: related, upsell, crosssell, grouped. default_qty is only used by grouped products.
# Relation columns are declared explicitly so they are int and indexable (TCA "group" would be longtext).
#
CREATE TABLE tx_wscommerce_domain_model_productlink (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	link_type varchar(16) DEFAULT '' NOT NULL,
	linked_product int(11) unsigned DEFAULT '0' NOT NULL,
	default_qty decimal(12,4) DEFAULT '1.0000' NOT NULL,
	KEY product_type (product,link_type),
	KEY linked_product (linked_product)
);

#
# Bundle products: options (what the customer chooses) and selections (which products can be chosen).
#
CREATE TABLE tx_wscommerce_domain_model_bundleoption (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	KEY product (product)
);

CREATE TABLE tx_wscommerce_domain_model_bundleselection (
	bundle_option int(11) unsigned DEFAULT '0' NOT NULL,
	selection_product int(11) unsigned DEFAULT '0' NOT NULL,
	default_qty decimal(12,4) DEFAULT '1.0000' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	KEY bundle_option (bundle_option),
	KEY selection_product (selection_product)
);

#
# Downloadable products: files that are released after payment.
#
CREATE TABLE tx_wscommerce_domain_model_downloadablelink (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	KEY product (product)
);

# Runtime table, no TCA: one row per purchased download link, created when the order is paid.
# The token is the only thing in the URL; only its sha256 is stored (token column), a new link means a new token.
# status: active | revoked (order canceled, payment refunded)
CREATE TABLE tx_wscommerce_downloadable_purchase (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	title varchar(255) DEFAULT '' NOT NULL,
	last_download int(11) unsigned DEFAULT '0' NOT NULL,
	order_item int(11) unsigned DEFAULT '0' NOT NULL,
	link int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	customer int(11) unsigned DEFAULT '0' NOT NULL,
	token char(64) DEFAULT '' NOT NULL,
	status varchar(16) DEFAULT 'pending' NOT NULL,
	downloads_used int(11) unsigned DEFAULT '0' NOT NULL,
	max_downloads int(11) unsigned DEFAULT '0' NOT NULL,
	expires_at int(11) unsigned DEFAULT '0' NOT NULL,
	# expiry counted from the first download (commerce.downloads.expiryStart = firstDownload): days, expires_at set then
	valid_days int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY token (token),
	KEY order_item (order_item),
	KEY order_uid (order_uid),
	KEY customer (customer)
);

#
# Custom options per product (Magento "Customizable Options"): engraving text, length with surcharge, ...
# Not attributes: they belong to one product and carry a price.
#
CREATE TABLE tx_wscommerce_domain_model_customoption (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	KEY product (product)
);

CREATE TABLE tx_wscommerce_domain_model_customoptionvalue (
	custom_option int(11) unsigned DEFAULT '0' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	KEY custom_option (custom_option)
);

#
# Stocks (warehouses) per store and the quantity of a product in each (simplified Magento MSI). A site without a
# stock uses product.stock. stock_items on the product counts the inline children.
#
CREATE TABLE tx_wscommerce_domain_model_stock (
	sites varchar(255) DEFAULT '' NOT NULL
);

CREATE TABLE tx_wscommerce_domain_model_stockitem (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	stock int(11) unsigned DEFAULT '0' NOT NULL,
	qty int(11) DEFAULT '0' NOT NULL,
	KEY product_stock (product,stock)
);

#
# Price of a product in one store (site): replaces base and special price there (Magento price scope "website").
#
CREATE TABLE tx_wscommerce_domain_model_siteprice (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	special_price decimal(12,4) DEFAULT NULL,
	KEY product_site (product,site)
);

#
# Tier prices and customer group prices. customer_group 0 = all customers.
#
CREATE TABLE tx_wscommerce_domain_model_tierprice (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	customer_group int(11) unsigned DEFAULT '0' NOT NULL,
	# store (site identifier) the tier applies in, '' = all stores
	site varchar(255) DEFAULT '' NOT NULL,
	min_qty decimal(12,4) DEFAULT '1.0000' NOT NULL,
	value decimal(12,4) DEFAULT '0.0000' NOT NULL,
	KEY product_group_qty (product,customer_group,min_qty)
);

#
# Payment methods (TCA). The provider column names a registered PaymentProviderInterface implementation.
# API keys never go here: they live in site settings / environment variables.
#
CREATE TABLE tx_wscommerce_domain_model_paymentmethod (
	provider varchar(64) DEFAULT 'invoice' NOT NULL,
	fee decimal(12,4) DEFAULT '0.0000' NOT NULL,
	min_order_total decimal(12,4) DEFAULT NULL,
	max_order_total decimal(12,4) DEFAULT NULL,
	# only together with these shipping methods (CSV of uids), empty = all; set = not for orders without shipping
	shipping_methods text
);

#
# Payment transactions, runtime table without TCA. One row per provider operation
# (authorize, capture, sale, refund). order_uid references the order table (added with the checkout).
#
CREATE TABLE tx_wscommerce_payment_transaction (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	payment_method int(11) unsigned DEFAULT '0' NOT NULL,
	provider varchar(64) DEFAULT '' NOT NULL,
	transaction_type varchar(16) DEFAULT 'sale' NOT NULL,
	status varchar(16) DEFAULT 'pending' NOT NULL,
	amount decimal(12,4) DEFAULT '0.0000' NOT NULL,
	currency char(3) DEFAULT '' NOT NULL,
	reference varchar(255) DEFAULT '' NOT NULL,
	parent_transaction int(11) unsigned DEFAULT '0' NOT NULL,
	error_message text,
	payload mediumtext,
	PRIMARY KEY (uid),
	KEY order_uid (order_uid),
	KEY provider_reference (provider,reference(100))
);

#
# Incoming webhook events. The UNIQUE key makes processing idempotent: providers deliver the same
# event more than once, the second insert fails and the event is skipped.
#
CREATE TABLE tx_wscommerce_payment_event (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	provider varchar(64) DEFAULT '' NOT NULL,
	event_id varchar(191) DEFAULT '' NOT NULL,
	event_type varchar(64) DEFAULT '' NOT NULL,
	transaction_uid int(11) unsigned DEFAULT '0' NOT NULL,
	processed_at int(11) unsigned DEFAULT '0' NOT NULL,
	error_message text,
	payload mediumtext,
	PRIMARY KEY (uid),
	UNIQUE KEY provider_event (provider,event_id),
	KEY transaction_uid (transaction_uid)
);

#
# Change log of attribute values, runtime table without TCA (sys_history only renders TCA columns).
# One row per changed attribute; values as JSON. attribute_code is kept in case the attribute is deleted.
# Expired rows can be removed by the scheduler task "Table garbage collection" (registered in TCA/Overrides).
#
CREATE TABLE tx_wscommerce_value_history (
	uid int(11) unsigned NOT NULL auto_increment,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	attribute_code varchar(64) DEFAULT '' NOT NULL,
	old_value mediumtext,
	new_value mediumtext,
	userid int(11) unsigned DEFAULT '0' NOT NULL,
	originaluserid int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY product_tstamp (product,tstamp)
);

#
# Carts (Magento "quote"). Runtime tables, no TCA. A guest cart is found through a random token in a cookie,
# only its sha256 is stored; a customer cart through fe_user (token_hash empty). Prices are never stored: they
# are calculated again on every read, so tier, group and special prices are always current.
#
CREATE TABLE tx_wscommerce_cart (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	token_hash char(64) DEFAULT '' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	# +1 on every change of the lines: open browser windows compare it to know they are outdated
	revision int(11) unsigned DEFAULT '0' NOT NULL,
	# messages for the next display of the cart (after the redirect of add/update/remove), JSON
	notices text,
	# what the customer entered in the checkout so far (address, methods), JSON – survives a reload
	checkout mediumtext,
	# cart reminder: e-mail address with the customer's consent (checkout checkbox), language, token of the link in the
	# reminder (sha256 only) and when it was sent – one reminder per cart
	reminder_email varchar(255) DEFAULT '' NOT NULL,
	reminder_consent_at int(11) unsigned DEFAULT '0' NOT NULL,
	reminder_language int(11) DEFAULT '0' NOT NULL,
	reminder_token_hash char(64) DEFAULT '' NOT NULL,
	reminded_at int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY token_hash (token_hash),
	KEY user_site (fe_user,site),
	KEY tstamp (tstamp),
	KEY reminder (reminded_at, reminder_consent_at),
	KEY reminder_token (reminder_token_hash)
);

CREATE TABLE tx_wscommerce_domain_model_review (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	rating smallint(5) unsigned DEFAULT '5' NOT NULL,
	author varchar(100) DEFAULT '' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	verified smallint(5) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	KEY product (product, hidden, deleted),
	KEY fe_user (fe_user, product)
);

# Addresses that unsubscribed from cart reminders (sha256 of the lower-case address only).
CREATE TABLE tx_wscommerce_reminder_optout (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	email_hash char(64) DEFAULT '' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY email_hash (email_hash)
);

# One line per product + options. product = the product that is bought (a variant for configurable products),
# parent_product = the configurable product it was chosen on (0 otherwise). options = custom option values, JSON.
CREATE TABLE tx_wscommerce_cart_item (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	cart int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	parent_product int(11) unsigned DEFAULT '0' NOT NULL,
	quantity int(11) unsigned DEFAULT '1' NOT NULL,
	options text,
	options_hash char(40) DEFAULT '' NOT NULL,
	# title when the line was added: names the line in a notice once the product is gone
	title varchar(255) DEFAULT '' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY cart_line (cart,product,parent_product,options_hash),
	KEY product (product)
);

#
# Shipping methods (TCA). free_from NULL = never free. pickup = no shipping address, no shipping costs per se.
#
CREATE TABLE tx_wscommerce_domain_model_shippingmethod (
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	free_from decimal(12,4) DEFAULT NULL,
	tax_class varchar(32) DEFAULT 'standard' NOT NULL,
	# weight steps "up to kg = price", one per line; empty = flat price. Heavier than the last step: not offered.
	weight_rates text,
	# order value steps "from value = price" (Magento table rate by subtotal): the step reached by the goods
	value_rates text,
	# states / provinces: "AK, HI" only these, "!AK, !HI" all but these, empty = all
	regions varchar(255) DEFAULT '' NOT NULL,
	# volume steps "up to m³ = price" (freight, pallets); with weight rates too, the higher price applies
	volume_rates text,
	# volumetric weight = length × width × height (cm) / divisor, used for the weight rates; 0 = real weight
	volumetric_divisor int(11) unsigned DEFAULT '0' NOT NULL,
	# limits of what the method carries; 0 = none. Exceeded: the method is not offered
	max_weight decimal(12,4) DEFAULT '0.0000' NOT NULL,
	max_piece_weight decimal(12,4) DEFAULT '0.0000' NOT NULL,
	max_length decimal(10,2) DEFAULT '0.00' NOT NULL,
	max_girth decimal(10,2) DEFAULT '0.00' NOT NULL,
	max_volume decimal(12,6) DEFAULT '0.000000' NOT NULL
);

#
# Price rules (TCA, concept 6a). rule_type catalog = lowers the unit price (a candidate next to special/tier price,
# the cheapest wins); cart = discount on the cart, optionally with a coupon code. Conditions: customer groups (CSV,
# -1 = not logged in), categories (sys_category mm), product types, SKUs (one per line), min. subtotal (cart).
#
CREATE TABLE tx_wscommerce_domain_model_pricerule (
	rule_type varchar(16) DEFAULT 'catalog' NOT NULL,
	stop_further smallint(5) unsigned DEFAULT '0' NOT NULL,
	customer_groups varchar(255) DEFAULT '' NOT NULL,
	product_types varchar(255) DEFAULT '' NOT NULL,
	skus text,
	min_subtotal decimal(12,4) DEFAULT NULL,
	action_type varchar(16) DEFAULT 'percent' NOT NULL,
	discount decimal(12,4) DEFAULT '0.0000' NOT NULL,
	max_discount decimal(12,4) DEFAULT NULL,
	free_shipping smallint(5) unsigned DEFAULT '0' NOT NULL,
	coupon_code varchar(64) DEFAULT '' NOT NULL,
	uses_total int(11) unsigned DEFAULT '0' NOT NULL,
	uses_per_customer int(11) unsigned DEFAULT '0' NOT NULL,
	times_used int(11) unsigned DEFAULT '0' NOT NULL,
	# stores (site identifiers, CSV) the rule applies in, empty = all
	sites varchar(255) DEFAULT '' NOT NULL,
	# coupon series: instead of the one coupon_code, the rule accepts its generated codes (tx_wscommerce_domain_model_coupon)
	generated_codes smallint(5) unsigned DEFAULT '0' NOT NULL,
	# generator input in the rule form: saving with a count > 0 generates that many codes, the count goes back to 0
	generate_count int(11) unsigned DEFAULT '0' NOT NULL,
	generate_length smallint(5) unsigned DEFAULT '10' NOT NULL,
	generate_prefix varchar(16) DEFAULT '' NOT NULL,
	generate_uses int(11) unsigned DEFAULT '1' NOT NULL,
	# conditions / actions: condition trees (ConditionTree) – JSON columns generated from the TCA (type json)
	# "every X pieces" (percent, amount per piece) or X of "buy X get Y"; 0/1 = every piece
	discount_step int(11) unsigned DEFAULT '0' NOT NULL,
	# at most this many pieces per item get the discount, 0 = all
	discount_qty int(11) unsigned DEFAULT '0' NOT NULL,
	# percent / fixed cart amount also reduces the shipping cost
	apply_to_shipping smallint(5) unsigned DEFAULT '0' NOT NULL,
	# free item added to the cart while the rule applies (product or variant uid), quantity
	gift_product int(11) unsigned DEFAULT '0' NOT NULL,
	gift_qty int(11) unsigned DEFAULT '1' NOT NULL,
	KEY coupon_code (coupon_code),
	KEY rule_type (rule_type)
);

#
# Generated coupon codes of a cart rule (TCA, in the folder of the rule). A code is unique over all rules; uses_total
# limits the uses of this one code (0 = only the limits of the rule). Deleting a code removes it (no soft delete, so
# the unique key holds).
#
CREATE TABLE tx_wscommerce_domain_model_coupon (
	rule int(11) unsigned DEFAULT '0' NOT NULL,
	code varchar(64) DEFAULT '' NOT NULL,
	uses_total int(11) unsigned DEFAULT '1' NOT NULL,
	times_used int(11) unsigned DEFAULT '0' NOT NULL,
	UNIQUE KEY code (code),
	KEY rule (rule)
);

#
# Coupon usage, runtime table: one row per order that used a coupon rule. Booked in the order transaction (row lock
# on the rule), released when the order is canceled. Per-customer limits count fe_user or, for guests, the e-mail.
#
CREATE TABLE tx_wscommerce_coupon_usage (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	rule int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	email varchar(255) DEFAULT '' NOT NULL,
	coupon_code varchar(64) DEFAULT '' NOT NULL,
	# generated code (tx_wscommerce_domain_model_coupon) that was used, 0 = the rule's own coupon_code
	coupon int(11) unsigned DEFAULT '0' NOT NULL,
	released smallint(5) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY rule (rule,released),
	KEY coupon (coupon,released),
	KEY order_uid (order_uid)
);

#
# Tax rates (TCA): rate of a tax class in a country; country '' = every country without an own rate.
#
CREATE TABLE tx_wscommerce_domain_model_taxrate (
	tax_class varchar(32) DEFAULT 'standard' NOT NULL,
	country char(2) DEFAULT '' NOT NULL,
	# state / province (code like "MI" or name, Address\Regions); empty = the whole country
	region varchar(100) DEFAULT '' NOT NULL,
	rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	KEY class_country (tax_class,country)
);

#
# Orders (TCA, read-only in the backend for now). Everything the customer agreed to is copied: addresses,
# method titles, prices, tax rates – an order never changes when products or settings change later.
# access_token_hash: sha256 of the token in the link of the confirmation page.
#
CREATE TABLE tx_wscommerce_order (
	order_number varchar(48) DEFAULT '' NOT NULL,
	# own invoice number (commerce.numbers.invoice.separate); empty = the order number is the invoice number
	invoice_number varchar(48) DEFAULT '' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	order_language int(11) DEFAULT '0' NOT NULL,
	# stock the order was booked against (tx_wscommerce_domain_model_stock), 0 = quantity on the product
	inventory_stock int(11) unsigned DEFAULT '0' NOT NULL,
	status varchar(16) DEFAULT 'new' NOT NULL,
	payment_status varchar(16) DEFAULT 'pending' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	email varchar(255) DEFAULT '' NOT NULL,
	phone varchar(64) DEFAULT '' NOT NULL,
	billing_company varchar(255) DEFAULT '' NOT NULL,
	billing_first_name varchar(255) DEFAULT '' NOT NULL,
	billing_last_name varchar(255) DEFAULT '' NOT NULL,
	billing_street varchar(255) DEFAULT '' NOT NULL,
	billing_zip varchar(16) DEFAULT '' NOT NULL,
	billing_city varchar(255) DEFAULT '' NOT NULL,
	billing_region varchar(100) DEFAULT '' NOT NULL,
	billing_country char(2) DEFAULT '' NOT NULL,
	shipping_same smallint(5) unsigned DEFAULT '1' NOT NULL,
	shipping_company varchar(255) DEFAULT '' NOT NULL,
	shipping_first_name varchar(255) DEFAULT '' NOT NULL,
	shipping_last_name varchar(255) DEFAULT '' NOT NULL,
	shipping_street varchar(255) DEFAULT '' NOT NULL,
	shipping_zip varchar(16) DEFAULT '' NOT NULL,
	shipping_city varchar(255) DEFAULT '' NOT NULL,
	shipping_region varchar(100) DEFAULT '' NOT NULL,
	shipping_country char(2) DEFAULT '' NOT NULL,
	shipping_method int(11) unsigned DEFAULT '0' NOT NULL,
	shipping_title varchar(255) DEFAULT '' NOT NULL,
	payment_method int(11) unsigned DEFAULT '0' NOT NULL,
	payment_title varchar(255) DEFAULT '' NOT NULL,
	payment_provider varchar(64) DEFAULT '' NOT NULL,
	# SEPA direct debit of the shop (provider sepa): the mandate the customer gave in the checkout
	sepa_account_holder varchar(70) DEFAULT '' NOT NULL,
	sepa_iban varchar(34) DEFAULT '' NOT NULL,
	sepa_mandate_reference varchar(35) DEFAULT '' NOT NULL,
	sepa_mandate_date int(11) unsigned DEFAULT '0' NOT NULL,
	# written into a pain.008 file (wscommerce:sepa:export), 0 = still open
	sepa_exported_at int(11) unsigned DEFAULT '0' NOT NULL,
	currency char(3) DEFAULT '' NOT NULL,
	prices_include_tax smallint(5) unsigned DEFAULT '1' NOT NULL,
	subtotal decimal(12,4) DEFAULT '0.0000' NOT NULL,
	shipping_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	payment_fee decimal(12,4) DEFAULT '0.0000' NOT NULL,
	tax_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	grand_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	tax_breakdown text,
	# cart rules: total of all discounts (positive amount, contained in grand_total), snapshot JSON [{rule, title, code, amount}]
	# tax shares of shipping and payment fee (rate and amount) – e-invoices need net amounts per rate
	shipping_tax_rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	shipping_tax decimal(12,4) DEFAULT '0.0000' NOT NULL,
	payment_fee_tax_rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	payment_fee_tax decimal(12,4) DEFAULT '0.0000' NOT NULL,
	discount_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	discounts text,
	coupon_code varchar(64) DEFAULT '' NOT NULL,
	# sum of all credit memos (partial refunds); equal to grand_total = fully refunded
	refunded_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	# fields of the checkout form the shop does not know (added by the integrator): JSON list of identifier/label/value
	additional_fields text,
	# e-invoice: the buyer's order reference / Leitweg-ID (BT-10) and VAT number (BT-48)
	buyer_reference varchar(100) DEFAULT '' NOT NULL,
	buyer_vat_id varchar(30) DEFAULT '' NOT NULL,
	# backend user who entered the order (phone / mail order), 0 = placed by the customer in the shop
	created_by int(11) unsigned DEFAULT '0' NOT NULL,
	# EU reverse charge: net prices without VAT, the buyer accounts for the VAT (invoice note, e-invoice category AE)
	reverse_charge smallint(5) unsigned DEFAULT '0' NOT NULL,
	comment text,
	access_token_hash char(64) DEFAULT '' NOT NULL,
	tracking_number varchar(255) DEFAULT '' NOT NULL,
	paid_at int(11) unsigned DEFAULT '0' NOT NULL,
	# invoice PDF sent to the customer (commerce.invoice.send) – once per order
	invoice_sent_at int(11) unsigned DEFAULT '0' NOT NULL,
	shipped_at int(11) unsigned DEFAULT '0' NOT NULL,
	completed_at int(11) unsigned DEFAULT '0' NOT NULL,
	canceled_at int(11) unsigned DEFAULT '0' NOT NULL,
	UNIQUE KEY order_number (order_number),
	KEY status (status,payment_status),
	KEY fe_user (fe_user),
	KEY access_token_hash (access_token_hash)
);

CREATE TABLE tx_wscommerce_order_item (
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	parent_product int(11) unsigned DEFAULT '0' NOT NULL,
	product_type varchar(32) DEFAULT '' NOT NULL,
	sku varchar(64) DEFAULT '' NOT NULL,
	title varchar(255) DEFAULT '' NOT NULL,
	# variant axes and custom options as text lines ("Farbe: Rot")
	details text,
	options text,
	# downloadable products: uids of the bought download links (CSV), released on payment
	downloadable_links text,
	quantity int(11) unsigned DEFAULT '1' NOT NULL,
	unit_price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	row_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	tax_class varchar(32) DEFAULT '' NOT NULL,
	tax_rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	tax_amount decimal(12,4) DEFAULT '0.0000' NOT NULL,
	# share of the cart discounts in this line (row_total is before, tax_amount after the discount)
	discount_amount decimal(12,4) DEFAULT '0.0000' NOT NULL,
	# free item of a cart rule (price 0)
	gift smallint(5) unsigned DEFAULT '0' NOT NULL,
	# bundle head or part: JSON {product, qty, key, choice} – reorder puts the bundle together again
	bundle text,
	KEY order_uid (order_uid),
	KEY product (product)
);

# Credit memos (partial or full refund of an order), runtime tables: number GS-<order number>-<n>, lines with the
# refunded share of the order items (gross after discount and tax, proportional to the quantity), refunded shipping,
# totals and tax per rate as snapshot. Created in the order module, optionally from a return request.
CREATE TABLE tx_wscommerce_creditmemo (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	sequence int(11) unsigned DEFAULT '0' NOT NULL,
	number varchar(48) DEFAULT '' NOT NULL,
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	return_uid int(11) unsigned DEFAULT '0' NOT NULL,
	subtotal decimal(12,4) DEFAULT '0.0000' NOT NULL,
	shipping_refund decimal(12,4) DEFAULT '0.0000' NOT NULL,
	shipping_tax decimal(12,4) DEFAULT '0.0000' NOT NULL,
	shipping_tax_rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	payment_fee_refund decimal(12,4) DEFAULT '0.0000' NOT NULL,
	payment_fee_tax decimal(12,4) DEFAULT '0.0000' NOT NULL,
	payment_fee_tax_rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	tax_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	grand_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	tax_breakdown text,
	restocked smallint(5) unsigned DEFAULT '0' NOT NULL,
	comment text,
	# online refund through the payment provider: '' = offline (bank transfer / by hand), refunded, pending
	refund_status varchar(16) DEFAULT '' NOT NULL,
	refund_reference varchar(255) DEFAULT '' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY number (number),
	KEY order_uid (order_uid)
);

CREATE TABLE tx_wscommerce_creditmemo_item (
	uid int(11) unsigned NOT NULL auto_increment,
	memo_uid int(11) unsigned DEFAULT '0' NOT NULL,
	order_item int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	sku varchar(64) DEFAULT '' NOT NULL,
	title varchar(255) DEFAULT '' NOT NULL,
	details text,
	quantity int(11) unsigned DEFAULT '0' NOT NULL,
	row_total decimal(12,4) DEFAULT '0.0000' NOT NULL,
	tax_rate decimal(7,4) DEFAULT '0.0000' NOT NULL,
	tax_amount decimal(12,4) DEFAULT '0.0000' NOT NULL,
	restocked smallint(5) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY memo_uid (memo_uid),
	KEY order_item (order_item)
);

# Return requests (Magento: RMA) from the customer account: requested → approved → completed (credit memo), or
# rejected. items: JSON list of {order_item, sku, title, quantity}; reason: key from commerce.returns.reasons.
CREATE TABLE tx_wscommerce_return (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	number varchar(48) DEFAULT '' NOT NULL,
	status varchar(16) DEFAULT 'requested' NOT NULL,
	items text,
	reason varchar(64) DEFAULT '' NOT NULL,
	comment text,
	answer text,
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	creditmemo_uid int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY number (number),
	KEY order_uid (order_uid),
	KEY status (status)
);

# Address book of customer accounts (fe_users): addresses for the checkout, one default for billing and one for
# shipping. Runtime table, maintained by the customer in the account and by the checkout ("save in address book").
CREATE TABLE tx_wscommerce_address (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	company varchar(255) DEFAULT '' NOT NULL,
	first_name varchar(100) DEFAULT '' NOT NULL,
	last_name varchar(100) DEFAULT '' NOT NULL,
	street varchar(255) DEFAULT '' NOT NULL,
	zip varchar(20) DEFAULT '' NOT NULL,
	city varchar(100) DEFAULT '' NOT NULL,
	region varchar(100) DEFAULT '' NOT NULL,
	country char(2) DEFAULT '' NOT NULL,
	default_billing smallint(5) unsigned DEFAULT '0' NOT NULL,
	default_shipping smallint(5) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY fe_user (fe_user)
);

# Gapless counters (order numbers), runtime table. Incremented with UPDATE ... value = value + 1 in the order
# transaction: a failed order rolls the number back with it.
CREATE TABLE tx_wscommerce_sequence (
	name varchar(64) DEFAULT '' NOT NULL,
	value int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (name)
);

# Processing history of an order, runtime table: one row per status change (who, when, from, to, comment,
# customer notified). Written by OrderWorkflow, shown in the backend module.
CREATE TABLE tx_wscommerce_order_history (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	field varchar(32) DEFAULT '' NOT NULL,
	old_value varchar(32) DEFAULT '' NOT NULL,
	new_value varchar(32) DEFAULT '' NOT NULL,
	comment text,
	notified smallint(5) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY order_uid (order_uid)
);

#
# Withdrawals (right of withdrawal, EU directive 2023/2673 "withdrawal function"): every statement submitted through
# the withdrawal form, also when no order matches – the consumer's declaration counts, not our lookup. received_at is
# what the acknowledgement mail confirms. Runtime table without TCA.
#
CREATE TABLE tx_wscommerce_withdrawal (
	uid int(11) unsigned NOT NULL auto_increment,
	received_at int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	order_number varchar(64) DEFAULT '' NOT NULL,
	name varchar(255) DEFAULT '' NOT NULL,
	email varchar(255) DEFAULT '' NOT NULL,
	statement text,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	status varchar(16) DEFAULT 'received' NOT NULL,
	processed_at int(11) unsigned DEFAULT '0' NOT NULL,
	processed_by int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY order_uid (order_uid),
	KEY site_status (site,status)
);

#
# Quote requests: the cart sent as a request instead of an order (products with "price on request", or B2B buyers who
# want an offer). Items are a snapshot (sku, title, quantity, variant, options, unit price or null for "on request").
# Runtime table without TCA.
#
CREATE TABLE tx_wscommerce_quote (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	number varchar(64) DEFAULT '' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	status varchar(16) DEFAULT 'new' NOT NULL,
	company varchar(255) DEFAULT '' NOT NULL,
	name varchar(255) DEFAULT '' NOT NULL,
	email varchar(255) DEFAULT '' NOT NULL,
	phone varchar(64) DEFAULT '' NOT NULL,
	country char(2) DEFAULT '' NOT NULL,
	comment text,
	items mediumtext,
	currency char(3) DEFAULT '' NOT NULL,
	subtotal decimal(12,2) DEFAULT '0.00' NOT NULL,
	answered_at int(11) unsigned DEFAULT '0' NOT NULL,
	answered_by int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY number (number),
	KEY site_status (site,status)
);

# Shipments (Magento: shipment): what left the warehouse when, with which carrier and tracking number. An order can be
# shipped in several parts; it becomes "shipped" once every shippable piece is in a shipment.
CREATE TABLE tx_wscommerce_shipment (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	order_uid int(11) unsigned DEFAULT '0' NOT NULL,
	sequence int(11) unsigned DEFAULT '0' NOT NULL,
	number varchar(64) DEFAULT '' NOT NULL,
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	carrier varchar(64) DEFAULT '' NOT NULL,
	tracking_number varchar(255) DEFAULT '' NOT NULL,
	comment text,
	notified smallint(5) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY order_sequence (order_uid,sequence)
);

CREATE TABLE tx_wscommerce_shipment_item (
	uid int(11) unsigned NOT NULL auto_increment,
	shipment_uid int(11) unsigned DEFAULT '0' NOT NULL,
	order_item int(11) unsigned DEFAULT '0' NOT NULL,
	sku varchar(64) DEFAULT '' NOT NULL,
	title varchar(255) DEFAULT '' NOT NULL,
	details text,
	quantity int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	KEY shipment_uid (shipment_uid),
	KEY order_item (order_item)
);

# Product alerts (Magento: product alerts): "tell me when it is back in stock" / "when the price drops". Guests confirm
# their address first (double opt-in), customers logged in with that address do not. price = price at the time of the
# subscription (price alerts), sent_at = last mail; a stock alert is sent once, a price alert on every further drop.
CREATE TABLE tx_wscommerce_product_alert (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	type varchar(8) DEFAULT 'stock' NOT NULL,
	email varchar(255) DEFAULT '' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	price decimal(12,4) DEFAULT NULL,
	confirmed smallint(5) unsigned DEFAULT '0' NOT NULL,
	confirm_sent_at int(11) unsigned DEFAULT '0' NOT NULL,
	sent_at int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY product_type_email_site (product,type,email(191),site),
	KEY due (type,confirmed,sent_at)
);

# Wishlist of a customer account (Magento: wishlist), per store: products remembered for later.
CREATE TABLE tx_wscommerce_wishlist_item (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	fe_user int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY user_site_product (fe_user,site,product)
);

# Own order statuses (TCA, root level): key stored in tx_wscommerce_order.status, labels for backend and customer.
CREATE TABLE tx_wscommerce_domain_model_orderstatus (
	status_key varchar(32) DEFAULT '' NOT NULL,
	label varchar(255) DEFAULT '' NOT NULL,
	frontend_label varchar(255) DEFAULT '' NOT NULL
);

# Exchange rates for display currencies: units of the currency per 1 EUR (ECB reference rates,
# wscommerce:currency:update). Orders are always charged in the store's own currency.
CREATE TABLE tx_wscommerce_currency_rate (
	uid int(11) unsigned NOT NULL auto_increment,
	currency char(3) DEFAULT '' NOT NULL,
	rate decimal(20,10) DEFAULT '0.0000000000' NOT NULL,
	updated int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY currency (currency)
);

#
# API keys (TCA, root level, administrators): a key for a client of the shop API (ERP, merchandise management). Only
# the sha256 of the secret is stored; the secret is shown once when the key is created. Scopes and stores limit
# what the key may do; allowed_ips (lines, CIDR or wildcards) limits where from.
#
CREATE TABLE tx_wscommerce_apikey (
	title varchar(255) DEFAULT '' NOT NULL,
	token_hash char(64) DEFAULT '' NOT NULL,
	token_prefix varchar(16) DEFAULT '' NOT NULL,
	scopes varchar(255) DEFAULT '' NOT NULL,
	stores varchar(255) DEFAULT '' NOT NULL,
	allowed_ips text,
	expires int(11) unsigned DEFAULT '0' NOT NULL,
	last_used int(11) unsigned DEFAULT '0' NOT NULL,
	regenerate smallint(5) unsigned DEFAULT '0' NOT NULL,
	# product writes: the backend user the key acts as (permissions, history) and the product folder
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	product_folder int(11) unsigned DEFAULT '0' NOT NULL,
	KEY token_hash (token_hash)
);

#
# API write requests with an Idempotency-Key: the answer is kept 24 hours – the same request again gets the same
# answer instead of a second booking (runtime table).
#
CREATE TABLE tx_wscommerce_api_request (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	apikey int(11) unsigned DEFAULT '0' NOT NULL,
	idempotency_key varchar(255) DEFAULT '' NOT NULL,
	request_hash char(64) DEFAULT '' NOT NULL,
	status_code smallint(5) unsigned DEFAULT '0' NOT NULL,
	response mediumtext,
	PRIMARY KEY (uid),
	UNIQUE KEY key_idempotency (apikey,idempotency_key),
	KEY crdate (crdate)
);

# Outbound webhooks (root level, administrators): POST of shop events to a URL, signed (Standard Webhooks)
CREATE TABLE tx_wscommerce_webhook (
	title varchar(255) DEFAULT '' NOT NULL,
	url varchar(2048) DEFAULT '' NOT NULL,
	events text,
	stores varchar(255) DEFAULT '' NOT NULL,
	secret varchar(100) DEFAULT '' NOT NULL,
	regenerate smallint(5) unsigned DEFAULT '0' NOT NULL,
	send_test smallint(5) unsigned DEFAULT '0' NOT NULL,
	failures int(11) unsigned DEFAULT '0' NOT NULL,
	last_success int(11) unsigned DEFAULT '0' NOT NULL,
	last_error varchar(1024) DEFAULT '' NOT NULL,
	deliveries int(11) unsigned DEFAULT '0' NOT NULL
);

# One event to one webhook: retried with growing pauses until delivered or given up
CREATE TABLE tx_wscommerce_webhook_delivery (
	webhook int(11) unsigned DEFAULT '0' NOT NULL,
	event_id varchar(64) DEFAULT '' NOT NULL,
	event varchar(64) DEFAULT '' NOT NULL,
	reference varchar(255) DEFAULT '' NOT NULL,
	payload mediumtext,
	status varchar(16) DEFAULT 'pending' NOT NULL,
	attempts int(11) unsigned DEFAULT '0' NOT NULL,
	next_attempt int(11) unsigned DEFAULT '0' NOT NULL,
	delivered_at int(11) unsigned DEFAULT '0' NOT NULL,
	response_code int(11) DEFAULT '0' NOT NULL,
	response_body text,
	duration_ms int(11) unsigned DEFAULT '0' NOT NULL,
	send_again smallint(5) unsigned DEFAULT '0' NOT NULL,
	KEY due (status,next_attempt),
	KEY webhook (webhook)
);

# Price index: what a product card shows, computed once per change instead of on every request – the display price
# per store and customer group (0 = guests), availability, swatches. valid_until = next time the values change
# (special price, rule period, start / end time); 0 = no change ahead. A missing row means "compute live".
CREATE TABLE tx_wscommerce_price_index (
	uid int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(64) DEFAULT '' NOT NULL,
	customer_group int(11) unsigned DEFAULT '0' NOT NULL,
	has_price smallint(5) unsigned DEFAULT '0' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	regular decimal(12,4) DEFAULT '0.0000' NOT NULL,
	is_from smallint(5) unsigned DEFAULT '0' NOT NULL,
	in_stock smallint(5) unsigned DEFAULT '0' NOT NULL,
	backorder smallint(5) unsigned DEFAULT '0' NOT NULL,
	variant_count int(11) unsigned DEFAULT '0' NOT NULL,
	swatches varchar(1024) DEFAULT '' NOT NULL,
	valid_until int(11) unsigned DEFAULT '0' NOT NULL,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY product_site_group (product,site,customer_group),
	KEY valid_until (valid_until)
);
