<?php
// ============================================================
//  api_dm.php — Direct Message API
//  Endpoint untuk fitur Pesan antar teman
// ============================================================
error_reporting(0);
header('Content-Type: application/json');
require_once 'config.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$me     = (int)$_SESSION['user_id'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Helper: get avatar src
function get_avatar($profile_photo, $user_id_param = null) {
    if ($profile_photo && $profile_photo !== 'default_avatar.svg') {
        $path = 'uploads/' . $profile_photo;
        if (file_exists($path)) return $path;
    }
    return "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

// Helper: cek apakah dua user berteman
function are_friends($pdo, $me, $other_id) {
    $stmt = $pdo->prepare("
        SELECT id FROM friendships
        WHERE ((requester_id = ? AND receiver_id = ?) OR (requester_id = ? AND receiver_id = ?))
          AND status = 'accepted'
        LIMIT 1
    ");
    $stmt->execute([$me, $other_id, $other_id, $me]);
    return (bool)$stmt->fetch();
}

// ============================================================
// GET: get_conversations — ambil list teman + preview pesan terakhir
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_conversations') {
    try {
        // Langkah 1: Ambil semua teman
        $stmt = $pdo->prepare("
            SELECT u.id, u.username, u.profile_photo
            FROM friendships f
            JOIN users u ON u.id = CASE WHEN f.requester_id = :me THEN f.receiver_id ELSE f.requester_id END
            WHERE (f.requester_id = :me2 OR f.receiver_id = :me3) AND f.status = 'accepted'
        ");
        $stmt->execute([':me' => $me, ':me2' => $me, ':me3' => $me]);
        $friends = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($friends)) {
            echo json_encode(['status' => 'success', 'data' => []]);
            exit;
        }

        // Langkah 2: Untuk tiap teman, ambil 1 pesan terakhir (query sederhana tanpa JSON_SEARCH)
        $result = [];
        foreach ($friends as $f) {
            $fid = (int)$f['id'];

            // Pesan terakhir — query sederhana
            $msg_stmt = $pdo->prepare("
                SELECT message, attachment_type, attachment_name, created_at, sender_id
                FROM direct_messages
                WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)
                ORDER BY id DESC
                LIMIT 1
            ");
            $msg_stmt->execute([$me, $fid, $fid, $me]);
            $last = $msg_stmt->fetch(PDO::FETCH_ASSOC);

            // Hitung unread — query sederhana
            $unread_stmt = $pdo->prepare("
                SELECT COUNT(*) FROM direct_messages
                WHERE sender_id = ? AND receiver_id = ? AND is_read = 0
            ");
            $unread_stmt->execute([$fid, $me]);
            $unread = (int)$unread_stmt->fetchColumn();

            $preview = 'Belum ada pesan';
            $last_time = '';
            $is_mine = false;

            if ($last) {
                $is_mine = ((int)$last['sender_id'] === $me);
                $last_time = date('H:i', strtotime($last['created_at']));

                if (!empty($last['message'])) {
                    $rawMsg = $last['message'];
                    // Hapus blok [REPLY...] dari preview
                    if (preg_match('/^\[REPLY(?:|:\d+)\][\s\S]*?\[\/REPLY\]\r?\n([\s\S]*)$/u', $rawMsg, $rm)) {
                        $rawMsg = trim($rm[1]);
                    }
                    $preview = mb_substr(htmlspecialchars($rawMsg), 0, 50) . (mb_strlen($rawMsg) > 50 ? '...' : '');
                } elseif ($last['attachment_type'] === 'image') {
                    $preview = 'Foto';
                } elseif ($last['attachment_type'] === 'document') {
                    $preview = htmlspecialchars($last['attachment_name'] ?? 'Dokumen');
                } elseif ($last['attachment_type'] === 'audio') {
                    $preview = 'Audio';
                }
            }

            $result[] = [
                'id'        => $fid,
                'username'  => htmlspecialchars($f['username']),
                'avatar'    => get_avatar($f['profile_photo']),
                'preview'   => $preview,
                'last_time' => $last_time,
                'unread'    => $unread,
                'is_mine'   => $is_mine,
                'sort_key'  => $last ? $last['created_at'] : '0000-00-00 00:00:00',
            ];
        }

        // Sort: pesan terbaru di atas
        usort($result, fn($a, $b) => strcmp($b['sort_key'], $a['sort_key']));

        // Hapus sort_key sebelum dikirim ke client
        foreach ($result as &$r) unset($r['sort_key']);

        echo json_encode(['status' => 'success', 'data' => $result]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'DB error: ' . $e->getMessage()]);
        exit;
    }
}

// ============================================================
// GET: get_messages — ambil semua pesan dengan 1 teman
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_messages') {
    $friend_id = (int)($_GET['friend_id'] ?? 0);
    if ($friend_id <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'friend_id tidak valid']);
        exit;
    }
    if (!are_friends($pdo, $me, $friend_id)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Anda bukan teman dengan pengguna ini']);
        exit;
    }

    try {
        // Mark as read dulu
        $pdo->prepare("UPDATE direct_messages SET is_read = 1 WHERE sender_id = ? AND receiver_id = ? AND is_read = 0")
            ->execute([$friend_id, $me]);

        $stmt = $pdo->prepare("
            SELECT dm.id, dm.sender_id, dm.message, dm.attachment_path,
                   dm.attachment_type, dm.attachment_name, dm.created_at
            FROM direct_messages dm
            WHERE ((dm.sender_id = ? AND dm.receiver_id = ?) OR (dm.sender_id = ? AND dm.receiver_id = ?))
              AND (dm.deleted_by IS NULL OR JSON_SEARCH(dm.deleted_by, 'one', ?) IS NULL)
            ORDER BY dm.created_at ASC
        ");
        $stmt->execute([$me, $friend_id, $friend_id, $me, (string)$me]);
        $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $formatted = [];
        foreach ($messages as $m) {
            $row = [
                'id'              => (int)$m['id'],
                'is_me'           => ($m['sender_id'] == $me),
                'message'         => htmlspecialchars($m['message'] ?? ''),
                'attachment_path' => $m['attachment_path'] ? htmlspecialchars($m['attachment_path']) : null,
                'attachment_type' => $m['attachment_type'],
                'attachment_name' => htmlspecialchars($m['attachment_name'] ?? ''),
                'created_at'      => date('d M, H:i', strtotime($m['created_at'])),
                'created_at_raw'  => $m['created_at'],
                'time_only'       => date('H:i', strtotime($m['created_at'])),
            ];
            $formatted[] = $row;
        }

        echo json_encode(['status' => 'success', 'data' => $formatted]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal mengambil pesan']);
        exit;
    }
}

// ============================================================
// POST: send_message — kirim pesan teks
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send_message') {
    $friend_id = (int)($_POST['friend_id'] ?? 0);
    $message   = trim($_POST['message'] ?? '');

    if ($friend_id <= 0 || empty($message)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Data tidak lengkap']);
        exit;
    }
    if (!are_friends($pdo, $me, $friend_id)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Anda bukan teman dengan pengguna ini']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO direct_messages (sender_id, receiver_id, message) VALUES (?, ?, ?)");
        $stmt->execute([$me, $friend_id, $message]);
        $new_id = $pdo->lastInsertId();

        echo json_encode(['status' => 'success', 'id' => $new_id]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal mengirim pesan']);
        exit;
    }
}

// ============================================================
// POST: send_attachment — kirim file (gambar/dokumen/audio)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send_attachment') {
    $friend_id = (int)($_POST['friend_id'] ?? 0);

    if ($friend_id <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'friend_id tidak valid']);
        exit;
    }
    if (!are_friends($pdo, $me, $friend_id)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Anda bukan teman dengan pengguna ini']);
        exit;
    }
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'File tidak valid atau terlalu besar']);
        exit;
    }

    $file = $_FILES['file'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $image_types    = ['image/jpeg','image/png','image/gif','image/webp'];
    $document_types = ['application/pdf','application/msword',
                       'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                       'application/vnd.ms-excel',
                       'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                       'application/vnd.ms-powerpoint',
                       'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                       'text/plain','application/zip','application/x-rar-compressed',
                       'image/jpeg','image/png','image/gif','image/webp'];
    $audio_types    = ['audio/mpeg','audio/wav','audio/ogg','audio/mp4','audio/aac'];

    if (in_array($mime, $image_types)) {
        $att_type = 'image';
        $max_size = 10 * 1024 * 1024; // 10 MB
    } elseif (in_array($mime, $audio_types)) {
        $att_type = 'audio';
        $max_size = 10 * 1024 * 1024; // 10 MB
    } elseif (in_array($mime, $document_types)) {
        $att_type = 'document';
        $max_size = 20 * 1024 * 1024; // 20 MB
    } else {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Tipe file tidak didukung']);
        exit;
    }

    if ($file['size'] > $max_size) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'File terlalu besar']);
        exit;
    }

    // Simpan ke uploads/dm/
    $dm_dir = 'uploads/dm/';
    if (!is_dir($dm_dir)) mkdir($dm_dir, 0755, true);

    $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = 'dm_' . $me . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . strtolower($ext);
    $dest     = $dm_dir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal menyimpan file']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO direct_messages (sender_id, receiver_id, attachment_path, attachment_type, attachment_name)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$me, $friend_id, $dest, $att_type, $file['name']]);
        $new_id = $pdo->lastInsertId();

        echo json_encode(['status' => 'success', 'id' => $new_id, 'path' => $dest]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal menyimpan attachment ke database']);
        exit;
    }
}

