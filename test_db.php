<?php
// FILE SEMENTARA UNTUK DEBUG - HAPUS SETELAH SELESAI
session_start();
require_once 'config.php';

header('Content-Type: application/json');

$start = microtime(true);

try {
    // Test 1: Koneksi
    $t1 = microtime(true);
    $pdo->query("SELECT 1");
    $conn_time = round((microtime(true) - $t1) * 1000, 1);

    // Test 2: Ambil teman (jika ada session)
    $me = $_SESSION['user_id'] ?? null;
    
    $friend_count = 0;
    $last_msg = null;
    $query_time = 0;
    
    if ($me) {
        $t2 = microtime(true);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM friendships WHERE (requester_id = ? OR receiver_id = ?) AND status = 'accepted'");
        $stmt->execute([$me, $me]);
        $friend_count = (int)$stmt->fetchColumn();
        $query_time = round((microtime(true) - $t2) * 1000, 1);
        
        // Test 3: Ambil 1 pesan
        $t3 = microtime(true);
        $stmt2 = $pdo->prepare("SELECT id, message, created_at FROM direct_messages WHERE sender_id = ? OR receiver_id = ? ORDER BY id DESC LIMIT 1");
        $stmt2->execute([$me, $me]);
        $last_msg = $stmt2->fetch(PDO::FETCH_ASSOC);
        $msg_time = round((microtime(true) - $t3) * 1000, 1);
    }

    $total = round((microtime(true) - $start) * 1000, 1);

    echo json_encode([
        'status'       => 'ok',
        'logged_in_as' => $me,
        'conn_ms'      => $conn_time,
        'friend_count' => $friend_count,
        'query_ms'     => $query_time ?? 0,
        'msg_query_ms' => $msg_time ?? 0,
        'total_ms'     => $total,
        'last_msg'     => $last_msg ? ['id' => $last_msg['id'], 'preview' => substr($last_msg['message'] ?? '', 0, 30), 'at' => $last_msg['created_at']] : null,
    ], JSON_PRETTY_PRINT);
} catch (Exception $e) {
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage(),
        'total_ms' => round((microtime(true) - $start) * 1000, 1),
    ]);
}
