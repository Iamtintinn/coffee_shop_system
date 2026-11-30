USE coffee_shop_db;

INSERT INTO users (username, email, password, full_name, role, status) VALUES
('admin', 'admin@coffeeshop.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Administrator', 'admin', 'active');

INSERT INTO categories (name, description) VALUES
('Coffee', 'Brewed coffee and espresso-based drinks'),
('Frappe', 'Blended iced coffee drinks'),
('Pastries', 'Baked goods and snacks'),
('Tea', 'Hot and iced tea beverages'),
('Add-ons', 'Extra shots, syrups, and toppings'),
('Milk Tea', 'Classic milk tea drinks');

INSERT INTO products (name, description, price, category_id, status) VALUES
('Americano', 'Espresso shots topped with hot water', 80.00, 1, 'available'),
('Latte', 'Espresso with steamed milk', 100.00, 1, 'available'),
('Cappuccino', 'Espresso with steamed milk foam', 100.00, 1, 'available'),
('Caramel Macchiato', 'Vanilla syrup, steamed milk, espresso, caramel drizzle', 120.00, 1, 'available'),
('Spanish Latte', 'Espresso with condensed milk', 110.00, 1, 'available'),
('Mocha Frappe', 'Chocolate, coffee, milk blended with ice', 130.00, 2, 'available'),
('Caramel Frappe', 'Caramel, coffee, milk blended with ice', 130.00, 2, 'available'),
('Cookies & Cream Frappe', 'Cookies, coffee, milk blended with ice', 140.00, 2, 'available'),
('Matcha Latte', 'Premium matcha powder with steamed milk', 110.00, 4, 'available'),
('Iced Tea', 'Freshly brewed iced tea', 60.00, 4, 'available'),
('Cookies', 'Freshly baked cookies', 70.00, 3, 'available'),
('Blueberry Muffin', 'Soft blueberry muffin', 60.00, 3, 'available'),
('Cheesecake', 'Creamy cheesecake with a buttery biscuit base', 90.00, 3, 'available'),
('Okinawa Milk Tea', 'Rich Okinawa milk tea with brown sugar notes', 90.00, 6, 'available'),
('Taro Milk Tea', 'Creamy milk tea with sweet taro flavor', 90.00, 6, 'available');

INSERT INTO ingredients (name, category, stock_quantity, unit, min_stock_level) VALUES
('Coffee Beans', 'Coffee Beans', 5000, 'grams', 1000),
('Milk', 'Dairy', 8000, 'ml', 2000),
('Sugar', 'Sweeteners', 3000, 'grams', 500),
('Vanilla Syrup', 'Syrups', 1000, 'ml', 200),
('Caramel Syrup', 'Syrups', 800, 'ml', 200),
('Chocolate Syrup', 'Syrups', 600, 'ml', 200),
('Matcha Powder', 'Powders', 400, 'grams', 100),
('Ice', 'Other', 10000, 'grams', 3000),
('Cookie Dough', 'Bakery', 10, 'pieces', 5),
('Blueberry Muffin', 'Bakery', 8, 'pieces', 5);

INSERT INTO product_ingredients (product_id, ingredient_id, quantity) VALUES
(1, 1, 18),
(2, 1, 18), (2, 2, 180),
(3, 1, 18), (3, 2, 120),
(4, 1, 18), (4, 2, 180), (4, 4, 15), (4, 5, 15),
(5, 1, 18), (5, 2, 150), (5, 3, 10),
(6, 1, 18), (6, 2, 150), (6, 6, 20), (6, 8, 150),
(7, 1, 18), (7, 2, 150), (7, 5, 20), (7, 8, 150),
(8, 1, 18), (8, 2, 150), (8, 6, 15), (8, 8, 150),
(9, 7, 5), (9, 2, 180),
(10, 3, 10), (10, 8, 150),
(11, 9, 1),
(12, 10, 1);

INSERT INTO customers (customer_id, name, status) VALUES
(1, 'Maria Santos', 'active'),
(2, 'Juan Dela Cruz', 'active'),
(3, 'Ana Gonzales', 'active'),
(4, 'Pedro Reyes', 'active'),
(5, 'Lisa Chan', 'active'),
(6, 'Carlos Mendoza', 'active');

INSERT INTO orders (customer_name, customer_id, user_id, total_amount, status, created_at) VALUES
('Maria Santos', 1, 1, 230.00, 'completed', '2026-07-27 08:15:00'),
('Juan Dela Cruz', 2, 1, 180.00, 'completed', '2026-07-27 09:30:00'),
('Walk-in Customer', NULL, 1, 100.00, 'pending', '2026-07-27 10:00:00'),
('Ana Gonzales', 3, 1, 260.00, 'preparing', '2026-07-27 10:15:00'),
('Pedro Reyes', 4, 1, 130.00, 'ready', '2026-07-27 10:30:00'),
('Walk-in Customer', NULL, 1, 200.00, 'pending', '2026-07-27 10:45:00'),
('Lisa Chan', 5, 1, 310.00, 'completed', '2026-07-27 11:00:00'),
('Carlos Mendoza', 6, 1, 150.00, 'completed', '2026-07-26 14:00:00');

INSERT INTO order_items (order_id, product_id, product_name, quantity, price) VALUES
(1, 3, 'Cappuccino', 1, 100.00),
(1, 4, 'Caramel Macchiato', 1, 120.00),
(2, 1, 'Americano', 1, 80.00),
(2, 11, 'Cookies', 1, 70.00),
(3, 2, 'Latte', 1, 100.00),
(4, 6, 'Mocha Frappe', 1, 130.00),
(4, 8, 'Cookies & Cream Frappe', 1, 140.00),
(5, 7, 'Caramel Frappe', 1, 130.00),
(6, 2, 'Latte', 2, 100.00),
(7, 5, 'Spanish Latte', 1, 110.00),
(7, 4, 'Caramel Macchiato', 1, 120.00),
(7, 12, 'Blueberry Muffin', 1, 60.00),
(8, 1, 'Americano', 1, 80.00),
(8, 11, 'Cookies', 1, 70.00);

INSERT INTO transactions (order_id, amount, payment_method, created_at) VALUES
(1, 230.00, 'cash', '2026-07-27 08:15:00'),
(2, 180.00, 'gcash', '2026-07-27 09:30:00'),
(7, 310.00, 'card', '2026-07-27 11:00:00'),
(8, 150.00, 'cash', '2026-07-26 14:00:00');

INSERT INTO discounts (discount_id, name, code, description, type, value, minimum_purchase, status) VALUES
(1, 'Senior Citizen Discount', 'SENIOR', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'),
(2, 'PWD Discount', 'PWD', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'),
(3, 'Student Discount', 'STUDENT', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive'),
(4, 'Employee Discount', 'EMPLOYEE', 'Configure the value to enable this POS discount.', 'percentage', 0, 0, 'inactive');
