<?php
function getUserPreferences(PDO $pdo, int $userId): array
{
    $defaults = ['theme' => 'light', 'sidebar_collapsed' => 0, 'notifications_enabled' => 1];
    if ($userId <= 0) return $defaults;
    try {
        $stmt = $pdo->prepare('SELECT theme, sidebar_collapsed, notifications_enabled FROM user_preferences WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if ($row) {
            return [
                'theme' => in_array($row['theme'], ['light', 'dark'], true) ? $row['theme'] : 'light',
                'sidebar_collapsed' => (int) $row['sidebar_collapsed'] ? 1 : 0,
                'notifications_enabled' => (int) $row['notifications_enabled'] ? 1 : 0,
            ];
        }
    } catch (Throwable $e) {
        // table may not exist yet
    }
    return $defaults;
}
