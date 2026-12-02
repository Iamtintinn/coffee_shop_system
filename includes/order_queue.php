<?php

function assignKitchenQueueNumber(PDO $pdo, int $orderId): string
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Kitchen queue assignment must be part of an order transaction.');
    }

    $orderStmt = $pdo->prepare("
        SELECT kitchen_queue_number, status
        FROM orders
        WHERE order_id = ?
        FOR UPDATE
    ");
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch();
    if (!$order || $order['status'] === 'cancelled') {
        throw new RuntimeException('This order is not eligible for the kitchen queue.');
    }

    $paymentStmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN payment_status = 'paid' THEN 1 ELSE 0 END) AS paid_count,
            SUM(CASE WHEN payment_status <> 'paid' THEN 1 ELSE 0 END) AS unpaid_count
        FROM transactions
        WHERE order_id = ?
    ");
    $paymentStmt->execute([$orderId]);
    $payment = $paymentStmt->fetch();
    if ((int) ($payment['paid_count'] ?? 0) < 1 || (int) ($payment['unpaid_count'] ?? 0) > 0) {
        throw new RuntimeException('Payment must be completed before assigning a kitchen queue number.');
    }

    if (!empty($order['kitchen_queue_number'])) {
        return (string) $order['kitchen_queue_number'];
    }

    $queueNumber = 'KQ-' . str_pad((string) $orderId, 3, '0', STR_PAD_LEFT);
    $updateStmt = $pdo->prepare("
        UPDATE orders
        SET kitchen_queue_number = ?
        WHERE order_id = ? AND kitchen_queue_number IS NULL
    ");
    $updateStmt->execute([$queueNumber, $orderId]);
    if ($updateStmt->rowCount() !== 1) {
        throw new RuntimeException('Unable to assign a unique kitchen queue number.');
    }

    return $queueNumber;
}
