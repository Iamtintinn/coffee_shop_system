USE coffee_shop_db;

UPDATE products
SET name = 'Cookies',
    description = 'Freshly baked cookies',
    image = 'assets/images/cookies.svg'
WHERE LOWER(name) = 'croissant';

UPDATE order_items
SET product_name = 'Cookies'
WHERE LOWER(product_name) = 'croissant';

UPDATE ingredients
SET name = 'Cookie Dough'
WHERE name = 'Croissant Dough';
