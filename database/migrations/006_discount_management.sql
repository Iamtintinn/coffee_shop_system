USE coffee_shop_db;

CREATE TABLE IF NOT EXISTS discounts (
    discount_id       INT AUTO_INCREMENT PRIMARY KEY,
    name              VARCHAR(100)  NOT NULL,
    code              VARCHAR(40)   NOT NULL,
    description       TEXT          DEFAULT NULL,
    type              ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
    value             DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    minimum_purchase  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    valid_from        DATE          DEFAULT NULL,
    valid_until       DATE          DEFAULT NULL,
    status            ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_discounts_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO discounts (name, code, description, type, value, minimum_purchase, status)
SELECT 'Senior Citizen Discount', 'SENIOR', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'
WHERE NOT EXISTS (SELECT 1 FROM discounts WHERE code = 'SENIOR');

INSERT INTO discounts (name, code, description, type, value, minimum_purchase, status)
SELECT 'PWD Discount', 'PWD', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'
WHERE NOT EXISTS (SELECT 1 FROM discounts WHERE code = 'PWD');

INSERT INTO discounts (name, code, description, type, value, minimum_purchase, status)
SELECT 'Student Discount', 'STUDENT', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'
WHERE NOT EXISTS (SELECT 1 FROM discounts WHERE code = 'STUDENT');

INSERT INTO discounts (name, code, description, type, value, minimum_purchase, status)
SELECT 'Employee Discount', 'EMPLOYEE', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'
WHERE NOT EXISTS (SELECT 1 FROM discounts WHERE code = 'EMPLOYEE');
