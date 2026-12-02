ALTER TABLE transactions
    MODIFY COLUMN payment_method ENUM('cash', 'card', 'gcash', 'qrph', 'maya', 'bank_payment') NOT NULL DEFAULT 'cash';
