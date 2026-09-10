<?php
require_once 'config.php';
require_login();
header('Content-Type: application/json');

$user_id = $_SESSION['user_id'];
$action  = $_POST['action']    ?? '';
$target  = (int)($_POST['target_id'] ?? 0);

// Validasi dasar
if (!$target || $target === $user_id) {
    echo json_encode(['ok' => false, 'msg' => 'Target tidak valid']);
    exit;
}

// Pastikan target user ada
try {
    $chkUser = $pdo->prepare("SELECT id FROM users WHERE id = ?");
    $chkUser->execute([$target]);
    if (!$chkUser->fetch()) {
        echo json_encode(['ok' => false, 'msg' => 'Pengguna tidak ditemukan']);
        exit;
    }
} catch (PDOException $e) {
    echo json_encode(['ok' => false, 'msg' => 'Kesalahan server']);
    exit;
}

try {
    switch ($action) {

        // ── Kirim permintaan pertemanan ──
        case 'send_request':
            $chk = $pdo->prepare("
                SELECT id, status FROM friendships
                WHERE (requester_id = ? AND receiver_id = ?)
                   OR (requester_id = ? AND receiver_id = ?)
            ");
            $chk->execute([$user_id, $target, $target, $user_id]);
            $existing = $chk->fetch();

            if ($existing) {
                $statusMap = [
                    'accepted' => 'Kalian sudah berteman',
                    'pending'  => 'Permintaan sudah terkirim',
                    'rejected' => 'Permintaan sebelumnya ditolak',
                ];
                $msg = $statusMap[$existing['status']] ?? 'Sudah ada permintaan';
                echo json_encode(['ok' => false, 'msg' => $msg]);
                exit;
            }

            $ins = $pdo->prepare("
                INSERT INTO friendships (requester_id, receiver_id, status, created_at, updated_at)
                VALUES (?, ?, 'pending', NOW(), NOW())
            ");
            $ins->execute([$user_id, $target]);
            log_activity($user_id, "Mengirim permintaan pertemanan", $pdo);
            echo json_encode(['ok' => true, 'msg' => 'Permintaan pertemanan terkirim']);
            break;

        // ── Terima permintaan ──
        case 'accept':
            $upd = $pdo->prepare("
                UPDATE friendships
                SET status = 'accepted', updated_at = NOW()
                WHERE requester_id = ? AND receiver_id = ? AND status = 'pending'
            ");
            $upd->execute([$target, $user_id]);

            if ($upd->rowCount() === 0) {
                echo json_encode(['ok' => false, 'msg' => 'Permintaan tidak ditemukan']);
                exit;
            }

            log_activity($user_id, "Menerima permintaan pertemanan", $pdo);
            echo json_encode(['ok' => true, 'msg' => 'Pertemanan diterima!']);
            break;

        // ── Tolak permintaan ──
        case 'reject':
            $upd = $pdo->prepare("
                UPDATE friendships
                SET status = 'rejected', updated_at = NOW()
                WHERE requester_id = ? AND receiver_id = ? AND status = 'pending'
            ");
            $upd->execute([$target, $user_id]);

            if ($upd->rowCount() === 0) {
                echo json_encode(['ok' => false, 'msg' => 'Permintaan tidak ditemukan']);
                exit;
            }

            log_activity($user_id, "Menolak permintaan pertemanan", $pdo);
            echo json_encode(['ok' => true, 'msg' => 'Permintaan ditolak']);
            break;

        // ── Hapus pertemanan ──
        case 'unfriend':
            $del = $pdo->prepare("
                DELETE FROM friendships
                WHERE (requester_id = ? AND receiver_id = ?)
                   OR (requester_id = ? AND receiver_id = ?)
            ");
            $del->execute([$user_id, $target, $target, $user_id]);

            if ($del->rowCount() === 0) {
                echo json_encode(['ok' => false, 'msg' => 'Pertemanan tidak ditemukan']);
                exit;
            }

            log_activity($user_id, "Menghapus pertemanan", $pdo);
            echo json_encode(['ok' => true, 'msg' => 'Pertemanan dihapus']);
            break;

        default:
            echo json_encode(['ok' => false, 'msg' => 'Aksi tidak dikenal']);
    }

} catch (PDOException $e) {
    echo json_encode(['ok' => false, 'msg' => 'Kesalahan database: ' . $e->getMessage()]);
}