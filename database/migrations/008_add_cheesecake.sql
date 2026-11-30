USE coffee_shop_db;

INSERT INTO products (name, description, price, category_id, image, status)
SELECT
    'Cheesecake',
    'Creamy cheesecake with a buttery biscuit base',
    90.00,
    COALESCE(
        (SELECT category_id FROM categories WHERE LOWER(name) = 'desserts' LIMIT 1),
        (SELECT category_id FROM categories WHERE LOWER(name) = 'pastries' LIMIT 1),
        (SELECT category_id FROM categories WHERE LOWER(name) = 'food' LIMIT 1)
    ),
    'assets/images/cheesecake.svg',
    'available'
WHERE NOT EXISTS (
    SELECT 1 FROM products WHERE LOWER(name) = 'cheesecake'
);
