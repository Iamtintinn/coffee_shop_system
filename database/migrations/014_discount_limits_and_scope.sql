USE coffee_shop_db;

ALTER TABLE discounts
    ADD COLUMN maximum_discount_amount DECIMAL(10,2) DEFAULT NULL AFTER minimum_purchase,
    ADD COLUMN usage_limit INT UNSIGNED DEFAULT NULL AFTER requires_verified_customer,
    ADD COLUMN applicability ENUM('all', 'products', 'categories')
        NOT NULL DEFAULT 'all' AFTER usage_limit;

CREATE TABLE discount_categories (
    discount_id INT NOT NULL,
    category_id INT NOT NULL,
    PRIMARY KEY (discount_id, category_id),
    CONSTRAINT fk_discount_categories_discount
        FOREIGN KEY (discount_id) REFERENCES discounts(discount_id) ON DELETE CASCADE,
    CONSTRAINT fk_discount_categories_category
        FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
