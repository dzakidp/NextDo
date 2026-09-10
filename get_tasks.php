<?php
/**
 * Endpoint AJAX — mengembalikan JSON berisi:
 * - HTML daftar tugas (sudah di-render)
 * - Statistik terbaru (total, selesai, pending, overdue)
 * - Data tasks mentah untuk PDF export
 *
 * Dipakai oleh dashboard.php untuk filter & search tanpa reload halaman.
 */
require_once 'config.php';
require_login();
header('Content-Type: application/json');

$user_id = $_SESSION['user_id'];

// ── Filter & Search ──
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
    echo json_encode(['ok' => false, 'msg' => 'Gagal mengambil tugas']);
    exit;
}

// ── Statistik global (TIDAK terpengaruh filter — selalu dari semua task) ──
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

    $total_tasks   = count($all_my_tasks);
    $completed     = 0;
    $pending       = 0;
    $overdue       = 0;
    foreach ($all_my_tasks as $t) {
        if ($t['status'] === 'Completed') $completed++;
        if ($t['status'] === 'Pending')   $pending++;
        if ($t['status'] === 'Pending' && !empty($t['deadline']) && strtotime($t['deadline']) < time()) $overdue++;
    }
    $completion_rate = ($total_tasks > 0) ? round(($completed / $total_tasks) * 100) : 0;
} catch (PDOException $e) {
    $total_tasks = $completed = $pending = $overdue = $completion_rate = 0;
}

// ── Calculate Weekly Analysis for Chart Update ──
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
$weekly_data = array_values($weekly_map);

// ── Fetch Activity Logs ──
try {
    $log_stmt = $pdo->prepare("
        SELECT al.*, u.username as actor_name
        FROM activity_log al
        LEFT JOIN users u ON al.actor_id = u.id
        WHERE al.user_id = ?
        ORDER BY al.created_at DESC
        LIMIT 10
    ");
    $log_stmt->execute([$user_id]);
    $activity_logs = $log_stmt->fetchAll();
} catch (PDOException $e) {
    $activity_logs = [];
}

ob_start();
if (empty($activity_logs)):
?>
    <li style="text-align:center;color:var(--text-secondary);font-size:.85rem;padding:1rem 0;">
        Belum ada catatan aktivitas.
    </li>
<?php else: ?>
    <?php foreach ($activity_logs as $log):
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

        $by_other = !empty($log['actor_id']) && (int)$log['actor_id'] !== (int)$user_id;
        $actor_label = $by_other ? htmlspecialchars($log['actor_name']) : null;
    ?>
    <li class="activity-feed-item">
        <div class="activity-icon"><i class="fa-solid <?= $icon_class ?>"></i></div>
        <div class="activity-details">
            <div class="activity-text" translate="no">
                <?= htmlspecialchars($log['action']) ?>
                <?php if($by_other): ?>
                    <span style="font-size:0.75rem;color:var(--text-secondary);font-weight:normal;margin-left:4px;">(oleh <?= $actor_label ?>)</span>
                <?php endif; ?>
            </div>
            <div class="activity-time"><?= date('d M Y H:i', strtotime($log['created_at'])) ?></div>
        </div>
    </li>
    <?php endforeach; ?>
<?php
endif;
$activity_logs_html = ob_get_clean();

// ── Render HTML daftar tugas (sama persis dengan dashboard.php) ──
ob_start();
if (empty($tasks)):
?>
    <div class="empty-state">
        <i class="fa-regular fa-folder-open"></i>
        <p>Tidak ada tugas yang ditemukan.</p>
    </div>
<?php
else:
    foreach ($tasks as $task):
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
<?php
    endforeach;
endif;
$html = ob_get_clean();

echo json_encode([
    'ok'          => true,
    'html'        => $html,
    'activity_logs_html' => $activity_logs_html,
    'tasks_raw'   => $tasks,
    'stats' => [
        'total'            => $total_tasks,
        'completed'        => $completed,
        'pending'          => $pending,
        'overdue'          => $overdue,
        'completion_rate'  => $completion_rate,
        'weekly_data'      => $weekly_data,
    ],
]);