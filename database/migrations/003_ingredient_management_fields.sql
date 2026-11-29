USE coffee_shop_db;

ALTER TABLE ingredients
    ADD COLUMN category ENUM(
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
    ) NOT NULL DEFAULT 'Other' AFTER name,
    ADD COLUMN cost_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER min_stock_level,
    ADD COLUMN supplier_id INT DEFAULT NULL AFTER cost_per_unit,
    ADD INDEX idx_ingredients_supplier (supplier_id),
    ADD CONSTRAINT fk_ingredients_supplier
        FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id) ON DELETE SET NULL;

UPDATE ingredients SET category = 'Coffee Beans' WHERE name = 'Coffee Beans';
UPDATE ingredients SET category = 'Dairy' WHERE name = 'Milk';
UPDATE ingredients SET category = 'Sweeteners' WHERE name = 'Sugar';
UPDATE ingredients SET category = 'Syrups' WHERE name IN ('Vanilla Syrup', 'Caramel Syrup', 'Chocolate Syrup');
UPDATE ingredients SET category = 'Powders' WHERE name = 'Matcha Powder';
UPDATE ingredients SET category = 'Bakery' WHERE name IN ('Croissant Dough', 'Blueberry Muffin');
