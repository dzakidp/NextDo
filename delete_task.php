<?php
require_once 'config.php';
require_login();

if (isset($_GET['id'])) {
    $task_id = (int)$_GET['id'];
    $user_id = $_SESSION['user_id'];

    try {
        $stmt = $pdo->prepare("
            SELECT t.id, t.title, t.user_id AS owner_id, t.scope
            FROM tasks t
            LEFT JOIN task_members tm ON tm.task_id = t.id AND tm.user_id = ?
            WHERE t.id = ?
              AND (t.user_id = ? OR tm.user_id = ?)
        ");
        $stmt->execute([$user_id, $task_id, $user_id, $user_id]);
        $task = $stmt->fetch();

        if ($task) {
            $pdo->beginTransaction();

            if ((int)$task['owner_id'] === (int)$user_id) {
                // Owner → hapus task sepenuhnya
                // Ambil semua anggota SEBELUM dihapus untuk dikirim log
                $members_stmt = $pdo->prepare("SELECT user_id FROM task_members WHERE task_id = ?");
                $members_stmt->execute([$task_id]);
                $member_ids = $members_stmt->fetchAll(PDO::FETCH_COLUMN);

                // Hapus task (CASCADE akan hapus task_members juga)
                $pdo->prepare("DELETE FROM tasks WHERE id = ? AND user_id = ?")
                    ->execute([$task_id, $user_id]);

                $pdo->commit();

                // Log ke owner sendiri
                log_activity($user_id, "Menghapus tugas: " . $task['title'], $pdo);

                // Log ke semua anggota — beri tahu task dihapus oleh owner
                if ($task['scope'] === 'group' && !empty($member_ids)) {
                    foreach ($member_ids as $mid) {
                        log_activity(
                            (int)$mid,
                            "Tugas kelompok dihapus: " . $task['title'],
                            $pdo,
                            $user_id  // actor = owner yang menghapus
                        );
                    }
                }

                $_SESSION['success'] = "Tugas berhasil dihapus.";

            } else {
                // Anggota → hanya keluar dari task_members
                $pdo->prepare("DELETE FROM task_members WHERE task_id = ? AND user_id = ?")
                    ->execute([$task_id, $user_id]);

                // Ambil owner untuk dikirim log
                $owner_id = (int)$task['owner_id'];

                $pdo->commit();

                // Log ke diri sendiri (anggota yang keluar)
                log_activity($user_id, "Keluar dari tugas kelompok: " . $task['title'], $pdo);

                // Log ke owner — beri tahu ada anggota yang keluar
                log_activity(
                    $owner_id,
                    "Anggota keluar dari tugas kelompok: " . $task['title'],
                    $pdo,
                    $user_id  // actor = anggota yang keluar
                );

                $_SESSION['success'] = "Kamu berhasil keluar dari tugas kelompok.";
            }

        } else {
            $_SESSION['error'] = "Tugas tidak ditemukan atau Anda tidak memiliki akses.";
        }

    } catch (PDOException $e) {
        $pdo->rollBack();
        $_SESSION['error'] = "Gagal menghapus tugas: " . $e->getMessage();
    }
}

header("Location: dashboard.php");
exit;