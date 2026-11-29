USE coffee_shop_db;

CREATE TABLE IF NOT EXISTS customers (
    customer_id INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    email       VARCHAR(100) DEFAULT NULL,
    phone       VARCHAR(20)  DEFAULT NULL,
    address     TEXT         DEFAULT NULL,
    notes       TEXT         DEFAULT NULL,
    status      ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_customers_name (name),
    UNIQUE KEY uq_customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders
    ADD COLUMN customer_id INT DEFAULT NULL AFTER customer_name,
    ADD KEY idx_orders_customer_id (customer_id),
    ADD CONSTRAINT fk_orders_customer_id FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL ON UPDATE CASCADE;

INSERT INTO customers (name, status)
SELECT DISTINCT TRIM(o.customer_name), 'active'
FROM orders o
WHERE o.customer_name IS NOT NULL
  AND TRIM(o.customer_name) <> ''
  AND LOWER(TRIM(o.customer_name)) NOT IN ('walk-in customer', 'walk-in')
ON DUPLICATE KEY UPDATE customers.customer_id = customers.customer_id;

UPDATE orders o
INNER JOIN customers c ON o.customer_name = c.name
SET o.customer_id = c.customer_id
WHERE o.customer_id IS NULL
  AND o.customer_name IS NOT NULL
  AND TRIM(o.customer_name) <> ''
  AND LOWER(TRIM(o.customer_name)) NOT IN ('walk-in customer', 'walk-in');
