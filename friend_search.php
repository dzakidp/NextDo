<?php
require_once 'config.php';
require_login();
header('Content-Type: application/json');

$user_id = $_SESSION['user_id'];
$q = isset($_GET['q']) ? trim($_GET['q']) : '';

if (strlen($q) < 2) {
    echo json_encode([]);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.username,
            u.profile_photo,
            COALESCE(f.status, 'none') AS friendship_status,
            CASE
                WHEN f.requester_id = :me  THEN 'sent'
                WHEN f.receiver_id  = :me2 THEN 'received'
                ELSE 'none'
            END AS my_role
        FROM users u
        LEFT JOIN friendships f
               ON (f.requester_id = u.id  AND f.receiver_id  = :me3)
               OR (f.requester_id = :me4  AND f.receiver_id  = u.id)
        WHERE u.id != :me5
          AND u.username LIKE :q
        ORDER BY
            CASE COALESCE(f.status, 'none')
                WHEN 'accepted' THEN 1
                WHEN 'pending'  THEN 2
                ELSE 3
            END,
            u.username ASC
        LIMIT 15
    ");
    $stmt->execute([
        ':me'  => $user_id,
        ':me2' => $user_id,
        ':me3' => $user_id,
        ':me4' => $user_id,
        ':me5' => $user_id,
        ':q'   => '%' . $q . '%',
    ]);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($users);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([]);
}