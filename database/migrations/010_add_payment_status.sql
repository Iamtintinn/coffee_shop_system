ALTER TABLE transactions
    ADD COLUMN payment_status ENUM('pending', 'paid', 'failed') NOT NULL DEFAULT 'paid'
    AFTER payment_method;
