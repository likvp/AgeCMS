CREATE TABLE mod_shop_b2b_categories (
    id INTEGER PRIMARY KEY,
    parent_id INTEGER NOT NULL DEFAULT 0,
    title TEXT NOT NULL,
    ext_id TEXT
);
CREATE UNIQUE INDEX mod_shop_b2b_categories_ext ON mod_shop_b2b_categories (ext_id);
CREATE INDEX mod_shop_b2b_categories_parent ON mod_shop_b2b_categories (parent_id, title);
CREATE TABLE mod_shop_b2b_products (
    id INTEGER PRIMARY KEY,
    sku TEXT NOT NULL UNIQUE,
    ext_id TEXT,
    ext_type TEXT NOT NULL DEFAULT '',
    title TEXT NOT NULL,
    category_id INTEGER NOT NULL DEFAULT 0,
    grp TEXT NOT NULL DEFAULT '',
    attrs TEXT NOT NULL DEFAULT '{}',
    description TEXT NOT NULL DEFAULT '',
    image TEXT NOT NULL DEFAULT '',
    price INTEGER NOT NULL DEFAULT 0,
    stock INTEGER NOT NULL DEFAULT 0,
    weight INTEGER NOT NULL DEFAULT 0,
    active INTEGER NOT NULL DEFAULT 1,
    search TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX mod_shop_b2b_products_ext ON mod_shop_b2b_products (ext_id);
CREATE INDEX mod_shop_b2b_products_category ON mod_shop_b2b_products (category_id, title);
CREATE INDEX mod_shop_b2b_products_grp ON mod_shop_b2b_products (grp);
CREATE TABLE mod_shop_b2b_prices (
    product_id INTEGER NOT NULL,
    price_group TEXT NOT NULL,
    price INTEGER NOT NULL,
    PRIMARY KEY (product_id, price_group)
);
CREATE TABLE mod_shop_b2b_kits (
    kit_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    qty INTEGER NOT NULL,
    PRIMARY KEY (kit_id, product_id)
);
CREATE TABLE mod_shop_b2b_stocks (
    product_id INTEGER NOT NULL,
    place TEXT NOT NULL,
    qty INTEGER NOT NULL,
    PRIMARY KEY (product_id, place)
);
CREATE TABLE mod_shop_b2b_clients (
    id INTEGER PRIMARY KEY,
    email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    company TEXT NOT NULL,
    phone TEXT NOT NULL DEFAULT '',
    inn TEXT NOT NULL DEFAULT '',
    price_group TEXT NOT NULL DEFAULT '',
    ref_code TEXT NOT NULL UNIQUE,
    referrer_id INTEGER NOT NULL DEFAULT 0,
    blocked INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);
CREATE TABLE mod_shop_b2b_sessions (
    token_hash TEXT PRIMARY KEY,
    client_id INTEGER NOT NULL,
    expires_at INTEGER NOT NULL
);
CREATE TABLE mod_shop_b2b_resets (
    token_hash TEXT PRIMARY KEY,
    client_id INTEGER NOT NULL,
    expires_at INTEGER NOT NULL
);
CREATE TABLE mod_shop_b2b_carts (
    id TEXT PRIMARY KEY,
    city TEXT NOT NULL DEFAULT '',
    postcode TEXT NOT NULL DEFAULT '',
    address TEXT NOT NULL DEFAULT '',
    updated_at INTEGER NOT NULL
);
CREATE TABLE mod_shop_b2b_cart_items (
    cart_id TEXT NOT NULL,
    product_id INTEGER NOT NULL,
    qty INTEGER NOT NULL,
    PRIMARY KEY (cart_id, product_id)
);
CREATE TABLE mod_shop_b2b_orders (
    id INTEGER PRIMARY KEY,
    access TEXT NOT NULL UNIQUE,
    form_key TEXT NOT NULL UNIQUE,
    client_id INTEGER NOT NULL DEFAULT 0,
    referrer_id INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'new',
    name TEXT NOT NULL,
    phone TEXT NOT NULL,
    email TEXT NOT NULL DEFAULT '',
    comment TEXT NOT NULL DEFAULT '',
    goods INTEGER NOT NULL,
    discount INTEGER NOT NULL DEFAULT 0,
    bonus INTEGER NOT NULL DEFAULT 0,
    delivery INTEGER NOT NULL DEFAULT 0,
    total INTEGER NOT NULL,
    prepay INTEGER NOT NULL DEFAULT 0,
    paid INTEGER NOT NULL DEFAULT 0,
    pay_method TEXT NOT NULL,
    delivery_code TEXT NOT NULL,
    delivery_title TEXT NOT NULL,
    delivery_meta TEXT NOT NULL DEFAULT '{}',
    city TEXT NOT NULL DEFAULT '',
    postcode TEXT NOT NULL DEFAULT '',
    address TEXT NOT NULL DEFAULT '',
    shipment_id TEXT NOT NULL DEFAULT '',
    tracking TEXT NOT NULL DEFAULT '',
    ship_status TEXT NOT NULL DEFAULT '',
    ext_id TEXT NOT NULL DEFAULT '',
    rev INTEGER NOT NULL DEFAULT 1,
    sent_rev INTEGER NOT NULL DEFAULT 0,
    synced_rev INTEGER NOT NULL DEFAULT 0,
    consent_at TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
CREATE INDEX mod_shop_b2b_orders_client ON mod_shop_b2b_orders (client_id, id);
CREATE INDEX mod_shop_b2b_orders_status ON mod_shop_b2b_orders (status, id);
CREATE TABLE mod_shop_b2b_order_items (
    id INTEGER PRIMARY KEY,
    order_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    sku TEXT NOT NULL,
    title TEXT NOT NULL,
    price INTEGER NOT NULL,
    qty INTEGER NOT NULL,
    parts TEXT NOT NULL
);
CREATE INDEX mod_shop_b2b_items_order ON mod_shop_b2b_order_items (order_id);
CREATE TABLE mod_shop_b2b_payments (
    id INTEGER PRIMARY KEY,
    order_id INTEGER NOT NULL,
    parent_id INTEGER NOT NULL DEFAULT 0,
    kind TEXT NOT NULL,
    ext_id TEXT NOT NULL DEFAULT '',
    amount INTEGER NOT NULL,
    status TEXT NOT NULL,
    url TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
CREATE INDEX mod_shop_b2b_payments_order ON mod_shop_b2b_payments (order_id);
CREATE INDEX mod_shop_b2b_payments_ext ON mod_shop_b2b_payments (ext_id);
CREATE TABLE mod_shop_b2b_events (
    id INTEGER PRIMARY KEY,
    order_id INTEGER NOT NULL,
    text TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX mod_shop_b2b_events_order ON mod_shop_b2b_events (order_id);
CREATE TABLE mod_shop_b2b_bonuses (
    id INTEGER PRIMARY KEY,
    client_id INTEGER NOT NULL,
    order_id INTEGER NOT NULL DEFAULT 0,
    reason TEXT NOT NULL,
    amount INTEGER NOT NULL,
    created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX mod_shop_b2b_bonuses_once ON mod_shop_b2b_bonuses (client_id, order_id, reason) WHERE order_id > 0;
CREATE TABLE mod_shop_b2b_state (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL,
    expires_at INTEGER NOT NULL DEFAULT 0
);