// ============================================================
// POST: clear_chat — hapus semua pesan (soft delete untuk diri sendiri)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'clear_chat') {
    $friend_id = (int)($_POST['friend_id'] ?? 0);
    if ($friend_id <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'friend_id tidak valid']);
        exit;
    }

    try {
        // Ambil semua pesan antara kita
        $stmt = $pdo->prepare("
            SELECT id, deleted_by FROM direct_messages
            WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)
        ");
        $stmt->execute([$me, $friend_id, $friend_id, $me]);
        $msgs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $upd = $pdo->prepare("UPDATE direct_messages SET deleted_by = ? WHERE id = ?");
        foreach ($msgs as $msg) {
            $deleted = json_decode($msg['deleted_by'] ?? '[]', true) ?: [];
            if (!in_array((string)$me, $deleted)) {
                $deleted[] = (string)$me;
            }
            $upd->execute([json_encode($deleted), $msg['id']]);
        }

        echo json_encode(['status' => 'success']);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal menghapus chat']);
        exit;
    }
}

// ============================================================
// POST: delete_messages — hapus pesan terpilih
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_messages') {
    $ids_raw = $_POST['ids'] ?? '';
    $ids = array_filter(array_map('intval', explode(',', $ids_raw)));

    if (empty($ids)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Tidak ada pesan yang dipilih']);
        exit;
    }

    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("
            SELECT id, deleted_by, sender_id, receiver_id FROM direct_messages
            WHERE id IN ($placeholders)
              AND (sender_id = ? OR receiver_id = ?)
        ");
        $stmt->execute([...$ids, $me, $me]);
        $msgs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $upd = $pdo->prepare("UPDATE direct_messages SET deleted_by = ? WHERE id = ?");
        foreach ($msgs as $msg) {
            $deleted = json_decode($msg['deleted_by'] ?? '[]', true) ?: [];
            if (!in_array((string)$me, $deleted)) {
                $deleted[] = (string)$me;
            }
            $upd->execute([json_encode($deleted), $msg['id']]);
        }

        echo json_encode(['status' => 'success', 'deleted_count' => count($msgs)]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal menghapus pesan']);
        exit;
    }
}

