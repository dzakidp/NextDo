<?php
require_once 'config.php';
require_login();

$user_id = $_SESSION['user_id'];
$task    = null;

// Helper: ambil semua penerima log task kelompok (owner + anggota)
function get_task_recipients(int $task_id, PDO $pdo): array {
    $stmt = $pdo->prepare("
        SELECT DISTINCT u.id FROM users u
        WHERE u.id = (SELECT user_id FROM tasks WHERE id = ?)
        UNION
        SELECT DISTINCT tm.user_id FROM task_members tm WHERE tm.task_id = ?
    ");
    $stmt->execute([$task_id, $task_id]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

// Helper: kirim log ke semua pihak terkait task
function log_to_all(int $actor_id, int $task_id, string $action, PDO $pdo): void {
    $recipients = get_task_recipients($task_id, $pdo);
    foreach ($recipients as $uid) {
        log_activity((int)$uid, $action, $pdo, $actor_id);
    }
}

// ══════════════════════════════════════════
// 1. Toggle status (checkbox di dashboard)
// ══════════════════════════════════════════
if (isset($_GET['toggle_id'])) {
    $task_id = (int)$_GET['toggle_id'];

    try {
        $stmt = $pdo->prepare("
            SELECT t.id, t.title, t.status, t.scope, t.owner_id, t.user_id
            FROM tasks t
            WHERE t.id = ?
              AND (
                  t.user_id = ?
                  OR EXISTS (SELECT 1 FROM task_members tm WHERE tm.task_id = t.id AND tm.user_id = ?)
              )
            LIMIT 1
        ");
        $stmt->execute([$task_id, $user_id, $user_id]);
        $task = $stmt->fetch();

        if ($task) {
            $new_status   = ($task['status'] === 'Pending') ? 'Completed' : 'Pending';
            $completed_at = ($new_status === 'Completed') ? date('Y-m-d H:i:s') : null;

            $upd = $pdo->prepare("UPDATE tasks SET status = ?, completed_at = ? WHERE id = ?");
            $upd->execute([$new_status, $completed_at, $task_id]);

            $action = "Tugas ditandai {$new_status}: " . $task['title'];

            if ($task['scope'] === 'group') {
                // Log ke semua pihak (owner + anggota), actor = user yang toggle
                log_to_all($user_id, $task_id, $action, $pdo);
            } else {
                log_activity($user_id, $action, $pdo);
            }

            $_SESSION['success'] = "Status tugas berhasil diubah.";
        } else {
            $_SESSION['error'] = "Tugas tidak ditemukan atau Anda tidak punya akses.";
        }
    } catch (PDOException $e) {
        $_SESSION['error'] = "Gagal mengubah status: " . $e->getMessage();
    }

    header("Location: dashboard.php");
    exit;
}

// ══════════════════════════════════════════
// 2. Fetch task untuk diedit
// ══════════════════════════════════════════
if (isset($_GET['id'])) {
    $task_id = (int)$_GET['id'];

    try {
        $stmt = $pdo->prepare("
            SELECT t.* FROM tasks t
            WHERE t.id = ?
              AND (
                  t.user_id = ?
                  OR EXISTS (SELECT 1 FROM task_members tm WHERE tm.task_id = t.id AND tm.user_id = ?)
              )
            LIMIT 1
        ");
        $stmt->execute([$task_id, $user_id, $user_id]);
        $task = $stmt->fetch();

        if (!$task) {
            $_SESSION['error'] = "Tugas tidak ditemukan atau Anda tidak punya akses.";
            header("Location: dashboard.php");
            exit;
        }
    } catch (PDOException $e) {
        $_SESSION['error'] = "Gagal mengambil data tugas.";
        header("Location: dashboard.php");
        exit;
    }
} else {
    header("Location: dashboard.php");
    exit;
}

// Anggota saat ini
$current_members = [];
if ($task['scope'] === 'group') {
    $mem_stmt = $pdo->prepare("
        SELECT u.id, u.username FROM task_members tm
        JOIN users u ON u.id = tm.user_id
        WHERE tm.task_id = ?
    ");
    $mem_stmt->execute([$task_id]);
    $current_members = $mem_stmt->fetchAll();
}

// Daftar teman (hanya owner)
$friends_list = [];
$is_owner = ($task['user_id'] == $user_id);

if ($is_owner) {
    $friends_stmt = $pdo->prepare("
        SELECT u.id, u.username
        FROM friendships f
        JOIN users u ON u.id = CASE WHEN f.requester_id = :me THEN f.receiver_id ELSE f.requester_id END
        WHERE (f.requester_id = :me2 OR f.receiver_id = :me3) AND f.status = 'accepted'
        ORDER BY u.username ASC
    ");
    $friends_stmt->execute([':me' => $user_id, ':me2' => $user_id, ':me3' => $user_id]);
    $friends_list = $friends_stmt->fetchAll();
}

// ══════════════════════════════════════════
// 3. Proses POST
// ══════════════════════════════════════════
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title            = sanitize_input($_POST['title'] ?? '');
    $description      = sanitize_input($_POST['description'] ?? '');
    $priority         = sanitize_input($_POST['priority'] ?? 'Medium');
    $category         = sanitize_input($_POST['category'] ?? 'General');
    $deadline         = !empty($_POST['deadline']) ? $_POST['deadline'] : null;
    $status           = sanitize_input($_POST['status'] ?? 'Pending');
    $reminder_minutes = isset($_POST['reminder_minutes']) ? (int)$_POST['reminder_minutes'] : 0;
    $scope            = isset($_POST['scope']) && $_POST['scope'] === 'group' ? 'group' : 'personal';
    $member_ids       = isset($_POST['member_ids']) && is_array($_POST['member_ids'])
                        ? array_map('intval', $_POST['member_ids'])
                        : [];

    if (empty($title))                                $errors[] = "Judul tugas tidak boleh kosong.";
    if (!in_array($priority, ['Low','Medium','High'])) $priority = 'Medium';
    if (!in_array($status,   ['Pending','Completed'])) $status   = 'Pending';
    if ($scope === 'personal') $member_ids = [];

    if (empty($errors)) {
        try {
            $formatted_deadline = $deadline ? date('Y-m-d H:i:s', strtotime($deadline)) : null;

            $old_status = $task['status'];
            if ($status === 'Completed' && $old_status !== 'Completed') {
                $completed_at_param = date('Y-m-d H:i:s');
            } elseif ($status === 'Pending') {
                $completed_at_param = null;
            } else {
                $completed_at_param = isset($task['completed_at']) ? $task['completed_at'] : null;
            }

            $pdo->beginTransaction();

            // Ambil daftar penerima log SEBELUM update anggota
            $recipients_before = ($task['scope'] === 'group')
                ? get_task_recipients($task_id, $pdo)
                : [];

            // Update task
            $upd = $pdo->prepare("
                UPDATE tasks
                SET title = ?, description = ?, priority = ?, category = ?,
                    deadline = ?, status = ?, reminder_minutes = ?,
                    completed_at = ?, scope = ?
                WHERE id = ?
                  AND (user_id = ? OR EXISTS (
                      SELECT 1 FROM task_members tm WHERE tm.task_id = tasks.id AND tm.user_id = ?
                  ))
            ");
            $upd->execute([
                $title, $description, $priority, $category,
                $formatted_deadline, $status, $reminder_minutes,
                $completed_at_param, $scope,
                $task_id, $user_id, $user_id
            ]);

            // Update anggota (hanya owner)
            $valid_members = [];
            $added         = [];
            $removed       = [];

            if ($is_owner && $scope === 'group') {
                if (!empty($member_ids)) {
                    $placeholders = implode(',', array_fill(0, count($member_ids), '?'));
                    $valid_stmt   = $pdo->prepare("
                        SELECT u.id FROM users u
                        JOIN friendships f
                            ON (f.requester_id = u.id AND f.receiver_id = ?)
                            OR (f.requester_id = ? AND f.receiver_id = u.id)
                        WHERE f.status = 'accepted' AND u.id IN ($placeholders)
                    ");
                    $valid_stmt->execute(array_merge([$user_id, $user_id], $member_ids));
                    $valid_members = $valid_stmt->fetchAll(PDO::FETCH_COLUMN);
                }

                $old_ids = array_column($current_members, 'id');
                $removed = array_diff($old_ids, $valid_members);
                $added   = array_diff($valid_members, $old_ids);

                foreach ($removed as $rm_id) {
                    $pdo->prepare("DELETE FROM task_members WHERE task_id = ? AND user_id = ?")
                        ->execute([$task_id, $rm_id]);
                }
                foreach ($added as $new_id) {
                    $pdo->prepare("INSERT IGNORE INTO task_members (task_id, user_id) VALUES (?, ?)")
                        ->execute([$task_id, $new_id]);
                }

            } elseif ($is_owner && $scope === 'personal') {
                $old_ids = array_column($current_members, 'id');
                $removed = $old_ids;
                $pdo->prepare("DELETE FROM task_members WHERE task_id = ?")->execute([$task_id]);
            }

            $pdo->commit();

            // ── Log aktivitas lintas user ───────────────────────────
            // Penerima log = gabungan sebelum & sesudah perubahan anggota
            $recipients_after = ($scope === 'group')
                ? get_task_recipients($task_id, $pdo)
                : [];
            $all_recipients = array_unique(array_merge($recipients_before, $recipients_after));

            if ($task['scope'] === 'group' || $scope === 'group') {
                // Status berubah?
                if ($status !== $old_status) {
                    $action = "Tugas ditandai {$status}: {$title}";
                    foreach ($all_recipients as $uid) {
                        log_activity((int)$uid, $action, $pdo, $user_id);
                    }
                } else {
                    // Update detail task
                    $action = "Memperbarui tugas: {$title} (Kelompok)";
                    foreach ($all_recipients as $uid) {
                        log_activity((int)$uid, $action, $pdo, $user_id);
                    }
                }

                // Anggota baru — beri tahu mereka ditambahkan
                foreach ($added as $new_id) {
                    log_activity(
                        (int)$new_id,
                        "Ditambahkan ke tugas kelompok: {$title}",
                        $pdo,
                        $user_id
                    );
                }

                // Anggota yang dikeluarkan
                foreach ($removed as $rm_id) {
                    log_activity(
                        (int)$rm_id,
                        "Dikeluarkan dari tugas kelompok: {$title}",
                        $pdo,
                        $user_id
                    );
                    // Log ke owner juga
                    log_activity(
                        $user_id,
                        "Mengeluarkan anggota dari tugas kelompok: {$title}",
                        $pdo,
                        $user_id
                    );
                }
            } else {
                // Task personal biasa
                if ($status !== $old_status) {
                    log_activity($user_id, "Tugas ditandai {$status}: {$title}", $pdo);
                } else {
                    log_activity($user_id, "Memperbarui tugas: {$title}", $pdo);
                }
            }
            // ───────────────────────────────────────────────────────

            $_SESSION['success'] = "Tugas berhasil diperbarui.";
            header("Location: dashboard.php");
            exit;

        } catch (PDOException $e) {
            $pdo->rollBack();
            $errors[] = "Gagal memperbarui tugas: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Tugas | NextDo</title>
    <link rel="stylesheet" href="assets/css/style.css?v=5">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .member-tag {
            display:inline-flex;align-items:center;gap:.35rem;
            background:var(--primary-light);color:var(--primary);
            border-radius:999px;padding:.25rem .65rem;
            font-size:.8rem;font-weight:600;margin:.2rem;
        }
        .member-tag button {
            background:none;border:none;cursor:pointer;
            color:var(--primary);font-size:.8rem;padding:0;line-height:1;
        }
        .member-tag button:hover { color:var(--danger); }
        #memberSuggestions {
            position:absolute;z-index:50;background:var(--bg-secondary);
            border:1px solid var(--border-color);border-radius:.5rem;
            width:100%;max-height:180px;overflow-y:auto;
            box-shadow:var(--shadow-md);top:calc(100% + 4px);left:0;
        }
        #memberSuggestions li {
            padding:.6rem 1rem;cursor:pointer;font-size:.875rem;
            border-bottom:1px solid var(--border-color);
        }
        #memberSuggestions li:last-child { border-bottom:none; }
        #memberSuggestions li:hover { background:var(--primary-light);color:var(--primary); }
        .scope-toggle { display:flex;gap:.75rem;margin-bottom:1.25rem; }
        .scope-btn {
            flex:1;padding:.65rem;border:2px solid var(--border-color);
            border-radius:.5rem;background:var(--bg-primary);color:var(--text-secondary);
            cursor:pointer;font-size:.875rem;font-weight:500;transition:all .2s;text-align:center;
        }
        .scope-btn.active { border-color:var(--primary);background:var(--primary-light);color:var(--primary); }
        .readonly-notice {
            background:var(--warning-light);color:var(--warning);
            border:1px solid rgba(245,158,11,.25);border-radius:.5rem;
            padding:.6rem 1rem;font-size:.8rem;margin-bottom:1rem;
        }
    </style>
</head>
<body class="auth-wrapper">
<div class="auth-card" style="max-width:620px;">
    <div class="auth-header">
        <div class="auth-logo"><i class="fa-solid fa-pen-to-square"></i> Edit Tugas</div>
        <p class="auth-subtitle">Perbarui detail tugas Anda</p>
    </div>

    <?php if (!$is_owner): ?>
        <div class="readonly-notice">
            <i class="fa-solid fa-circle-info"></i>
            Tugas ini dibuat oleh <strong><?= get_username_by_id($task['owner_id'], $pdo) ?></strong>.
            Kamu hanya bisa mengubah status.
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="deadline-notifications" style="margin-bottom:1.5rem;">
            <?php foreach ($errors as $e): ?>
                <div class="deadline-alert">
                    <span><i class="fa-solid fa-circle-exclamation"></i> <?= $e ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form action="edit_task.php?id=<?= $task['id'] ?>" method="POST">
        <div class="form-group">
            <label class="form-label">Judul Tugas</label>
            <input type="text" name="title" class="form-control"
                   value="<?= sanitize_input($task['title']) ?>"
                   <?= !$is_owner ? 'readonly style="opacity:.7;"' : '' ?> required>
        </div>

        <div class="form-group">
            <label class="form-label">Deskripsi (Opsional)</label>
            <textarea name="description" class="form-control" rows="3"
                      <?= !$is_owner ? 'readonly style="opacity:.7;"' : '' ?>><?= sanitize_input($task['description']) ?></textarea>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
            <div class="form-group">
                <label class="form-label">Prioritas</label>
                <select name="priority" class="form-control" <?= !$is_owner ? 'disabled' : '' ?>>
                    <option value="Low"    <?= $task['priority']==='Low'    ?'selected':'' ?>>Low</option>
                    <option value="Medium" <?= $task['priority']==='Medium' ?'selected':'' ?>>Medium</option>
                    <option value="High"   <?= $task['priority']==='High'   ?'selected':'' ?>>High</option>
                </select>
                <?php if (!$is_owner): ?>
                    <input type="hidden" name="priority" value="<?= $task['priority'] ?>">
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label">Kategori</label>
                <select name="category" class="form-control" <?= !$is_owner ? 'disabled' : '' ?>>
                    <?php foreach (['General','Work','Personal','Shopping','Study','Health'] as $cat): ?>
                        <option value="<?= $cat ?>" <?= $task['category']===$cat?'selected':'' ?>><?= $cat ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$is_owner): ?>
                    <input type="hidden" name="category" value="<?= $task['category'] ?>">
                <?php endif; ?>
            </div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
            <div class="form-group">
                <label class="form-label">Deadline</label>
                <input type="datetime-local" name="deadline" class="form-control"
                       value="<?= $task['deadline'] ? date('Y-m-d\TH:i', strtotime($task['deadline'])) : '' ?>"
                       <?= !$is_owner ? 'readonly style="opacity:.7;"' : '' ?>>
            </div>
            <div class="form-group">
                <label class="form-label">Status</label>
                <select name="status" class="form-control">
                    <option value="Pending"   <?= $task['status']==='Pending'   ?'selected':'' ?>>Belum Selesai</option>
                    <option value="Completed" <?= $task['status']==='Completed' ?'selected':'' ?>>Selesai</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label">Pengingat Tugas</label>
            <select name="reminder_minutes" class="form-control" <?= !$is_owner ? 'disabled' : '' ?>>
                <option value="0"    <?= $task['reminder_minutes']==0    ?'selected':'' ?>>Tanpa Pengingat</option>
                <option value="15"   <?= $task['reminder_minutes']==15   ?'selected':'' ?>>15 Menit sebelum deadline</option>
                <option value="30"   <?= $task['reminder_minutes']==30   ?'selected':'' ?>>30 Menit sebelum deadline</option>
                <option value="60"   <?= $task['reminder_minutes']==60   ?'selected':'' ?>>1 Jam sebelum deadline</option>
                <option value="1440" <?= $task['reminder_minutes']==1440 ?'selected':'' ?>>1 Hari sebelum deadline</option>
            </select>
            <?php if (!$is_owner): ?>
                <input type="hidden" name="reminder_minutes" value="<?= $task['reminder_minutes'] ?>">
            <?php endif; ?>
        </div>

        <?php if ($is_owner): ?>
        <div class="form-group">
            <label class="form-label"><i class="fa-solid fa-earth-asia"></i> Ruang Lingkup</label>
            <div class="scope-toggle">
                <button type="button" class="scope-btn <?= $task['scope']==='personal'?'active':'' ?>"
                        data-scope="personal" onclick="setScope('personal')">
                    <i class="fa-solid fa-lock"></i> Pribadi
                </button>
                <button type="button" class="scope-btn <?= $task['scope']==='group'?'active':'' ?>"
                        data-scope="group" onclick="setScope('group')">
                    <i class="fa-solid fa-users"></i> Kelompok
                </button>
            </div>
            <input type="hidden" name="scope" id="scopeInput" value="<?= $task['scope'] ?>">
        </div>

        <div id="memberSection" style="display:<?= $task['scope']==='group'?'block':'none' ?>;">
            <div class="form-group">
                <label class="form-label"><i class="fa-solid fa-user-plus"></i> Anggota Kelompok</label>
                <p style="font-size:.8rem;color:var(--text-secondary);margin-bottom:.6rem;">
                    Hanya teman yang sudah terhubung.
                </p>
                <div id="memberTags" style="margin-bottom:.5rem;min-height:32px;">
                    <?php foreach ($current_members as $m): ?>
                        <span class="member-tag" data-id="<?= $m['id'] ?>">
                            <?= sanitize_input($m['username']) ?>
                            <button type="button" onclick="removeMember(<?= $m['id'] ?>)">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </span>
                        <input type="hidden" name="member_ids[]" value="<?= $m['id'] ?>" id="hid_<?= $m['id'] ?>">
                    <?php endforeach; ?>
                </div>
                <div style="position:relative;">
                    <input type="text" id="memberInput" class="form-control" placeholder="Ketik nama teman...">
                    <ul id="memberSuggestions" style="display:none;list-style:none;"></ul>
                </div>
            </div>
        </div>
        <?php else: ?>
            <?php if (!empty($current_members)): ?>
            <div class="form-group">
                <label class="form-label"><i class="fa-solid fa-users"></i> Anggota Kelompok</label>
                <div style="display:flex;flex-wrap:wrap;gap:.35rem;">
                    <?php foreach ($current_members as $m): ?>
                        <span class="member-tag"><?= sanitize_input($m['username']) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <input type="hidden" name="scope" value="<?= $task['scope'] ?>">
        <?php endif; ?>

        <div style="display:flex;justify-content:flex-end;gap:.75rem;margin-top:1.5rem;">
            <a href="dashboard.php" class="btn btn-secondary">Batal</a>
            <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
        </div>
    </form>
</div>

<script>
const friendsList = <?= json_encode($friends_list) ?>;

function setScope(scope) {
    document.getElementById('scopeInput').value = scope;
    document.querySelectorAll('.scope-btn').forEach(b => b.classList.toggle('active', b.dataset.scope === scope));
    document.getElementById('memberSection').style.display = scope === 'group' ? 'block' : 'none';
}
function removeMember(id) {
    document.querySelector(`.member-tag[data-id="${id}"]`)?.remove();
    document.getElementById(`hid_${id}`)?.remove();
}

const memberInput       = document.getElementById('memberInput');
const memberSuggestions = document.getElementById('memberSuggestions');
const memberTags        = document.getElementById('memberTags');

if (memberInput) {
    memberInput.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        memberSuggestions.innerHTML = '';
        if (!q) { memberSuggestions.style.display = 'none'; return; }
        const added = [...document.querySelectorAll('.member-tag')].map(t => parseInt(t.dataset.id));
        const matches = friendsList.filter(f => f.username.toLowerCase().includes(q) && !added.includes(parseInt(f.id)));
        if (!matches.length) { memberSuggestions.style.display = 'none'; return; }
        matches.forEach(f => {
            const li = document.createElement('li');
            li.textContent = f.username;
            li.addEventListener('click', () => addMember(f));
            memberSuggestions.appendChild(li);
        });
        memberSuggestions.style.display = 'block';
    });
    memberInput.addEventListener('focus', function () { this.dispatchEvent(new Event('input')); });
    document.addEventListener('click', e => {
        if (!memberInput.contains(e.target) && !memberSuggestions.contains(e.target))
            memberSuggestions.style.display = 'none';
    });
}

function addMember(f) {
    if ([...document.querySelectorAll('.member-tag')].some(t => parseInt(t.dataset.id) === parseInt(f.id))) return;
    const tag = document.createElement('span');
    tag.className = 'member-tag'; tag.dataset.id = f.id;
    tag.innerHTML = `${f.username} <button type="button" onclick="removeMember(${f.id})"><i class="fa-solid fa-xmark"></i></button>`;
    memberTags.appendChild(tag);
    const hid = document.createElement('input');
    hid.type = 'hidden'; hid.name = 'member_ids[]'; hid.value = f.id; hid.id = `hid_${f.id}`;
    memberTags.appendChild(hid);
    memberInput.value = '';
    memberSuggestions.style.display = 'none';
    memberInput.focus();
}
</script>
<script src="assets/js/script.js?v=5"></script>
</body>
</html>