<?php
error_reporting(0); // Mencegah output HTML error dari server yang merusak JSON
header('Content-Type: application/json');
require_once 'config.php';

// Endpoint harus diakses oleh user yang login
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$user_id = $_SESSION['user_id'];
$action = isset($_GET['action']) ? $_GET['action'] : '';
$task_id = isset($_GET['task_id']) ? (int)$_GET['task_id'] : 0;

if ($task_id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Task ID tidak valid']);
    exit;
}

// ======================================================================
// Validasi: Pastikan user berhak mengakses task ini
// User berhak jika dia adalah pembuat task, atau anggota task
// ======================================================================
$is_authorized = false;
try {
    // Cek pembuat task (owner)
    $stmt = $pdo->prepare("SELECT user_id, scope FROM tasks WHERE id = ?");
    $stmt->execute([$task_id]);
    $task = $stmt->fetch();

    if ($task) {
        if ($task['user_id'] == $user_id) {
            $is_authorized = true;
        } else if ($task['scope'] === 'group') {
            // Cek apakah member
            $member_stmt = $pdo->prepare("SELECT id FROM task_members WHERE task_id = ? AND user_id = ?");
            $member_stmt->execute([$task_id, $user_id]);
            if ($member_stmt->fetch()) {
                $is_authorized = true;
            }
        }
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error']);
    exit;
}

if (!$is_authorized) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Anda tidak memiliki akses ke diskusi tugas ini.']);
    exit;
}

// ======================================================================
// HANDLE ACTION
// ======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_chats') {
    // Ambil data chat
    try {
        $stmt = $pdo->prepare("
            SELECT tc.id, tc.message, tc.created_at, tc.user_id, u.username, u.profile_photo
            FROM task_chats tc
            JOIN users u ON u.id = tc.user_id
            WHERE tc.task_id = ?
            ORDER BY tc.created_at ASC
        ");
        $stmt->execute([$task_id]);
        $chats = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Format data supaya frontend mudah
        $formatted_chats = [];
        foreach ($chats as $c) {
            $avatar_src = 'uploads/' . $c['profile_photo'];
            if ($c['profile_photo'] === 'default_avatar.svg' || !file_exists($avatar_src)) {
                $avatar_src = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
            }

            $formatted_chats[] = [
                'id' => $c['id'],
                'user_id' => $c['user_id'],
                'is_me' => ($c['user_id'] == $user_id),
                'username' => htmlspecialchars($c['username']),
                'avatar' => $avatar_src,
                'message' => htmlspecialchars($c['message']),
                'created_at' => date('d M H:i', strtotime($c['created_at']))
            ];
        }

        echo json_encode(['status' => 'success', 'data' => $formatted_chats]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal mengambil chat']);
        exit;
    }

} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send_chat') {
    // Simpan data chat
    // Gunakan $_POST standar agar lebih aman di hosting
    $message = isset($_POST['message']) ? trim($_POST['message']) : '';

    if (empty($message)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Pesan tidak boleh kosong']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO task_chats (task_id, user_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$task_id, $user_id, $message]);

        echo json_encode(['status' => 'success', 'message' => 'Terkirim']);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal mengirim chat']);
        exit;
    }
} else {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
    exit;
}
