USE coffee_shop_db;

INSERT INTO categories (name, description)
SELECT 'Milk Tea', 'Classic milk tea drinks'
WHERE NOT EXISTS (
    SELECT 1 FROM categories WHERE LOWER(name) = 'milk tea'
);

INSERT INTO products (name, description, price, category_id, status)
SELECT
    'Okinawa Milk Tea',
    'Rich Okinawa milk tea with brown sugar notes',
    90.00,
    (SELECT category_id FROM categories WHERE LOWER(name) = 'milk tea' LIMIT 1),
    'available'
WHERE NOT EXISTS (
    SELECT 1 FROM products WHERE LOWER(name) = 'okinawa milk tea'
);

INSERT INTO products (name, description, price, category_id, status)
SELECT
    'Taro Milk Tea',
    'Creamy milk tea with sweet taro flavor',
    90.00,
    (SELECT category_id FROM categories WHERE LOWER(name) = 'milk tea' LIMIT 1),
    'available'
WHERE NOT EXISTS (
    SELECT 1 FROM products WHERE LOWER(name) = 'taro milk tea'
);
