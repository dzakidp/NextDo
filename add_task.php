<?php
require_once 'config.php';
require_login();

$user_id = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title            = sanitize_input($_POST['title']);
    $description      = sanitize_input($_POST['description'] ?? '');
    $priority         = sanitize_input($_POST['priority'] ?? 'Medium');
    $category         = sanitize_input($_POST['category'] ?? 'General');
    $deadline         = !empty($_POST['deadline']) ? $_POST['deadline'] : null;
    $reminder_minutes = isset($_POST['reminder_minutes']) ? (int)$_POST['reminder_minutes'] : 0;
    $scope            = isset($_POST['scope']) && $_POST['scope'] === 'group' ? 'group' : 'personal';
    $member_ids       = isset($_POST['member_ids']) && is_array($_POST['member_ids'])
                        ? array_map('intval', $_POST['member_ids'])
                        : [];

    if (empty($title)) {
        $_SESSION['error'] = "Judul tugas tidak boleh kosong.";
        header("Location: dashboard.php");
        exit;
    }

    if (!in_array($priority, ['Low', 'Medium', 'High'])) $priority = 'Medium';
    if ($scope === 'personal') $member_ids = [];

    try {
        $formatted_deadline = $deadline ? date('Y-m-d H:i:s', strtotime($deadline)) : null;

        $pdo->beginTransaction();

        // Insert 1 task — milik owner
        $stmt = $pdo->prepare("
            INSERT INTO tasks (user_id, owner_id, title, description, priority, category, deadline, reminder_minutes, scope)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $user_id, $user_id, $title, $description,
            $priority, $category, $formatted_deadline,
            $reminder_minutes, $scope
        ]);
        $task_id = $pdo->lastInsertId();

        $valid_members = [];
        if ($scope === 'group' && !empty($member_ids)) {
            // Validasi: anggota harus teman accepted
            $placeholders = implode(',', array_fill(0, count($member_ids), '?'));
            $valid_stmt = $pdo->prepare("
                SELECT u.id FROM users u
                JOIN friendships f
                    ON (f.requester_id = u.id AND f.receiver_id = ?)
                    OR (f.requester_id = ? AND f.receiver_id = u.id)
                WHERE f.status = 'accepted'
                  AND u.id IN ($placeholders)
            ");
            $valid_stmt->execute(array_merge([$user_id, $user_id], $member_ids));
            $valid_members = $valid_stmt->fetchAll(PDO::FETCH_COLUMN);

            $ins_member = $pdo->prepare("INSERT IGNORE INTO task_members (task_id, user_id) VALUES (?, ?)");
            foreach ($valid_members as $mid) {
                if ((int)$mid !== (int)$user_id) {
                    $ins_member->execute([$task_id, $mid]);
                }
            }
        }

        $pdo->commit();

        // ── Log aktivitas ──────────────────────────────────────────
        $action_label = $scope === 'group' ? ' (Kelompok)' : '';
        // Log ke diri sendiri (owner)
        log_activity($user_id, "Menambahkan tugas: {$title}{$action_label}", $pdo);

        // Log ke semua anggota kelompok — dengan info siapa yang buat
        if ($scope === 'group' && !empty($valid_members)) {
            $actor_name = get_username_by_id($user_id, $pdo);
            foreach ($valid_members as $mid) {
                if ((int)$mid !== (int)$user_id) {
                    log_activity(
                        (int)$mid,
                        "Menambahkan tugas: {$title} (Kelompok)",
                        $pdo,
                        $user_id   // actor_id = si pembuat
                    );
                }
            }
        }
        // ───────────────────────────────────────────────────────────

        $_SESSION['success'] = "Tugas berhasil ditambahkan.";

    } catch (PDOException $e) {
        $pdo->rollBack();
        $_SESSION['error'] = "Gagal menambahkan tugas: " . $e->getMessage();
    }
}

header("Location: dashboard.php");
exit;