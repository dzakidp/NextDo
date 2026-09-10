<?php
require_once 'config.php';
require_login();

$user_id = $_SESSION['user_id'];

// ======================================================================
// INTEGRASI API CHAT (Mencegah blokir InfinityFree / error 404)
// ======================================================================
if (isset($_GET['api_action'])) {
    error_reporting(0);
    $action = $_GET['api_action'];
    $task_id = isset($_GET['task_id']) ? (int)$_GET['task_id'] : 0;
    
    header('Content-Type: application/json');

    if ($task_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Task ID tidak valid']);
        exit;
    }

    $is_authorized = false;
    try {
        $stmt = $pdo->prepare("SELECT user_id, scope FROM tasks WHERE id = ?");
        $stmt->execute([$task_id]);
        $task = $stmt->fetch();
        if ($task) {
            if ($task['user_id'] == $user_id) {
                $is_authorized = true;
            } else if ($task['scope'] === 'group') {
                $member_stmt = $pdo->prepare("SELECT id FROM task_members WHERE task_id = ? AND user_id = ?");
                $member_stmt->execute([$task_id, $user_id]);
                if ($member_stmt->fetch()) $is_authorized = true;
            }
        }
    } catch (PDOException $e) {
        echo json_encode(['status' => 'error', 'message' => 'Database error']);
        exit;
    }

    if (!$is_authorized) {
        echo json_encode(['status' => 'error', 'message' => 'Akses ditolak.']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'get_chats') {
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

            $formatted_chats = [];
            foreach ($chats as $c) {
                $avatar_src = 'uploads/' . $c['profile_photo'];
                if ($c['profile_photo'] === 'default_avatar.svg' || !file_exists($avatar_src)) {
                    $avatar_src = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
                }
                $formatted_chats[] = [
                    'id' => $c['id'], 'user_id' => $c['user_id'], 'is_me' => ($c['user_id'] == $user_id),
                    'username' => htmlspecialchars($c['username']), 'avatar' => $avatar_src,
                    'message' => htmlspecialchars($c['message']),
                    'created_at' => date('d M H:i', strtotime($c['created_at'])),
                    'created_at_raw' => date('Y-m-d\TH:i:s', strtotime($c['created_at']))
                ];
            }
            echo json_encode(['status' => 'success', 'data' => $formatted_chats]);
            exit;
        } catch (PDOException $e) {
            echo json_encode(['status' => 'error', 'message' => 'Gagal mengambil chat']);
            exit;
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send_chat') {
        $message = isset($_POST['message']) ? trim($_POST['message']) : '';
        if (empty($message)) {
            echo json_encode(['status' => 'error', 'message' => 'Pesan kosong']);
            exit;
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO task_chats (task_id, user_id, message) VALUES (?, ?, ?)");
            $stmt->execute([$task_id, $user_id, $message]);
            echo json_encode(['status' => 'success', 'message' => 'Terkirim']);
            exit;
        } catch (PDOException $e) {
            echo json_encode(['status' => 'error', 'message' => 'Gagal mengirim chat']);
            exit;
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_chat') {
        $chat_id = isset($_POST['chat_id']) ? (int)$_POST['chat_id'] : 0;
        if ($chat_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Chat ID tidak valid']);
            exit;
        }
        try {
            $stmt = $pdo->prepare("DELETE FROM task_chats WHERE id = ? AND user_id = ?");
            $stmt->execute([$chat_id, $user_id]);
            if ($stmt->rowCount() > 0) {
                echo json_encode(['status' => 'success', 'message' => 'Chat dihapus']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Akses ditolak atau chat tidak ditemukan']);
            }
            exit;
        } catch (PDOException $e) {
            echo json_encode(['status' => 'error', 'message' => 'Gagal menghapus chat']);
            exit;
        }
    }
    echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
    exit;
}
// ======================================================================

$friends_stmt = $pdo->prepare("
    SELECT u.id, u.username
    FROM friendships f
    JOIN users u
        ON u.id = CASE
            WHEN f.requester_id = :me THEN f.receiver_id
            ELSE f.requester_id
        END
    WHERE (f.requester_id = :me2 OR f.receiver_id = :me3)
      AND f.status = 'accepted'
    ORDER BY u.username ASC
");
$friends_stmt->execute([':me' => $user_id, ':me2' => $user_id, ':me3' => $user_id]);
$friends_list = $friends_stmt->fetchAll(PDO::FETCH_ASSOC);

// 1. Fetch User Information
try {
    $user_stmt = $pdo->prepare("SELECT username, email, profile_photo FROM users WHERE id = ?");
    $user_stmt->execute([$user_id]);
    $user = $user_stmt->fetch();
    if (!$user) { header("Location: logout.php"); exit; }
} catch (PDOException $e) {
    die("Gagal mengambil data user: " . $e->getMessage());
}

// ══════════════════════════════════════════════════════════════
// 2. Statistik — gabungkan task milik sendiri + task kelompok
//    yang user ikuti sebagai anggota (via task_members)
//
//    Subquery "my_tasks" = UNION dari:
//      - task milik user sendiri (user_id = me)
//      - task kelompok yang user diundang (ada di task_members)
// ══════════════════════════════════════════════════════════════
$stat_sql_base = "
    SELECT t.id, t.status, t.priority, t.deadline, t.completed_at
    FROM tasks t
    WHERE t.user_id = :me
    UNION
    SELECT t.id, t.status, t.priority, t.deadline, t.completed_at
    FROM tasks t
    INNER JOIN task_members tm ON tm.task_id = t.id
    WHERE tm.user_id = :me2
      AND t.user_id != :me3
";

try {
    $all_tasks_stmt = $pdo->prepare("SELECT * FROM ($stat_sql_base) AS my_tasks");
    $all_tasks_stmt->execute([':me' => $user_id, ':me2' => $user_id, ':me3' => $user_id]);
    $all_my_tasks = $all_tasks_stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_tasks      = count($all_my_tasks);
    $completed_tasks  = 0;
    $pending_tasks    = 0;
    $overdue_tasks    = 0;
    $low_priority_count  = 0;
    $med_priority_count  = 0;
    $high_priority_count = 0;
    foreach ($all_my_tasks as $t) {
        if ($t['status'] === 'Completed') $completed_tasks++;
        if ($t['status'] === 'Pending')   $pending_tasks++;
        if ($t['status'] === 'Pending' && !empty($t['deadline']) && strtotime($t['deadline']) < time()) $overdue_tasks++;
        if ($t['priority'] === 'Low')    $low_priority_count++;
        if ($t['priority'] === 'Medium') $med_priority_count++;
        if ($t['priority'] === 'High')   $high_priority_count++;
    }
    $completion_rate = ($total_tasks > 0) ? round(($completed_tasks / $total_tasks) * 100) : 0;

} catch (PDOException $e) {
    die("Gagal memuat statistik: " . $e->getMessage());
}

// 3. Near-deadline Tasks (dalam 24 jam ke depan)
try {
    $deadline_stmt = $pdo->prepare("
        SELECT id, title, deadline FROM (
            $stat_sql_base
        ) AS my_tasks
        INNER JOIN tasks t2 ON t2.id = my_tasks.id
        WHERE my_tasks.status = 'Pending'
          AND my_tasks.deadline IS NOT NULL
          AND my_tasks.deadline BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 24 HOUR)
    ");
    // Cara lebih bersih: langsung query dari dua sumber
    $deadline_stmt = $pdo->prepare("
        SELECT t.id, t.title, t.deadline
        FROM tasks t
        WHERE t.user_id = ?
          AND t.status = 'Pending'
          AND t.deadline IS NOT NULL
          AND t.deadline BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 24 HOUR)
        UNION
        SELECT t.id, t.title, t.deadline
        FROM tasks t
        INNER JOIN task_members tm ON tm.task_id = t.id
        WHERE tm.user_id = ?
          AND t.user_id != ?
          AND t.status = 'Pending'
          AND t.deadline IS NOT NULL
          AND t.deadline BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 24 HOUR)
    ");
    $deadline_stmt->execute([$user_id, $user_id, $user_id]);
    $near_deadline_tasks = $deadline_stmt->fetchAll();
} catch (PDOException $e) {
    $near_deadline_tasks = [];
}

// 3b. Weekly Analysis — gabungkan juga task kelompok anggota
$today     = new DateTime();
$dayOfWeek = (int)$today->format('N');
$monday    = clone $today;
$monday->modify('-' . ($dayOfWeek - 1) . ' days')->setTime(0, 0, 0);
$sunday    = clone $monday;
$sunday->modify('+6 days')->setTime(23, 59, 59);
$week_start = $monday->format('Y-m-d H:i:s');
$week_end   = $sunday->format('Y-m-d H:i:s');

try {
    $weekly_stmt = $pdo->prepare("
        SELECT DAYOFWEEK(completed_at) as dow, COUNT(*) as total
        FROM (
            SELECT t.completed_at FROM tasks t
            WHERE t.user_id = ?
              AND t.status = 'Completed'
              AND t.completed_at IS NOT NULL
              AND t.completed_at BETWEEN ? AND ?
            UNION ALL
            SELECT t.completed_at FROM tasks t
            INNER JOIN task_members tm ON tm.task_id = t.id
            WHERE tm.user_id = ?
              AND t.user_id != ?
              AND t.status = 'Completed'
              AND t.completed_at IS NOT NULL
              AND t.completed_at BETWEEN ? AND ?
        ) AS weekly_tasks
        GROUP BY DAYOFWEEK(completed_at)
    ");
    $weekly_stmt->execute([$user_id, $week_start, $week_end, $user_id, $user_id, $week_start, $week_end]);
    $weekly_raw = $weekly_stmt->fetchAll();
} catch (PDOException $e) {
    $weekly_raw = [];
}

$weekly_map = [2=>0, 3=>0, 4=>0, 5=>0, 6=>0, 7=>0, 1=>0];
foreach ($weekly_raw as $row) {
    $weekly_map[(int)$row['dow']] = (int)$row['total'];
}
$weekly_data = [
    $weekly_map[2], $weekly_map[3], $weekly_map[4],
    $weekly_map[5], $weekly_map[6], $weekly_map[7], $weekly_map[1],
];
$weekly_data_json = json_encode($weekly_data);
$week_label = $monday->format('d M') . ' – ' . $sunday->format('d M Y');

// 4. Activity Logs (8 terakhir) — sertakan actor_id & username aktor
try {
    $log_stmt = $pdo->prepare("
        SELECT al.action, al.created_at,
               al.actor_id,
               u.username AS actor_name
        FROM activity_log al
        LEFT JOIN users u ON u.id = al.actor_id
        WHERE al.user_id = ?
        ORDER BY al.created_at DESC
        LIMIT 8
    ");
    $log_stmt->execute([$user_id]);
    $activity_logs = $log_stmt->fetchAll();
} catch (PDOException $e) {
    $activity_logs = [];
}

// 5. Daftar tugas (filter + search) — gabungkan milik sendiri + anggota
$filter = isset($_GET['filter']) ? sanitize_input($_GET['filter']) : 'all';
$search = isset($_GET['q'])      ? sanitize_input($_GET['q'])      : '';

$where_filter = '';
switch ($filter) {
    case 'completed': $where_filter = " AND t.status = 'Completed'"; break;
    case 'pending':   $where_filter = " AND t.status = 'Pending'"; break;
    case 'overdue':   $where_filter = " AND t.status = 'Pending' AND t.deadline < NOW()"; break;
    case 'high':      $where_filter = " AND t.priority = 'High'"; break;
    default:          $where_filter = ''; break;
}

$where_search  = '';
$search_params = [];
if (!empty($search)) {
    $where_search    = " AND t.title LIKE ?";
    $search_params[] = '%' . $search . '%';
}

$sql = "
    SELECT DISTINCT t.* FROM tasks t
    WHERE t.user_id = ?
    {$where_filter}
    {$where_search}

    UNION

    SELECT DISTINCT t.* FROM tasks t
    INNER JOIN task_members tm ON tm.task_id = t.id
    WHERE tm.user_id = ?
      AND t.user_id != ?
    {$where_filter}
    {$where_search}

    ORDER BY (status = 'Completed') ASC, deadline ASC, created_at DESC
";

try {
    $task_stmt = $pdo->prepare($sql);
    $params = array_merge(
        [$user_id], $search_params,
        [$user_id, $user_id], $search_params
    );
    $task_stmt->execute($params);
    $tasks = $task_stmt->fetchAll();
} catch (PDOException $e) {
    die("Gagal mengambil tugas: " . $e->getMessage());
}

// Avatar
$avatar_src = 'uploads/' . $user['profile_photo'];
if ($user['profile_photo'] === 'default_avatar.svg' || !file_exists($avatar_src)) {
    $avatar_src = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

$js_tasks_json = json_encode($tasks);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | NextDo</title>
    <link rel="icon" href="assets/images/nexticon.png" type="image/png">
    <link rel="stylesheet" href="assets/css/style.css?v=12">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.29/jspdf.plugin.autotable.min.js"></script>
    <style>
        @keyframes ctxInfoIn {
            from { opacity: 0; transform: scale(0.92) translateY(8px); }
            to   { opacity: 1; transform: scale(1) translateY(0); }
        }
        @keyframes ctxMenuPop {
            from { opacity: 0; transform: scale(0.88); }
            to   { opacity: 1; transform: scale(1); }
        }
        #chatContextMenu[style*="block"] {
            animation: ctxMenuPop 0.12s ease;
        }
    </style>
</head>
<body>
<div class="dashboard-container">

    <!-- Sidebar -->
    <aside class="sidebar">
        <div class="sidebar-brand">
            <img src="assets/images/nexticon.png" alt="NextDo Logo" style="width: 26px; height: 26px; object-fit: contain;">
            NextDo
        </div>
        <ul class="sidebar-menu">
            <li class="sidebar-item active">
                <a href="dashboard.php"><i class="fa-solid fa-gauge"></i><span>Dashboard</span></a>
            </li>
            <li class="sidebar-item">
                <a href="friends.php"><i class="fa-solid fa-user-group"></i><span>Teman</span></a>
            </li>
            <li class="sidebar-item">
                <a href="pesan.php"><i class="fa-solid fa-comment-dots"></i><span>Pesan</span></a>
            </li>
            <li class="sidebar-item">
                <a href="#" onclick="openModal('add_task_modal'); return false;">
                    <i class="fa-solid fa-circle-plus"></i><span>Tambah Tugas</span>
                </a>
            </li>
        </ul>
        <div class="sidebar-footer">
            <a href="profile.php" class="sidebar-user-link" title="Edit Profil">
                <img src="<?= $avatar_src ?>" alt="Avatar" class="sidebar-avatar">
                <span translate="no"><?= sanitize_input($user['username']) ?></span>
            </a>
            <li class="sidebar-item" style="list-style:none;">
                <a href="logout.php" style="color:var(--danger);">
                    <i class="fa-solid fa-right-from-bracket"></i><span>Keluar</span>
                </a>
            </li>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="main-content">
        <header class="top-navbar">
            <div style="display:flex;align-items:center;gap:1rem;">
                <button class="menu-toggle-btn" id="menuToggleBtn"><i class="fa-solid fa-bars"></i></button>
                <h2>Dashboard</h2>
            </div>
            <div class="navbar-actions">
                <a href="profile.php" class="navbar-user" title="Edit Profil">
                    <img src="<?= $avatar_src ?>" alt="Profile" class="navbar-avatar">
                    <div class="navbar-user-info">
                        <h4 translate="no"><?= sanitize_input($user['username']) ?></h4>
                        <p><?= sanitize_input($user['email']) ?></p>
                    </div>
                </a>
            </div>
        </header>

        <?php if (isset($_SESSION['success'])): ?>
            <div class="deadline-notifications">
                <div class="deadline-alert" style="background-color:var(--success-light);color:var(--success);border-color:rgba(16,185,129,.2);">
                    <span><i class="fa-solid fa-circle-check"></i> <?= $_SESSION['success'] ?></span>
                    <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="this.parentElement.remove()"></i>
                </div>
            </div>
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>

        <?php if (isset($_SESSION['error'])): ?>
            <div class="deadline-notifications">
                <div class="deadline-alert">
                    <span><i class="fa-solid fa-circle-exclamation"></i> <?= $_SESSION['error'] ?></span>
                    <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="this.parentElement.remove()"></i>
                </div>
            </div>
            <?php unset($_SESSION['error']); ?>
        <?php endif; ?>

        <?php if (!empty($near_deadline_tasks)): ?>
            <div class="deadline-notifications">
                <?php foreach ($near_deadline_tasks as $dt): ?>
                    <div class="deadline-alert">
                        <span>
                            <i class="fa-solid fa-bell text-danger"></i>
                            Tugas <strong translate="no"><?= sanitize_input($dt['title']) ?></strong>
                            mendekati deadline! (<?= date('d M Y H:i', strtotime($dt['deadline'])) ?>)
                        </span>
                        <a href="edit_task.php?id=<?= $dt['id'] ?>" class="btn btn-primary btn-sm" style="padding:.2rem .5rem;font-size:.75rem;">Edit</a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Progress Card -->
        <div class="stats-grid" style="margin-bottom:1.5rem;">
            <div class="progress-card">
                <div class="progress-header">
                    <h3>Progress Penyelesaian Tugas</h3>
                    <strong><?= $completion_rate ?>% Selesai</strong>
                </div>
                <div class="progress-bar-container">
                    <div class="progress-bar-fill" style="width:<?= $completion_rate ?>%;transition:width .6s ease;"></div>
                </div>
                <p style="font-size:.8rem;margin:0;opacity:.9;">
                    Total <strong><?= $completed_tasks ?></strong> dari <strong><?= $total_tasks ?></strong> tugas berhasil diselesaikan.
                    <?php if ($completed_tasks < $total_tasks): ?>
                        <span style="opacity:.75;">(termasuk tugas kelompok)</span>
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <!-- Stat Cards -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-details"><h3><?= $total_tasks ?></h3><p>Total Tugas</p></div>
                <div class="stat-icon primary"><i class="fa-solid fa-tasks"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-details"><h3><?= $completed_tasks ?></h3><p>Tugas Selesai</p></div>
                <div class="stat-icon success"><i class="fa-solid fa-circle-check"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-details"><h3><?= $pending_tasks ?></h3><p>Belum Selesai</p></div>
                <div class="stat-icon warning"><i class="fa-solid fa-clock"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-details"><h3><?= $overdue_tasks ?></h3><p>Terlambat</p></div>
                <div class="stat-icon danger"><i class="fa-solid fa-triangle-exclamation"></i></div>
            </div>
        </div>

        <div class="dashboard-grid">

            <!-- Kiri: Daftar Tugas -->
            <div class="left-section">
                <div class="section-card">
                    <div class="section-title-bar">
                        <h3 class="section-title"><i class="fa-solid fa-list"></i> Daftar Tugas</h3>
                        <div style="display:flex;gap:.5rem;">
                            <button onclick='exportTasksToPDF(<?= $js_tasks_json ?>, "<?= sanitize_input($user['username']) ?>")'
                                    class="btn btn-secondary btn-sm">
                                <i class="fa-solid fa-file-pdf text-danger"></i> PDF
                            </button>
                            <button class="btn btn-primary btn-sm" onclick="openModal('add_task_modal')">
                                <i class="fa-solid fa-plus"></i> Tugas Baru
                            </button>
                        </div>
                    </div>

                    <div class="controls-bar">
                        <div class="search-input-wrapper">
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="text" id="searchInput" class="form-control search-input"
                                   placeholder="Cari berdasarkan judul..."
                                   value="<?= sanitize_input($search) ?>" autocomplete="off">
                        </div>
                        <div class="filter-pills">
                            <button class="filter-pill<?= $filter==='all'       ?' active':'' ?>" data-filter="all">Semua</button>
                            <button class="filter-pill<?= $filter==='completed' ?' active':'' ?>" data-filter="completed">Selesai</button>
                            <button class="filter-pill<?= $filter==='pending'   ?' active':'' ?>" data-filter="pending">Belum Selesai</button>
                            <button class="filter-pill<?= $filter==='overdue'   ?' active':'' ?>" data-filter="overdue">Terlambat</button>
                            <button class="filter-pill<?= $filter==='high'      ?' active':'' ?>" data-filter="high">Prioritas Tinggi</button>
                        </div>
                    </div>

                    <div class="tasks-list" id="tasksList">
                        <?php if (empty($tasks)): ?>
                            <div class="empty-state">
                                <i class="fa-regular fa-folder-open"></i>
                                <p>Tidak ada tugas yang ditemukan.</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($tasks as $task):
                                $is_completed = ($task['status'] === 'Completed');
                                $is_overdue   = (!$is_completed && $task['deadline'] && strtotime($task['deadline']) < time());
                            ?>
                            <div class="task-item <?= $is_completed ? 'task-completed' : '' ?>">
                                <div class="task-checkbox-col">
                                    <input type="checkbox" class="task-checkbox"
                                           data-id="<?= $task['id'] ?>"
                                           <?= $is_completed ? 'checked' : '' ?>>
                                </div>
                                <div class="task-details-col">
                                    <div class="task-title" translate="no"><?= sanitize_input($task['title']) ?></div>
                                    <?php if (!empty($task['description'])): ?>
                                        <div style="font-size:.8rem;color:var(--text-secondary);margin-bottom:.4rem;">
                                            <?= sanitize_input($task['description']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="task-meta">
                                        <span class="task-meta-item">
                                            <i class="fa-solid <?= get_category_icon($task['category']) ?>"></i>
                                            <?= sanitize_input($task['category']) ?>
                                        </span>
                                        <span class="badge <?= get_priority_class($task['priority']) ?>">
                                            <?= $task['priority'] ?>
                                        </span>
                                        <?php if ($task['scope'] === 'group'): ?>
                                            <span class="task-meta-item" style="color:var(--primary);">
                                                <i class="fa-solid fa-users"></i> Kelompok
                                                <?php if ($task['owner_id'] != $user_id): ?>
                                                    · oleh <strong translate="no"><?= get_username_by_id($task['owner_id'], $pdo) ?></strong>
                                                <?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($task['deadline']): ?>
                                            <span class="task-meta-item <?= $is_overdue ? 'text-danger' : '' ?>">
                                                <i class="fa-regular fa-calendar-xmark"></i>
                                                <?= date('d M Y H:i', strtotime($task['deadline'])) ?>
                                                <?php if ($is_overdue): ?><strong>(Terlambat)</strong><?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="task-actions-col">
                                    <?php if ($task['scope'] === 'group'): ?>
                                        <button class="task-action-btn chat-action-btn" title="Diskusi" onclick="openChatModal(<?= $task['id'] ?>, '<?= htmlspecialchars(addslashes($task['title'])) ?>')">
                                            <i class="fa-solid fa-comment-dots"></i>
                                        </button>
                                    <?php endif; ?>
                                    <a href="edit_task.php?id=<?= $task['id'] ?>" class="task-action-btn edit-btn" title="Edit">
                                        <i class="fa-solid fa-pen"></i>
                                    </a>
                                    <a href="delete_task.php?id=<?= $task['id'] ?>" class="task-action-btn delete-btn"
                                       title="Hapus" onclick="return confirm('Hapus tugas ini?')">
                                        <i class="fa-solid fa-trash"></i>
                                    </a>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Kanan: Charts + Log -->
            <div class="right-section">

                <!-- Weekly Chart -->
                <div class="section-card">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;flex-wrap:wrap;gap:.5rem;">
                        <h3 class="section-title"><i class="fa-solid fa-chart-line"></i> Analisis Mingguan</h3>
                        <span style="font-size:.75rem;color:var(--text-secondary);background:var(--bg-primary);padding:.25rem .65rem;border-radius:2rem;border:1px solid var(--border-color);">
                            <?= $week_label ?>
                        </span>
                    </div>
                    <div style="position:relative;width:100%;height:220px;">
                        <canvas id="weeklyChart"></canvas>
                    </div>
                    <p style="font-size:.75rem;color:var(--text-secondary);margin-top:.75rem;text-align:center;">
                        Jumlah tugas diselesaikan per hari minggu ini &bull; Reset otomatis setiap Senin
                    </p>
                </div>
                <script>
                (function() {
                    var weeklyData = <?= $weekly_data_json ?>;
                    var locale = navigator.language || 'id-ID';
                    var baseMonday = new Date();
                    var jsDay = baseMonday.getDay();
                    var diffToMonday = jsDay === 0 ? -6 : 1 - jsDay;
                    baseMonday.setDate(baseMonday.getDate() + diffToMonday);
                    var labels = [];
                    for (var i = 0; i < 7; i++) {
                        var d = new Date(baseMonday);
                        d.setDate(baseMonday.getDate() + i);
                        labels.push(d.toLocaleDateString(locale, { weekday: 'short' }));
                    }
                    var tooltipLabel = (locale.startsWith('id') || locale.startsWith('ms')) ? 'tugas diselesaikan' : 'tasks completed';
                    var todayIdx = jsDay === 0 ? 6 : jsDay - 1;
                    var dataMax  = Math.max.apply(null, weeklyData);
                    var yMax     = dataMax > 0 ? dataMax + 1 : 5;
                    var bgColors = weeklyData.map(function(_, i) { return i === todayIdx ? '#8f5fe8' : 'rgba(143,95,232,0.35)'; });
                    var radii    = weeklyData.map(function(_, i) { return i === todayIdx ? 7 : 4; });
                    window.weeklyChartInstance = new Chart(document.getElementById('weeklyChart').getContext('2d'), {
                        type: 'line',
                        data: {
                            labels: labels,
                            datasets: [{
                                label: tooltipLabel, data: weeklyData, fill: true,
                                backgroundColor: 'rgba(143,95,232,0.10)', borderColor: '#8f5fe8',
                                borderWidth: 2.5, tension: 0.4,
                                pointBackgroundColor: bgColors, pointBorderColor: bgColors,
                                pointRadius: radii, pointHoverRadius: 9
                            }]
                        },
                        options: {
                            responsive: true, maintainAspectRatio: false,
                            animation: { duration: 900, easing: 'easeInOutQuart' },
                            scales: {
                                y: { beginAtZero: true, suggestedMax: yMax, ticks: { precision: 0, color: '#9ca3af' }, grid: { color: 'rgba(156,163,175,0.15)' } },
                                x: { ticks: { color: '#9ca3af' }, grid: { display: false } }
                            },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    backgroundColor: '#1e1e2d', titleColor: '#fff', bodyColor: '#a2a3b7', padding: 10,
                                    callbacks: { label: function(ctx) { return ' ' + ctx.parsed.y + ' ' + tooltipLabel; } }
                                }
                            }
                        }
                    });
                })();
                </script>

                <!-- Status Doughnut -->
                <div class="section-card">
                    <h3 class="section-title" style="margin-bottom:1rem;"><i class="fa-solid fa-chart-pie"></i> Analisis Status</h3>
                    <div class="chart-container">
                        <canvas id="statusChart"
                                data-completed="<?= $completed_tasks ?>"
                                data-pending="<?= $pending_tasks ?>"></canvas>
                    </div>
                </div>

                <!-- Priority Bar -->
                <div class="section-card">
                    <h3 class="section-title" style="margin-bottom:1rem;"><i class="fa-solid fa-chart-simple"></i> Tugas Per Prioritas</h3>
                    <div class="chart-container">
                        <canvas id="priorityChart"
                                data-low="<?= $low_priority_count ?>"
                                data-medium="<?= $med_priority_count ?>"
                                data-high="<?= $high_priority_count ?>"></canvas>
                    </div>
                </div>

                <!-- Activity Log -->
                <div class="section-card">
                    <h3 class="section-title" style="margin-bottom:1.25rem;"><i class="fa-solid fa-clock-rotate-left"></i> Log Aktivitas</h3>
                    <ul class="activity-feed" id="activityFeed">
                        <?php if (empty($activity_logs)): ?>
                            <li style="text-align:center;color:var(--text-secondary);font-size:.85rem;padding:1rem 0;">
                                Belum ada catatan aktivitas.
                            </li>
                        <?php else: ?>
                            <?php foreach ($activity_logs as $log):
                                // Tentukan icon berdasarkan teks aksi
                                $icon_class = 'fa-info';
                                if      (stripos($log['action'], 'login')        !== false) $icon_class = 'fa-right-to-bracket text-success';
                                elseif  (stripos($log['action'], 'logout')       !== false) $icon_class = 'fa-right-from-bracket text-muted';
                                elseif  (stripos($log['action'], 'menambahkan')  !== false) $icon_class = 'fa-plus text-primary';
                                elseif  (stripos($log['action'], 'ditambahkan')  !== false) $icon_class = 'fa-user-plus text-primary';
                                elseif  (stripos($log['action'], 'memperbarui')  !== false) $icon_class = 'fa-rotate text-info';
                                elseif  (stripos($log['action'], 'menghapus')    !== false) $icon_class = 'fa-trash text-danger';
                                elseif  (stripos($log['action'], 'dihapus')      !== false) $icon_class = 'fa-trash text-danger';
                                elseif  (stripos($log['action'], 'ditandai')     !== false) $icon_class = 'fa-check text-success';
                                elseif  (stripos($log['action'], 'keluar')       !== false) $icon_class = 'fa-right-from-bracket text-warning';
                                elseif  (stripos($log['action'], 'dikeluarkan')  !== false) $icon_class = 'fa-user-minus text-danger';

                                // Cek apakah aksi dilakukan oleh orang lain
                                $by_other = !empty($log['actor_id']) && (int)$log['actor_id'] !== (int)$user_id;
                                $actor_label = $by_other ? sanitize_input($log['actor_name']) : null;
                            ?>
                            <li class="activity-feed-item">
                                <div class="activity-icon"><i class="fa-solid <?= $icon_class ?>"></i></div>
                                <div class="activity-details">
                                    <p><?= sanitize_input($log['action']) ?></p>
                                    <span>
                                        <?= date('d M H:i:s', strtotime($log['created_at'])) ?>
                                        <?php if ($actor_label): ?>
                                            &bull; <strong style="color:var(--primary);" translate="no"><?= $actor_label ?></strong>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </li>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </ul>
                </div>

            </div><!-- /.right-section -->
        </div><!-- /.dashboard-grid -->
    </main>
</div>

<!-- Modal Tambah Tugas -->
<div class="modal" id="add_task_modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3>Tambah Tugas Baru</h3>
            <button class="modal-close-btn" onclick="closeModal('add_task_modal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form action="add_task.php" method="POST">
            <div class="modal-body">
                <div class="modal-left">
                    <div class="form-group">
                        <label for="title" class="form-label">Judul Tugas</label>
                        <input type="text" id="title" name="title" class="form-control" placeholder="Contoh: Belajar Pemrograman Web" required>
                    </div>
                    <div class="form-group">
                        <label for="description" class="form-label">Deskripsi (Opsional)</label>
                        <textarea id="description" name="description" class="form-control" rows="3" placeholder="Tambahkan deskripsi mengenai tugas ini..."></textarea>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
                        <div class="form-group">
                            <label for="priority" class="form-label">Prioritas</label>
                            <select id="priority" name="priority" class="form-control">
                                <option value="Low">Low</option>
                                <option value="Medium" selected>Medium</option>
                                <option value="High">High</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="category" class="form-label">Kategori</label>
                            <select id="category" name="category" class="form-control">
                                <option value="General" selected>General</option>
                                <option value="Work">Work</option>
                                <option value="Personal">Personal</option>
                                <option value="Shopping">Shopping</option>
                                <option value="Study">Study</option>
                                <option value="Health">Health</option>
                            </select>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
                        <div class="form-group">
                            <label for="deadline" class="form-label">Deadline</label>
                            <input type="datetime-local" id="deadline" name="deadline" class="form-control">
                        </div>
                        <div class="form-group">
                            <label for="reminder_minutes" class="form-label">Pengingat Tugas</label>
                            <select id="reminder_minutes" name="reminder_minutes" class="form-control">
                                <option value="0" selected>Tanpa Pengingat</option>
                                <option value="15">15 Menit sebelum deadline</option>
                                <option value="30">30 Menit sebelum deadline</option>
                                <option value="60">1 Jam sebelum deadline</option>
                                <option value="1440">1 Hari sebelum deadline</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-right">
                    <div class="scope-section">
                        <div class="form-group">
                            <label class="form-label"><i class="fa-solid fa-earth-asia"></i> Ruang Lingkup</label>
                            <div class="scope-toggle" style="display:flex;gap:.75rem;">
                                <button type="button" class="scope-btn active" data-scope="personal" onclick="setModalScope('personal')"
                                    style="flex:1;padding:.6rem;border:2px solid var(--border-color);border-radius:.5rem;background:var(--bg-primary);color:var(--text-secondary);cursor:pointer;font-size:.875rem;font-weight:500;transition:all .2s;">
                                    <i class="fa-solid fa-lock"></i> Pribadi
                                </button>
                                <button type="button" class="scope-btn" data-scope="group" onclick="setModalScope('group')"
                                    style="flex:1;padding:.6rem;border:2px solid var(--border-color);border-radius:.5rem;background:var(--bg-primary);color:var(--text-secondary);cursor:pointer;font-size:.875rem;font-weight:500;transition:all .2s;">
                                    <i class="fa-solid fa-users"></i> Kelompok
                                </button>
                            </div>
                            <input type="hidden" name="scope" id="modalScopeInput" value="personal">
                        </div>
                        <div id="modalMemberSection" style="display:none;">
                            <div class="form-group">
                                <label class="form-label"><i class="fa-solid fa-user-plus"></i> Tambah Anggota</label>
                                <p style="font-size:.8rem;color:var(--text-secondary);margin-bottom:.6rem;">Hanya teman yang sudah terhubung.</p>
                                <div id="modalMemberTags" style="margin-bottom:.5rem;min-height:32px;"></div>
                                <div style="position:relative;">
                                    <input type="text" id="modalMemberInput" class="form-control" placeholder="Ketik nama teman...">
                                    <ul id="modalMemberSuggestions"
                                        style="display:none;position:absolute;z-index:50;background:var(--bg-secondary);
                                               border:1px solid var(--border-color);border-radius:.5rem;width:100%;
                                               max-height:160px;overflow-y:auto;box-shadow:var(--shadow-md);
                                               top:calc(100% + 4px);left:0;list-style:none;"></ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="align-items:center;gap:.75rem;">
                <!-- Hint: muncul sebelum scope dipilih -->
                <span id="modalScopeHint" style="font-size:.8rem;color:var(--text-secondary);display:flex;align-items:center;gap:.4rem;margin-right:auto;">
                    <i class="fa-solid fa-circle-info" style="color:var(--primary);"></i>
                    Pilih ruang lingkup terlebih dahulu
                </span>
                <button type="button" class="btn btn-secondary" onclick="closeModal('add_task_modal')">Batal</button>
                <button type="submit" id="modalSubmitBtn" class="btn btn-primary"
                        disabled style="opacity:.5;cursor:not-allowed;">
                    Tambah Tugas
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Custom Context Menu (Chat Bubble Right-Click) -->
<div id="chatContextMenu" style="
    display:none;
    position:fixed;
    z-index:99999;
    background:#1e1e2d;
    border:1px solid rgba(255,255,255,0.09);
    border-radius:0.85rem;
    min-width:165px;
    padding:0.45rem;
    box-shadow: 0 8px 28px rgba(0,0,0,0.55), 0 2px 8px rgba(0,0,0,0.3);
">
    <div id="ctxMenuInfo" style="
        padding:0.55rem 0.9rem;
        font-size:0.85rem;
        color:#ccc;
        cursor:pointer;
        display:flex;
        align-items:center;
        gap:0.55rem;
        border-radius:0.55rem;
        transition:background 0.15s, color 0.15s;
        font-weight:500;
    ">
        <i class="fa-solid fa-circle-info" style="font-size:0.78rem;"></i>
        Info
    </div>
    <div id="ctxMenuReply" style="
        padding:0.55rem 0.9rem;
        font-size:0.85rem;
        color:#ccc;
        cursor:pointer;
        display:flex;
        align-items:center;
        gap:0.55rem;
        border-radius:0.55rem;
        transition:background 0.15s, color 0.15s;
        font-weight:500;
    ">
        <i class="fa-solid fa-reply" style="font-size:0.78rem;"></i>
        Balas
    </div>
    <div class="ctx-separator" style="height:1px;background:rgba(255,255,255,0.07);margin:0.3rem 0;"></div>
    <div id="ctxMenuDelete" style="
        padding:0.55rem 0.9rem;
        font-size:0.85rem;
        color:#ccc;
        cursor:pointer;
        display:flex;
        align-items:center;
        gap:0.55rem;
        border-radius:0.55rem;
        transition:background 0.15s, color 0.15s;
        font-weight:500;
    ">
        <i class="fa-solid fa-trash" style="font-size:0.78rem;"></i>
        Hapus
    </div>
</div>

<!-- Chat Info Modal -->
<div id="chatInfoModal" style="
    display:none;
    position:fixed;
    top:0; left:0; width:100%; height:100%;
    background:rgba(0,0,0,0.45);
    z-index:100000;
    align-items:center;
    justify-content:center;
">
    <div style="
        background:#1e1e2d;
        border:1px solid rgba(255,255,255,0.08);
        border-radius:1rem;
        padding:1.5rem 1.75rem;
        max-width:360px;
        width:90%;
        box-shadow:0 12px 40px rgba(0,0,0,0.6);
        position:relative;
        animation: ctxInfoIn 0.18s ease;
    ">
        <div style="display:flex;align-items:center;gap:0.6rem;margin-bottom:1rem;">
            <i class="fa-solid fa-circle-info" style="color:#8f5fe8;font-size:1rem;"></i>
            <span style="font-size:1rem;font-weight:600;color:#fff;">Info Pesan</span>
        </div>
        <p id="chatInfoContent" style="
            color:#e0e0e0;
            font-size:0.95rem;
            line-height:1.65;
            margin:0 0 0.6rem 0;
            word-break:break-word;
            white-space:pre-wrap;
            font-weight:500;
        "></p>
        <p id="chatInfoTimestamp" style="
            color:rgba(255,255,255,0.35);
            font-size:0.78rem;
            margin:0;
            letter-spacing:0.01em;
        "></p>
        <div style="margin-top:1.25rem;display:flex;justify-content:flex-end;">
            <button onclick="document.getElementById('chatInfoModal').style.display='none';" style="
                background:#8f5fe8;
                color:#fff;
                border:none;
                border-radius:0.5rem;
                padding:0.45rem 1.25rem;
                font-size:0.85rem;
                cursor:pointer;
                transition:background 0.15s;
            " onmouseover="this.style.background='#9872df'" onmouseout="this.style.background='#8f5fe8'">
                Tutup
            </button>
        </div>
    </div>
</div>
<div class="modal" id="chat_modal" style="display:none; align-items:center; justify-content:center; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999;">
    <div class="chat-modal-content">
        <div class="chat-modal-header" style="position:relative;">
            <!-- Baris atas: judul + aksi -->
            <div style="display:flex; align-items:flex-start; justify-content:space-between;">
                <div>
                    <h3>Diskusi</h3>
                    <p id="chatTaskTitle">Judul Tugas</p>
                </div>
                <div style="display:flex; align-items:center; gap:0.4rem; flex-shrink:0; margin-top:0.15rem;">
                    <!-- Search toggle button -->
                    <button id="chatSearchToggleBtn" title="Cari pesan" onclick="toggleChatSearch()" style="
                        background:none; border:none;
                        color:var(--text-secondary);
                        font-size:1rem; cursor:pointer;
                        padding:0.3rem 0.4rem;
                        border-radius:0.4rem;
                        transition:color 0.2s, background 0.2s;
                        line-height:1;
                    " onmouseover="this.style.color='var(--primary)'" onmouseout="if(!window._chatSearchOpen) this.style.color='var(--text-secondary)'">
                        <i class="fa-solid fa-magnifying-glass" style="font-size:0.95rem;"></i>
                    </button>
                    <!-- Close button -->
                    <button class="modal-close-btn" onclick="closeChatModalBtn()" style="background:none; border:none; font-size:1.25rem; color:var(--text-secondary); cursor:pointer; padding:0.2rem 0.35rem; border-radius:0.4rem; line-height:1; transition:color 0.2s;" onmouseover="this.style.color='var(--text-primary)'" onmouseout="this.style.color='var(--text-secondary)'">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            </div>
            <!-- Search bar (hidden by default) -->
            <div id="chatSearchBar" class="chat-search-bar">
                <div class="chat-search-inner">
                    <i class="fa-solid fa-magnifying-glass" style="color:rgba(255,255,255,0.3); font-size:0.8rem; flex-shrink:0;"></i>
                    <input type="text" id="chatSearchInput" class="chat-search-input" placeholder="Cari pesan..."
                        oninput="onChatSearchInput(this.value)"
                        onkeydown="handleChatSearchKey(event)">
                    <span id="chatSearchCount" style="font-size:0.72rem; color:rgba(255,255,255,0.35); white-space:nowrap; flex-shrink:0;"></span>
                    <div style="display:flex; gap:0.15rem; flex-shrink:0;">
                        <button class="chat-search-nav-btn" title="Hasil sebelumnya" onclick="navigateChatSearch(-1)">
                            <i class="fa-solid fa-chevron-up" style="font-size:0.7rem;"></i>
                        </button>
                        <button class="chat-search-nav-btn" title="Hasil berikutnya" onclick="navigateChatSearch(1)">
                            <i class="fa-solid fa-chevron-down" style="font-size:0.7rem;"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="chat-modal-body" id="chatMessagesContainer">
            <!-- Pesan akan dimuat di sini oleh JS -->
        </div>
        <div class="chat-modal-footer" style="flex-direction: column; align-items: stretch; padding: 0.8rem 1.25rem;">
            <div id="replyIndicator" style="display:none; width:100%; background:rgba(255,255,255,0.05); padding: 0.4rem 0.6rem; border-left:3px solid var(--primary); font-size:0.75rem; color:#ccc; border-radius:4px; justify-content:space-between; align-items:center; margin-bottom:0.5rem;">
                <div style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:90%;">
                    <i class="fa-solid fa-reply" style="margin-right:0.3rem;"></i> Membalas: <span id="replyIndicatorText"></span>
                </div>
                <i class="fa-solid fa-xmark" style="cursor:pointer; font-size:1rem;" onclick="cancelReply()"></i>
            </div>
            <div style="display:flex; width:100%; gap: 0.5rem; align-items:center;">
                <input type="text" id="chatInput" class="chat-input" placeholder="Diskusikan tugas anda...">
                <button class="chat-send-btn" id="chatSendBtn" title="Kirim">
                    <i class="fa-solid fa-play"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// ─── Custom Context Menu ───────────────────────────────────────
let ctxChatId = null;
let ctxChatMessage = '';
let ctxChatTimestamp = '';
const ctxMenu = document.getElementById('chatContextMenu');
const ctxInfo = document.getElementById('ctxMenuInfo');
const ctxReply = document.getElementById('ctxMenuReply');
const ctxDelete = document.getElementById('ctxMenuDelete');

let ctxIsMe = false;
let currentReplyText = null;
let currentReplyId = null;

function cancelReply() {
    currentReplyText = null;
    currentReplyId = null;
    document.getElementById('replyIndicator').style.display = 'none';
}

function setReply(text, id) {
    currentReplyText = text;
    currentReplyId = id;
    document.getElementById('replyIndicatorText').textContent = text;
    document.getElementById('replyIndicator').style.display = 'flex';
    document.getElementById('chatInput').focus();
}

function scrollToMsg(id) {
    const el = document.getElementById('msg-' + id);
    if(el) {
        const container = document.getElementById('chatMessagesContainer');
        if (container) {
            const topPos = el.offsetTop - container.offsetTop - (container.clientHeight / 2) + (el.clientHeight / 2);
            container.scrollTo({ top: topPos, behavior: 'smooth' });
        } else {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        
        const bubble = el.querySelector('.chat-bubble');
        if(bubble) {
            bubble.style.transition = 'background 0.5s, box-shadow 0.5s';
            const oldBg = bubble.style.background;
            bubble.style.background = 'rgba(143, 95, 232, 0.4)';
            bubble.style.boxShadow = '0 0 10px rgba(143, 95, 232, 0.5)';
            setTimeout(() => {
                bubble.style.background = '';
                bubble.style.boxShadow = '';
            }, 1500);
        }
    }
}

function showChatContextMenu(e, chatId, message, isMe, createdAt) {
    e.preventDefault();
    e.stopPropagation();
    ctxChatId = chatId;
    ctxChatMessage = message;
    ctxChatTimestamp = createdAt || '';
    ctxIsMe = !!isMe;

    // Tampilkan/sembunyikan separator dan delete berdasarkan isMe
    const separator = ctxMenu.querySelector('.ctx-separator');
    if (ctxIsMe) {
        ctxDelete.style.display = 'flex';
        if (separator) separator.style.display = 'block';
    } else {
        ctxDelete.style.display = 'none';
        if (separator) separator.style.display = 'none';
    }

    // Reset warna hover
    ctxInfo.style.background = '';
    ctxInfo.style.color = '#ccc';
    ctxReply.style.background = '';
    ctxReply.style.color = '#ccc';
    ctxDelete.style.background = '';
    ctxDelete.style.color = '#ccc';

    // Posisikan menu
    ctxMenu.style.display = 'block';
    const menuW = 160;
    const menuH = ctxIsMe ? 140 : 85;
    const vw = window.innerWidth, vh = window.innerHeight;
    let x = e.clientX, y = e.clientY;
    if (x + menuW > vw) x = vw - menuW - 8;
    if (y + menuH > vh) y = vh - menuH - 8;
    ctxMenu.style.left = x + 'px';
    ctxMenu.style.top  = y + 'px';
}

function hideChatContextMenu() {
    ctxMenu.style.display = 'none';
    ctxChatId = null;
}

function showChatInfoModal(message, createdAt) {
    let plainMsg = message;
    const replyMatch = plainMsg.match(/^\[REPLY(?:|:(\d+))\]([\s\S]*?)\[\/REPLY\]\r?\n([\s\S]*)$/);
    if (replyMatch) {
        plainMsg = replyMatch[3];
    }
    document.getElementById('chatInfoContent').textContent = plainMsg;
    if (createdAt) {
        const bulanId = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        const d = new Date(createdAt);
        const tgl  = d.getDate();
        const bln  = bulanId[d.getMonth()];
        const thn  = d.getFullYear();
        const jam  = String(d.getHours()).padStart(2, '0');
        const mnt  = String(d.getMinutes()).padStart(2, '0');
        document.getElementById('chatInfoTimestamp').textContent = `${tgl} ${bln} ${thn} • ${jam}:${mnt}`;
    } else {
        document.getElementById('chatInfoTimestamp').textContent = '';
    }
    const modal = document.getElementById('chatInfoModal');
    modal.style.display = 'flex';
}

// Tutup info modal jika klik di luar box
document.getElementById('chatInfoModal').addEventListener('click', function(e) {
    if (e.target === this) this.style.display = 'none';
});

// Escape key tutup context menu & info modal
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        hideChatContextMenu();
        document.getElementById('chatInfoModal').style.display = 'none';
    }
});


// Klik luar → tutup
document.addEventListener('click', function(e) {
    if (!ctxMenu.contains(e.target)) hideChatContextMenu();
});
document.addEventListener('contextmenu', function(e) {
    if (!e.target.closest('.chat-bubble')) hideChatContextMenu();
});

// Hover & active effects — Info
ctxInfo.addEventListener('mouseenter', () => { ctxInfo.style.background='#8f5fe8'; ctxInfo.style.color='#fff'; });
ctxInfo.addEventListener('mouseleave', () => { ctxInfo.style.background=''; ctxInfo.style.color='#ccc'; });
ctxInfo.addEventListener('mousedown',  () => { ctxInfo.style.background='#9872df'; });
ctxInfo.addEventListener('mouseup',    () => { ctxInfo.style.background='#8f5fe8'; });

// Hover & active effects — Reply
ctxReply.addEventListener('mouseenter', () => { ctxReply.style.background='#8f5fe8'; ctxReply.style.color='#fff'; });
ctxReply.addEventListener('mouseleave', () => { ctxReply.style.background=''; ctxReply.style.color='#ccc'; });
ctxReply.addEventListener('mousedown',  () => { ctxReply.style.background='#9872df'; });
ctxReply.addEventListener('mouseup',    () => { ctxReply.style.background='#8f5fe8'; });

// Hover & active effects — Delete
ctxDelete.addEventListener('mouseenter', () => { ctxDelete.style.background='#ef4444'; ctxDelete.style.color='#fff'; });
ctxDelete.addEventListener('mouseleave', () => { ctxDelete.style.background=''; ctxDelete.style.color='#ccc'; });
ctxDelete.addEventListener('mousedown',  () => { ctxDelete.style.background='#ef6767'; });
ctxDelete.addEventListener('mouseup',    () => { ctxDelete.style.background='#ef4444'; });

// Aksi Info
ctxInfo.addEventListener('click', function() {
    if (!ctxChatId) return;
    hideChatContextMenu();
    showChatInfoModal(ctxChatMessage, ctxChatTimestamp);
});

// Aksi Reply
ctxReply.addEventListener('click', function() {
    if (!ctxChatId) return;
    hideChatContextMenu();
    
    // Parse if it was already a replied message to avoid nesting
    let plainMsg = ctxChatMessage;
    const replyMatch = plainMsg.match(/^\[REPLY(?:|:\d+)\][\s\S]*?\[\/REPLY\]\r?\n([\s\S]*)$/);
    if (replyMatch) {
        plainMsg = replyMatch[1];
    }
    
    setReply(plainMsg, ctxChatId);
});

// Aksi Delete
ctxDelete.addEventListener('click', function() {
    if (!ctxChatId) return;
    const idToDelete = ctxChatId;
    hideChatContextMenu();
    const formData = new FormData();
    formData.append('chat_id', idToDelete);
    fetch(`dashboard.php?api_action=delete_chat&task_id=${currentChatTaskId}`, {
        method: 'POST',
        body: formData
    })
    .then(async res => {
        const text = await res.text();
        try { return JSON.parse(text); }
        catch(e) { throw new Error('Respons bukan JSON: ' + text.substring(0, 50)); }
    })
    .then(res => {
        if (res.status === 'success') {
            fetchChats();
        } else {
            alert('Gagal menghapus: ' + res.message);
        }
    })
    .catch(err => alert('Jaringan error: ' + err.message));
});
// ─────────────────────────────────────────────────────────────────

function openModal(id) {
    document.getElementById(id).style.display = 'flex'; 
}
function closeModal(id) { 
    document.getElementById(id).style.display = 'none'; 
}
window.onclick = function(e) {
    document.querySelectorAll('.modal').forEach(m => { 
        if (e.target === m) {
            m.style.display = 'none'; 
            if(m.id === 'chat_modal' && window.location.hash === '#chat') {
                history.back();
            }
        }
    });
};

// Handle hardware back button for modals
window.addEventListener('popstate', function(e) {
    if(window.location.hash !== '#chat') {
        const chatModal = document.getElementById('chat_modal');
        if(chatModal.style.display === 'flex') {
            chatModal.style.display = 'none';
            currentChatTaskId = null;
        }
    }
});

// Logika Chat / Diskusi
let currentChatTaskId = null;

function openChatModal(taskId, taskTitle) {
    currentChatTaskId = taskId;
    document.getElementById('chatTaskTitle').innerText = taskTitle;
    document.getElementById('chatMessagesContainer').innerHTML = '<div style="text-align:center; padding: 2rem; color: var(--text-secondary);">Memuat obrolan...</div>';
    document.getElementById('chat_modal').style.display = 'flex';
    
    // Tambah state history untuk tombol back hp
    if(window.location.hash !== '#chat') {
        history.pushState({chatOpen: true}, "", "#chat");
    }

    fetchChats();
}

function closeChatModalBtn() {
    closeModal('chat_modal');
    if(window.location.hash === '#chat') {
        history.back();
    }
}

function fetchChats() {
    if(!currentChatTaskId) return;
    fetch(`dashboard.php?api_action=get_chats&task_id=${currentChatTaskId}`)
        .then(async res => {
            const text = await res.text();
            try {
                return JSON.parse(text);
            } catch(e) {
                console.error("Gagal parse JSON:", text);
                throw new Error("Respons bukan JSON. Teks respons: " + text.substring(0, 50));
            }
        })
        .then(res => {
            const container = document.getElementById('chatMessagesContainer');
            if(res.status === 'success') {
                container.innerHTML = '';
                if(res.data.length === 0) {
                    container.innerHTML = '<div style="text-align:center; padding: 2rem; color: var(--text-secondary); position:relative; z-index:2;">Belum ada diskusi. Mulai obrolan sekarang!</div>';
                    return;
                }
                let lastUserId = null;
                res.data.forEach(chat => {
                    const isConsecutive = (lastUserId === chat.user_id);
                    const wrapClass = chat.is_me ? 'me' : 'other';
                    const consecutiveClass = isConsecutive ? 'consecutive' : '';
                    
                    let userInfoHtml = '';
                    if (!isConsecutive) {
                        userInfoHtml = `
                            <div class="chat-user-info">
                                <img src="${chat.avatar}" alt="PP">
                                <span>${chat.username}</span>
                            </div>
                        `;
                    }

                    const deleteAttr = `oncontextmenu="showChatContextMenu(event, ${chat.id}, '${chat.message.replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '&quot;').replace(/\n/g, '\\n').replace(/\r/g, '\\r')}', ${chat.is_me}, '${chat.created_at_raw || ''}')"`;
                    const tooltipTitle = chat.is_me ? 'Klik kanan untuk opsi' : 'Klik kanan untuk info & balas';
                    
                    let displayMessage = chat.message;
                    const replyMatch = displayMessage.match(/^\[REPLY(?:|:(\d+))\]([\s\S]*?)\[\/REPLY\]\r?\n([\s\S]*)$/);
                    if (replyMatch) {
                        const rId = replyMatch[1];
                        const clickAction = rId ? `onclick="scrollToMsg('${rId}')"` : '';
                        const cursorStyle = rId ? 'cursor:pointer;' : '';
                        displayMessage = `
                            <div ${clickAction} ${deleteAttr} style="background:rgba(255,255,255,0.1); border-left:3px solid var(--primary); padding:0.3rem 0.5rem; margin-bottom:0.4rem; border-radius:4px; font-size:0.8rem; color:#ddd; ${cursorStyle}">
                                <div style="font-weight:600; margin-bottom:0.1rem; font-size:0.75rem;"><i class="fa-solid fa-reply" style="font-size:0.7rem; margin-right:4px;"></i> Membalas pesan</div>
                                <div style="opacity:0.8; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width: 250px;">${replyMatch[2]}</div>
                            </div>
                            ${replyMatch[3]}
                        `;
                    }
                    
                    const chatHtml = `
                        <div class="chat-message-wrapper ${wrapClass} ${consecutiveClass}" id="msg-${chat.id}">
                            ${userInfoHtml}
                            <div class="chat-bubble" ${deleteAttr} title="${chat.is_me ? 'Klik kanan untuk opsi' : 'Klik kanan untuk info & balas'}">
                                ${displayMessage}
                            </div>
                        </div>
                    `;
                    container.innerHTML += chatHtml;
                    lastUserId = chat.user_id;
                });
                container.scrollTop = container.scrollHeight;
            } else {
                container.innerHTML = `<div style="text-align:center; padding: 2rem; color: var(--danger); position:relative; z-index:2;">${res.message}</div>`;
            }
        })
        .catch(err => {
            document.getElementById('chatMessagesContainer').innerHTML = `<div style="text-align:center; padding: 2rem; color: var(--danger); position:relative; z-index:2;">Gagal memuat obrolan. Error: ${err.message}</div>`;
        });
}

function sendChat() {
    if(!currentChatTaskId) return;
    const input = document.getElementById('chatInput');
    const message = input.value.trim();
    if(!message) return;
    
    // Nonaktifkan tombol sementara dan ubah icon jadi spinner
    const sendBtn = document.getElementById('chatSendBtn');
    sendBtn.disabled = true;
    const originalIcon = sendBtn.innerHTML;
    sendBtn.innerHTML = `<svg viewBox="0 0 50 50" width="16" height="16" style="animation: chatDotSpin 1s steps(6, end) infinite; transform-origin: center;">
        <circle cx="25" cy="5" r="5" fill="var(--primary)" opacity="1"/>
        <circle cx="42.32" cy="15" r="5" fill="var(--primary)" opacity="0.8"/>
        <circle cx="42.32" cy="35" r="5" fill="var(--primary)" opacity="0.6"/>
        <circle cx="25" cy="45" r="5" fill="var(--primary)" opacity="0.4"/>
        <circle cx="7.68" cy="35" r="5" fill="var(--primary)" opacity="0.2"/>
        <circle cx="7.68" cy="15" r="5" fill="var(--primary)" opacity="0.1"/>
    </svg>`;

    const formData = new FormData();
    
    let finalMessage = message;
    if (currentReplyText) {
        const rIdStr = currentReplyId ? `:${currentReplyId}` : '';
        finalMessage = `[REPLY${rIdStr}]${currentReplyText}[/REPLY]\n${finalMessage}`;
    }
    formData.append('message', finalMessage);

    fetch(`dashboard.php?api_action=send_chat&task_id=${currentChatTaskId}`, {
        method: 'POST',
        body: formData
    })
    .then(async res => {
        const text = await res.text();
        try {
            return JSON.parse(text);
        } catch(e) {
            console.error("Gagal parse JSON:", text);
            throw new Error("Respons bukan JSON. Teks respons: " + text.substring(0, 50));
        }
    })
    .then(res => {
        sendBtn.disabled = false;
        sendBtn.innerHTML = originalIcon;
        if(res.status === 'success') {
            input.value = '';
            cancelReply();
            fetchChats();
        } else {
            alert('Gagal mengirim pesan: ' + res.message);
        }
    })
    .catch(err => {
        sendBtn.disabled = false;
        sendBtn.innerHTML = originalIcon;
        alert('Terjadi kesalahan jaringan: ' + err.message);
    });
}

document.getElementById('chatSendBtn').addEventListener('click', sendChat);
document.getElementById('chatInput').addEventListener('keypress', function(e) {
    if(e.key === 'Enter') sendChat();
});

// ─── Chat Search Logic ───
window._chatSearchOpen = false;
let chatSearchMatches = [];
let currentSearchIndex = -1;
let lastSearchQuery = '';

function toggleChatSearch() {
    const searchBar = document.getElementById('chatSearchBar');
    const toggleBtn = document.getElementById('chatSearchToggleBtn');
    const searchInput = document.getElementById('chatSearchInput');
    
    window._chatSearchOpen = !window._chatSearchOpen;
    
    if (window._chatSearchOpen) {
        searchBar.classList.add('open');
        toggleBtn.style.color = 'var(--primary)';
        setTimeout(() => searchInput.focus(), 300); // Focus after transition
    } else {
        searchBar.classList.remove('open');
        toggleBtn.style.color = 'var(--text-secondary)';
        clearChatSearch();
        searchInput.value = '';
    }
}

function clearChatSearch() {
    const bubbles = document.querySelectorAll('.chat-bubble');
    bubbles.forEach(bubble => {
        // Hapus highlight dari HTML
        bubble.innerHTML = bubble.innerHTML.replace(/<span class="chat-search-highlight[^>]*">(.*?)<\/span>/gi, '$1');
    });
    chatSearchMatches = [];
    currentSearchIndex = -1;
    document.getElementById('chatSearchCount').textContent = '';
}

function onChatSearchInput(query) {
    query = query.trim().toLowerCase();
    
    if (query === lastSearchQuery) return;
    lastSearchQuery = query;
    
    clearChatSearch();
    
    if (query.length === 0) return;

    const bubbles = document.querySelectorAll('.chat-bubble');
    let totalMatches = 0;
    
    bubbles.forEach(bubble => {
        // Simpan teks asli tanpa tag HTML highlight lama (sudah di clear)
        // Note: Kita harus hati-hati agar tidak menimpa HTML struktur lain jika ada
        const originalText = bubble.textContent; 
        const lowerText = originalText.toLowerCase();
        
        if (lowerText.includes(query)) {
            // Regex untuk case-insensitive replace, hindari tag HTML jika bubble bisa berisi HTML (dalam hal ini hanya teks dari server yg di escape)
            const regex = new RegExp(`(${query.replace(/[.*+?^$\\{\\}()|[\\]\\\\]/g, '\\\\$&')})`, 'gi');
            bubble.innerHTML = originalText.replace(regex, '<span class="chat-search-highlight">$1</span>');
            
            // Ambil elemen highlight yang baru dibuat
            const highlightsInBubble = bubble.querySelectorAll('.chat-search-highlight');
            highlightsInBubble.forEach(hl => {
                chatSearchMatches.push(hl);
                totalMatches++;
            });
        }
    });

    if (totalMatches > 0) {
        currentSearchIndex = 0;
        updateChatSearchNav();
        scrollToCurrentMatch();
    } else {
        document.getElementById('chatSearchCount').textContent = '0/0';
    }
}

function updateChatSearchNav() {
    if (chatSearchMatches.length === 0) return;
    document.getElementById('chatSearchCount').textContent = `${currentSearchIndex + 1}/${chatSearchMatches.length}`;
    
    // Reset warna class current
    chatSearchMatches.forEach(hl => hl.classList.remove('current'));
    
    // Tambah class current ke elemen aktif
    if(chatSearchMatches[currentSearchIndex]) {
        chatSearchMatches[currentSearchIndex].classList.add('current');
    }
}

function scrollToCurrentMatch() {
    if (!chatSearchMatches[currentSearchIndex]) return;
    
    const target = chatSearchMatches[currentSearchIndex];
    
    // Menggunakan scrollIntoView agar browser otomatis menghitung posisi elemen
    // dan menempatkannya di tengah area yang bisa discroll
    target.scrollIntoView({
        behavior: 'smooth',
        block: 'center'
    });
}

function navigateChatSearch(direction) {
    if (chatSearchMatches.length === 0) return;
    
    currentSearchIndex += direction;
    
    // Loop
    if (currentSearchIndex >= chatSearchMatches.length) {
        currentSearchIndex = 0;
    } else if (currentSearchIndex < 0) {
        currentSearchIndex = chatSearchMatches.length - 1;
    }
    
    updateChatSearchNav();
    scrollToCurrentMatch();
}

function handleChatSearchKey(e) {
    if (e.key === 'Enter') {
        e.preventDefault(); // Mencegah submit dll
        if (e.shiftKey) {
            navigateChatSearch(-1); // Shift+Enter -> Atas
        } else {
            navigateChatSearch(1);  // Enter -> Bawah
        }
    } else if (e.key === 'Escape') {
        toggleChatSearch();
    }
}
</script>
<script src="assets/js/script.js?v=6"></script>
<script>
window.modalFriends = <?= json_encode($friends_list ?? []) ?>;
window._currentTasksRaw = <?= $js_tasks_json ?>;
</script>
</body>
</html>