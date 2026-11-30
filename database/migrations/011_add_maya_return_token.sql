ALTER TABLE transactions
    ADD COLUMN maya_return_token_hash CHAR(64) DEFAULT NULL
    AFTER payment_status;
