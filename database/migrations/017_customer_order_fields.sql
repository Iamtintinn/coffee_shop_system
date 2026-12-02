ALTER TABLE orders
    ADD COLUMN order_number VARCHAR(32) DEFAULT NULL UNIQUE AFTER order_id,
    ADD COLUMN customer_phone VARCHAR(20) DEFAULT NULL AFTER customer_name,
    ADD COLUMN order_notes TEXT DEFAULT NULL AFTER customer_phone;
