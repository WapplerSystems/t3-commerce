#
# Static product attributes are real columns: checkout, sorting and stock need them fast and typed.
# Base columns (uid, pid, language, enable fields, ...) are generated from TCA.
# Do not name an index "parent": TYPO3 adds INDEX parent (pid) to every TCA table itself.
#
CREATE TABLE tx_wscommerce_domain_model_product (
	# explicit: with an itemsProcFunc the core cannot derive the length and would make it longtext
	product_type varchar(255) DEFAULT 'simple' NOT NULL,
	sku varchar(64) DEFAULT '' NOT NULL,
	price decimal(12,4) DEFAULT '0.0000' NOT NULL,
	special_price decimal(12,4) DEFAULT NULL,
	stock int(11) DEFAULT '0' NOT NULL,
	weight decimal(12,4) DEFAULT '0.0000' NOT NULL,
	# bundle only: dynamic = sum of the chosen selections, fixed = own price plus selection surcharges
	price_type varchar(16) DEFAULT 'dynamic' NOT NULL,
	# explicit: TCA type=group would generate longtext, which cannot be indexed without a permanent diff
	parent int(11) unsigned DEFAULT '0' NOT NULL,
	KEY sku (sku),
	KEY parent_product (parent)
);

#
# EAV value tables. The schema is FIXED on purpose: a new attribute is a new row, never a new
# column or table. Anything created at runtime in the default connection is proposed for
# removal (zzz_deleted_) by the TYPO3 database analyzer. No foreign keys either; cleanup on
# delete happens in code. language = sys_language_uid, 0 is the fallback for all languages.
#
CREATE TABLE tx_wscommerce_product_value_varchar (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	value varchar(255) DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_language (product,attribute,language),
	KEY attribute_value (attribute,value(64))
);

CREATE TABLE tx_wscommerce_product_value_int (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	value int(11) DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_language (product,attribute,language),
	KEY attribute_value (attribute,value)
);

CREATE TABLE tx_wscommerce_product_value_decimal (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	value decimal(20,6) DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_language (product,attribute,language),
	KEY attribute_value (attribute,value)
);

CREATE TABLE tx_wscommerce_product_value_text (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	value mediumtext,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_language (product,attribute,language)
);

CREATE TABLE tx_wscommerce_product_value_datetime (
	value_id int(11) unsigned NOT NULL auto_increment,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	attribute int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	value datetime DEFAULT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_language (product,attribute,language),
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
	sorting int(11) DEFAULT '0' NOT NULL,
	PRIMARY KEY (value_id),
	UNIQUE KEY product_attribute_option (product,attribute,option_uid),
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

# Runtime table, no TCA: one row per purchased download link. The token is the only thing in the URL.
CREATE TABLE tx_wscommerce_downloadable_purchase (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	order_item int(11) unsigned DEFAULT '0' NOT NULL,
	link int(11) unsigned DEFAULT '0' NOT NULL,
	product int(11) unsigned DEFAULT '0' NOT NULL,
	customer int(11) unsigned DEFAULT '0' NOT NULL,
	token char(64) DEFAULT '' NOT NULL,
	status varchar(16) DEFAULT 'pending' NOT NULL,
	downloads_used int(11) unsigned DEFAULT '0' NOT NULL,
	max_downloads int(11) unsigned DEFAULT '0' NOT NULL,
	expires_at int(11) unsigned DEFAULT '0' NOT NULL,
	PRIMARY KEY (uid),
	UNIQUE KEY token (token),
	KEY order_item (order_item),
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
# Tier prices and customer group prices. customer_group 0 = all customers.
#
CREATE TABLE tx_wscommerce_domain_model_tierprice (
	product int(11) unsigned DEFAULT '0' NOT NULL,
	customer_group int(11) unsigned DEFAULT '0' NOT NULL,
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
	max_order_total decimal(12,4) DEFAULT NULL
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
	PRIMARY KEY (uid),
	KEY token_hash (token_hash),
	KEY user_site (fe_user,site),
	KEY tstamp (tstamp)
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
