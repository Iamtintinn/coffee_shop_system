ALTER TABLE orders
    ADD COLUMN kitchen_queue_number VARCHAR(16) DEFAULT NULL UNIQUE AFTER order_number;

UPDATE orders o
SET o.kitchen_queue_number = CONCAT('KQ-', LPAD(o.order_id, 3, '0'))
WHERE o.status IN ('pending', 'preparing', 'ready', 'completed')
  AND EXISTS (
      SELECT 1
      FROM transactions t
      WHERE t.order_id = o.order_id
        AND t.payment_status = 'paid'
  )
  AND NOT EXISTS (
      SELECT 1
      FROM transactions t
      WHERE t.order_id = o.order_id
        AND t.payment_status <> 'paid'
  );
