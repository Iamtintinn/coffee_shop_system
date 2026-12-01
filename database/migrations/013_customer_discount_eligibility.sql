USE coffee_shop_db;

ALTER TABLE customers
    ADD COLUMN discount_category ENUM('regular', 'senior', 'pwd', 'student', 'employee')
        NOT NULL DEFAULT 'regular' AFTER status,
    ADD COLUMN discount_verification_status ENUM('verified', 'pending', 'not_verified')
        NOT NULL DEFAULT 'not_verified' AFTER discount_category,
    ADD COLUMN discount_id_type VARCHAR(50) DEFAULT NULL AFTER discount_verification_status,
    ADD COLUMN discount_id_number_enc TEXT DEFAULT NULL AFTER discount_id_type,
    ADD COLUMN discount_id_last4 CHAR(4) DEFAULT NULL AFTER discount_id_number_enc,
    ADD COLUMN discount_verified_at DATETIME DEFAULT NULL AFTER discount_id_last4,
    ADD COLUMN discount_expires_at DATE DEFAULT NULL AFTER discount_verified_at;

ALTER TABLE discounts
    ADD COLUMN category ENUM('promo', 'senior', 'pwd', 'student', 'employee')
        NOT NULL DEFAULT 'promo' AFTER description,
    ADD COLUMN tax_treatment ENUM('standard', 'statutory_vat_exempt')
        NOT NULL DEFAULT 'standard' AFTER minimum_purchase,
    ADD COLUMN eligibility_rules_confirmed TINYINT(1) NOT NULL DEFAULT 0 AFTER tax_treatment,
    ADD COLUMN requires_verified_customer TINYINT(1) NOT NULL DEFAULT 1 AFTER eligibility_rules_confirmed;

UPDATE discounts
SET category = CASE UPPER(code)
        WHEN 'SENIOR' THEN 'senior'
        WHEN 'PWD' THEN 'pwd'
        WHEN 'STUDENT' THEN 'student'
        WHEN 'EMPLOYEE' THEN 'employee'
        ELSE 'promo'
    END,
    tax_treatment = CASE WHEN UPPER(code) IN ('SENIOR', 'PWD') THEN 'statutory_vat_exempt' ELSE 'standard' END,
    requires_verified_customer = CASE
        WHEN UPPER(code) IN ('SENIOR', 'PWD', 'STUDENT', 'EMPLOYEE') THEN 1
        ELSE 0
    END;

CREATE TABLE discount_products (
    discount_id INT NOT NULL,
    product_id INT NOT NULL,
    PRIMARY KEY (discount_id, product_id),
    CONSTRAINT fk_discount_products_discount
        FOREIGN KEY (discount_id) REFERENCES discounts(discount_id) ON DELETE CASCADE,
    CONSTRAINT fk_discount_products_product
        FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE transactions
    ADD COLUMN subtotal_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER amount,
    ADD COLUMN tax_exempt_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER discount_amount,
    ADD COLUMN vat_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER tax_exempt_amount;

UPDATE transactions t
JOIN orders o ON o.order_id = t.order_id
SET t.subtotal_amount = ROUND(t.amount + COALESCE(t.discount_amount, 0), 2)
WHERE t.subtotal_amount = 0;
