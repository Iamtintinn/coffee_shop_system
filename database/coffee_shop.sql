CREATE DATABASE IF NOT EXISTS coffee_shop_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE coffee_shop_db;

DROP TABLE IF EXISTS stock_movements;
DROP TABLE IF EXISTS transactions;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS product_ingredients;
DROP TABLE IF EXISTS supplier_ingredients;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS ingredients;
DROP TABLE IF EXISTS suppliers;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
    user_id    INT             AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(50)     NOT NULL UNIQUE,
    email      VARCHAR(100)    NOT NULL UNIQUE,
    password   VARCHAR(255)    NOT NULL,
    full_name  VARCHAR(100)    DEFAULT NULL,
    first_name VARCHAR(50)     DEFAULT NULL,
    middle_name VARCHAR(50)    DEFAULT NULL,
    last_name  VARCHAR(50)     DEFAULT NULL,
    role       ENUM('admin', 'manager', 'cashier', 'cook') NOT NULL DEFAULT 'cashier',
    address    TEXT            DEFAULT NULL,
    phone      VARCHAR(20)     DEFAULT NULL,
    age        INT             DEFAULT NULL,
    id_upload  VARCHAR(255)    DEFAULT NULL,
    profile_image VARCHAR(255) DEFAULT NULL,
    status     ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    last_login TIMESTAMP       NULL DEFAULT NULL,
    created_at TIMESTAMP       DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE qr_codes (
    code_id      INT           AUTO_INCREMENT PRIMARY KEY,
    code_key     VARCHAR(64)   NOT NULL UNIQUE,
    label        VARCHAR(100)  NOT NULL DEFAULT 'Official Menu QR',
    status       ENUM('active', 'inactive', 'expired') NOT NULL DEFAULT 'active',
    created_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    expires_at   TIMESTAMP     NULL DEFAULT NULL,
    revoked_at   TIMESTAMP     NULL DEFAULT NULL,
    KEY idx_qr_codes_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE qr_sessions (
    session_id    INT           AUTO_INCREMENT PRIMARY KEY,
    token_hash    CHAR(64)      NOT NULL UNIQUE,
    created_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    expires_at    TIMESTAMP     NOT NULL,
    revoked_at    TIMESTAMP     NULL DEFAULT NULL,
    last_ip       VARCHAR(45)   DEFAULT NULL,
    access_count  INT           NOT NULL DEFAULT 0,
    last_seen_at  TIMESTAMP     NULL DEFAULT NULL,
    KEY idx_qr_sessions_expires (expires_at),
    KEY idx_qr_sessions_revoked (revoked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
    category_id   INT          AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(100) NOT NULL UNIQUE,
    description   TEXT         DEFAULT NULL,
    created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    product_id    INT           AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(100)  NOT NULL,
    description   TEXT          DEFAULT NULL,
    price         DECIMAL(10,2) NOT NULL,
    category_id   INT           DEFAULT NULL,
    image         VARCHAR(255)  DEFAULT NULL,
    status        ENUM('available', 'unavailable') NOT NULL DEFAULT 'available',
    created_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ingredients (
    ingredient_id   INT           AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100)  NOT NULL UNIQUE,
    category        ENUM(
        'Coffee Beans',
        'Dairy',
        'Syrups',
        'Sweeteners',
        'Powders',
        'Tea',
        'Fruits',
        'Bakery',
        'Packaging',
        'Other'
    ) NOT NULL DEFAULT 'Other',
    stock_quantity  DECIMAL(10,2) NOT NULL DEFAULT 0,
    unit            VARCHAR(20)   NOT NULL DEFAULT 'pieces',
    min_stock_level   DECIMAL(10,2) NOT NULL DEFAULT 10,
    cost_per_unit     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    supplier_id       INT           DEFAULT NULL,
    expiration_date   DATE          DEFAULT NULL,
    last_restocked_at TIMESTAMP     NULL DEFAULT NULL,
    created_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ingredients_supplier (supplier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
    supplier_id    INT          AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(100) NOT NULL,
    category       ENUM(
        'Coffee Beans',
        'Dairy Products',
        'Syrups',
        'Sweeteners',
        'Baking Supplies',
        'Packaging',
        'General Supplies',
        'Other'
    ) NOT NULL DEFAULT 'Other',
    contact_person VARCHAR(100) DEFAULT NULL,
    phone          VARCHAR(20)  DEFAULT NULL,
    email          VARCHAR(100) DEFAULT NULL,
    address        TEXT         DEFAULT NULL,
    products_supplied TEXT      DEFAULT NULL,
    notes          TEXT         DEFAULT NULL,
    status         ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_suppliers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ingredients
    ADD CONSTRAINT fk_ingredients_supplier
        FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE SET NULL;

CREATE TABLE supplier_ingredients (
    supplier_ingredient_id INT AUTO_INCREMENT PRIMARY KEY,
    supplier_id            INT NOT NULL,
    ingredient_id          INT NOT NULL,
    created_at             TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_supplier_ingredient (supplier_id, ingredient_id),
    FOREIGN KEY (supplier_id)   REFERENCES suppliers(supplier_id)   ON DELETE CASCADE,
    FOREIGN KEY (ingredient_id) REFERENCES ingredients(ingredient_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
    movement_id    INT           AUTO_INCREMENT PRIMARY KEY,
    ingredient_id  INT           NOT NULL,
    type           ENUM('in', 'out') NOT NULL,
    quantity       DECIMAL(10,2) NOT NULL,
    reference      VARCHAR(100)  DEFAULT NULL,
    notes          TEXT          DEFAULT NULL,
    performed_by   INT           DEFAULT NULL,
    created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (ingredient_id) REFERENCES ingredients(ingredient_id) ON DELETE CASCADE,
    FOREIGN KEY (performed_by)   REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_ingredients (
    product_ingredient_id INT AUTO_INCREMENT PRIMARY KEY,
    product_id            INT           NOT NULL,
    ingredient_id         INT           NOT NULL,
    quantity              DECIMAL(10,2) NOT NULL DEFAULT 1,
    FOREIGN KEY (product_id)    REFERENCES products(product_id)    ON DELETE CASCADE,
    FOREIGN KEY (ingredient_id) REFERENCES ingredients(ingredient_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customers (
    customer_id INT           AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100)  NOT NULL,
    email       VARCHAR(100)  DEFAULT NULL,
    phone       VARCHAR(20)   DEFAULT NULL,
    address     TEXT          DEFAULT NULL,
    notes       TEXT          DEFAULT NULL,
    status      ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_customers_name (name),
    UNIQUE KEY uq_customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    order_id     INT           AUTO_INCREMENT PRIMARY KEY,
    order_number VARCHAR(32)   DEFAULT NULL UNIQUE,
    kitchen_queue_number VARCHAR(16) DEFAULT NULL UNIQUE,
    customer_name VARCHAR(100) DEFAULT 'Walk-in Customer',
    customer_phone VARCHAR(20) DEFAULT NULL,
    order_notes  TEXT          DEFAULT NULL,
    customer_id  INT           DEFAULT NULL,
    user_id      INT           DEFAULT NULL,
    total_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    status       ENUM('pending', 'preparing', 'ready', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
    created_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_orders_customer_id (customer_id),
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
    order_item_id INT AUTO_INCREMENT PRIMARY KEY,
    order_id      INT           NOT NULL,
    product_id    INT           DEFAULT NULL,
    product_name  VARCHAR(100)  NOT NULL,
    quantity      INT           NOT NULL DEFAULT 1,
    price         DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (order_id)   REFERENCES orders(order_id)   ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE transactions (
    transaction_id INT           AUTO_INCREMENT PRIMARY KEY,
    order_id       INT           NOT NULL,
    amount         DECIMAL(10,2) NOT NULL,
    payment_method ENUM('cash', 'card', 'gcash', 'qrph', 'maya', 'bank_payment') NOT NULL DEFAULT 'cash',
    payment_status ENUM('pending', 'paid', 'failed') NOT NULL DEFAULT 'paid',
    maya_return_token_hash CHAR(64) DEFAULT NULL,
    created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE discounts (
    discount_id      INT           AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(100)  NOT NULL,
    code             VARCHAR(40)   NOT NULL,
    description      TEXT          DEFAULT NULL,
    type             ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
    value            DECIMAL(10,2) NOT NULL DEFAULT 0,
    minimum_purchase DECIMAL(10,2) NOT NULL DEFAULT 0,
    valid_from       DATE          DEFAULT NULL,
    valid_until      DATE          DEFAULT NULL,
    status           ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_discounts_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_preferences (
    user_id INT NOT NULL PRIMARY KEY,
    theme ENUM('light','dark') NOT NULL DEFAULT 'light',
    sidebar_collapsed TINYINT(1) NOT NULL DEFAULT 0,
    notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_preferences_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE activity_logs
  ADD COLUMN ip_address VARCHAR(45) NULL AFTER description,
  ADD COLUMN user_agent VARCHAR(255) NULL AFTER ip_address,
  ADD COLUMN status ENUM('success','failed') NOT NULL DEFAULT 'success' AFTER user_agent;

CREATE TABLE user_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  session_id VARCHAR(128) NOT NULL,
  session_token_hash CHAR(64) NOT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  device_name VARCHAR(100) NULL,
  browser_name VARCHAR(100) NULL,
  os_name VARCHAR(100) NULL,
  location VARCHAR(150) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_active_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at TIMESTAMP NULL DEFAULT NULL,
  revoked_by_session_id VARCHAR(128) NULL,
  is_current TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_user_sessions_session_id (session_id),
  KEY idx_user_sessions_user_active (user_id, revoked_at, last_active_at),
  KEY idx_user_sessions_token (session_token_hash),
  CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
