USE coffee_shop_db;

ALTER TABLE suppliers
    ADD COLUMN category ENUM(
        'Coffee Beans',
        'Dairy Products',
        'Syrups',
        'Sweeteners',
        'Baking Supplies',
        'Packaging',
        'General Supplies',
        'Other'
    ) NOT NULL DEFAULT 'Other' AFTER name,
    ADD COLUMN products_supplied TEXT DEFAULT NULL AFTER address,
    ADD COLUMN notes TEXT DEFAULT NULL AFTER products_supplied,
    ADD UNIQUE KEY uq_suppliers_name (name);

CREATE TABLE IF NOT EXISTS supplier_ingredients (
    supplier_ingredient_id INT AUTO_INCREMENT PRIMARY KEY,
    supplier_id            INT NOT NULL,
    ingredient_id          INT NOT NULL,
    created_at             TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_supplier_ingredient (supplier_id, ingredient_id),
    FOREIGN KEY (supplier_id)   REFERENCES suppliers(supplier_id)   ON DELETE CASCADE,
    FOREIGN KEY (ingredient_id) REFERENCES ingredients(ingredient_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
