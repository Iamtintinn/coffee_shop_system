ALTER TABLE transactions
    MODIFY COLUMN payment_method ENUM('cash', 'card', 'gcash', 'qrph', 'maya') NOT NULL DEFAULT 'cash';