// ============================================================
// GET: get_friend_info — ambil info teman
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_friend_info') {
    $friend_id = (int)($_GET['friend_id'] ?? 0);
    if ($friend_id <= 0 || !are_friends($pdo, $me, $friend_id)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Tidak ada akses']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("SELECT id, username, email, profile_photo FROM users WHERE id = ?");
        $stmt->execute([$friend_id]);
        $f = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$f) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'User tidak ditemukan']);
            exit;
        }

        // Hitung tugas
        $task_stmt = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND status = 'Completed'");
        $task_stmt->execute([$friend_id]);
        $completed = (int)$task_stmt->fetchColumn();

        $task_stmt2 = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE user_id = ?");
        $task_stmt2->execute([$friend_id]);
        $total = (int)$task_stmt2->fetchColumn();

        echo json_encode([
            'status'    => 'success',
            'data'      => [
                'id'           => (int)$f['id'],
                'username'     => htmlspecialchars($f['username']),
                'avatar'       => get_avatar($f['profile_photo']),
                'total_tasks'  => $total,
                'completed'    => $completed,
                'joined'       => '',
            ]
        ]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal mengambil info']);
        exit;
    }
}

// ============================================================
// GET: check_new_messages — cek pesan baru dari semua teman
// Digunakan untuk sistem notifikasi
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'check_new_messages') {
    $last_id = (int)($_GET['last_id'] ?? 0);

    try {
        // Ambil pesan baru yang dikirim ke saya (bukan dari saya) sejak last_id
        $stmt = $pdo->prepare("
            SELECT dm.id, dm.message, dm.attachment_type, dm.sender_id,
                   u.username AS sender_name, u.profile_photo
            FROM direct_messages dm
            JOIN users u ON u.id = dm.sender_id
            WHERE dm.receiver_id = :me
              AND dm.id > :last_id
            ORDER BY dm.id ASC
            LIMIT 10
        ");
        $stmt->execute([':me' => $me, ':last_id' => $last_id]);
        $new_msgs = $stmt->fetchAll();

        $result = [];
        foreach ($new_msgs as $msg) {
            $body = $msg['message'];
            if (!$body) {
                $body = $msg['attachment_type'] === 'image' ? '📷 Foto' :
                        ($msg['attachment_type'] === 'document' ? '📄 Dokumen' :
                        ($msg['attachment_type'] === 'audio' ? '🎵 Audio' : 'Lampiran'));
            }
            $result[] = [
                'id'          => (int)$msg['id'],
                'sender_id'   => (int)$msg['sender_id'],
                'sender_name' => htmlspecialchars($msg['sender_name']),
                'body'        => htmlspecialchars(mb_substr($body, 0, 80)),
                'avatar'      => get_avatar($msg['profile_photo']),
            ];
        }

        echo json_encode(['status' => 'success', 'messages' => $result]);
        exit;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Gagal cek pesan baru']);
        exit;
    }
}

http_response_code(400);
echo json_encode(['status' => 'error', 'message' => 'Action tidak dikenali']);
exit;
