<?php
// user_profile.php — Halaman Profil Teman
require_once 'config.php';
require_login();

$me = (int)$_SESSION['user_id'];

// Ambil ID yang dituju
$target_id = (int)($_GET['id'] ?? 0);

// Jika melihat profil diri sendiri, redirect ke profile.php
if ($target_id === $me || $target_id <= 0) {
    header('Location: profile.php');
    exit;
}

// Ambil data target user
$stmt = $pdo->prepare("SELECT id, username, email, profile_photo FROM users WHERE id = ?");
$stmt->execute([$target_id]);
$target = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$target) {
    header('Location: friends.php');
    exit;
}

// Cek apakah berteman
$fs_stmt = $pdo->prepare("
    SELECT status FROM friendships
    WHERE ((requester_id = ? AND receiver_id = ?) OR (requester_id = ? AND receiver_id = ?))
    LIMIT 1
");
$fs_stmt->execute([$me, $target_id, $target_id, $me]);
$friendship = $fs_stmt->fetch(PDO::FETCH_ASSOC);
$is_friend  = ($friendship && $friendship['status'] === 'accepted');

// Avatar target
$target_avatar = 'uploads/' . $target['profile_photo'];
if ($target['profile_photo'] === 'default_avatar.svg' || !file_exists($target_avatar)) {
    $target_avatar = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

// Statistik target user
try {
    $stat_stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'Completed') AS completed,
            SUM(status = 'Pending')   AS pending
        FROM tasks WHERE user_id = ?
    ");
    $stat_stmt->execute([$target_id]);
    $stats = $stat_stmt->fetch();
} catch (PDOException $e) {
    $stats = ['total' => 0, 'completed' => 0, 'pending' => 0];
}

// Hitung teman target
try {
    $fc_stmt = $pdo->prepare("SELECT COUNT(*) FROM friendships WHERE (requester_id = ? OR receiver_id = ?) AND status = 'accepted'");
    $fc_stmt->execute([$target_id, $target_id]);
    $friend_count = (int)$fc_stmt->fetchColumn();
} catch (PDOException $e) {
    $friend_count = 0;
}

// Tugas bersama (scope group, di mana keduanya terlibat)
try {
    $shared_stmt = $pdo->prepare("
        SELECT COUNT(*) FROM tasks t
        INNER JOIN task_members tm ON tm.task_id = t.id
        WHERE t.scope = 'group'
          AND ((t.user_id = ? AND tm.user_id = ?) OR (t.user_id = ? AND tm.user_id = ?))
    ");
    $shared_stmt->execute([$me, $target_id, $target_id, $me]);
    $shared_tasks = (int)$shared_stmt->fetchColumn();
} catch (PDOException $e) {
    $shared_tasks = 0;
}

// Data user login (untuk sidebar)
$u_stmt = $pdo->prepare("SELECT username, email, profile_photo FROM users WHERE id = ?");
$u_stmt->execute([$me]);
$me_user = $u_stmt->fetch();
$me_avatar = 'uploads/' . $me_user['profile_photo'];
if ($me_user['profile_photo'] === 'default_avatar.svg' || !file_exists($me_avatar)) {
    $me_avatar = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

function avatar_color_up($username) {
    $colors = ['#8f5fe8','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#06b6d4','#84cc16'];
    return $colors[ord($username[0]) % count($colors)];
}
$target_color = avatar_color_up($target['username']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil <?= htmlspecialchars($target['username']) ?> | NextDo</title>
    <link rel="icon" href="assets/images/nexticon.png" type="image/png">
    <link rel="stylesheet" href="assets/css/style.css?v=12">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .profile-hero {
            background: linear-gradient(135deg, var(--primary) 0%, var(--secondary, #7c3aed) 100%);
            border-radius: 1.25rem;
            padding: 2.5rem 2rem 1.5rem;
            display: flex;
            align-items: center;
            gap: 2rem;
            margin-bottom: 1.5rem;
            position: relative;
            overflow: hidden;
        }
        .profile-hero::before {
            content: '';
            position: absolute;
            top: -40px; right: -40px;
            width: 180px; height: 180px;
            background: rgba(255,255,255,.08);
            border-radius: 50%;
        }
        .profile-hero::after {
            content: '';
            position: absolute;
            bottom: -50px; left: 30%;
            width: 250px; height: 250px;
            background: rgba(255,255,255,.05);
            border-radius: 50%;
        }
        .profile-hero-avatar {
            width: 96px;
            height: 96px;
            border-radius: 50%;
            border: 4px solid rgba(255,255,255,.4);
            object-fit: cover;
            flex-shrink: 0;
            position: relative;
            z-index: 1;
        }
        .profile-hero-avatar-init {
            width: 96px;
            height: 96px;
            border-radius: 50%;
            border: 4px solid rgba(255,255,255,.4);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.2rem;
            font-weight: 800;
            color: #fff;
            flex-shrink: 0;
            position: relative;
            z-index: 1;
        }
        .profile-hero-info {
            position: relative;
            z-index: 1;
        }
        .profile-hero-info h2 {
            font-size: 1.6rem;
            font-weight: 800;
            color: #fff;
            margin: 0 0 .25rem;
        }
        .profile-hero-info p {
            color: rgba(255,255,255,.75);
            font-size: .9rem;
            margin: 0 0 .75rem;
        }
        .profile-hero-actions {
            display: flex;
            gap: .6rem;
        }
        .btn-hero {
            display: inline-flex;
            align-items: center;
            gap: .4rem;
            padding: .5rem 1.1rem;
            border-radius: .75rem;
            font-size: .85rem;
            font-weight: 600;
            cursor: pointer;
            border: none;
            transition: all .2s;
        }
        .btn-hero-primary {
            background: #fff;
            color: var(--primary);
        }
        .btn-hero-primary:hover { background: rgba(255,255,255,.9); transform: translateY(-1px); }
        .btn-hero-secondary {
            background: rgba(255,255,255,.2);
            color: #fff;
            border: 1px solid rgba(255,255,255,.3);
        }
        .btn-hero-secondary:hover { background: rgba(255,255,255,.3); transform: translateY(-1px); }

        .stats-row {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .stat-card {
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            border-radius: 1rem;
            padding: 1.25rem;
            text-align: center;
            transition: transform .2s, box-shadow .2s;
        }
        .stat-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-sm); }
        .stat-card-value {
            font-size: 1.8rem;
            font-weight: 800;
            color: var(--text-primary);
            line-height: 1;
            margin-bottom: .3rem;
        }
        .stat-card-label {
            font-size: .75rem;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: .05em;
        }
        .stat-card-icon {
            font-size: 1.2rem;
            margin-bottom: .5rem;
        }

        .not-friend-banner {
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            border-radius: 1rem;
            padding: 2.5rem;
            text-align: center;
            color: var(--text-secondary);
        }
        .not-friend-banner i {
            font-size: 3rem;
            margin-bottom: 1rem;
            display: block;
            color: var(--border-color);
        }

        @media (max-width: 768px) {
            .stats-row { grid-template-columns: 1fr 1fr; }
            .profile-hero { flex-direction: column; text-align: center; }
            .profile-hero-actions { justify-content: center; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="assets/images/nexticon.png" alt="NextDo Logo" style="width:26px;height:26px;object-fit:contain;">
            NextDo
        </div>
        <ul class="sidebar-menu">
            <li class="sidebar-item">
                <a href="dashboard.php"><i class="fa-solid fa-gauge"></i><span>Dashboard</span></a>
            </li>
            <li class="sidebar-item active">
                <a href="friends.php"><i class="fa-solid fa-user-group"></i><span>Teman</span></a>
            </li>
            <li class="sidebar-item">
                <a href="pesan.php"><i class="fa-solid fa-comment-dots"></i><span>Pesan</span></a>
            </li>
            <li class="sidebar-item">
                <a href="#" onclick="return false;">
                    <i class="fa-solid fa-circle-plus"></i><span>Tambah Tugas</span>
                </a>
            </li>
        </ul>
        <div class="sidebar-footer">
            <a href="profile.php" class="sidebar-user-link">
                <img src="<?= $me_avatar ?>" alt="Avatar" class="sidebar-avatar">
                <span translate="no"><?= sanitize_input($me_user['username']) ?></span>
            </a>
            <li class="sidebar-item" style="list-style:none;">
                <a href="logout.php" style="color:var(--danger);"><i class="fa-solid fa-right-from-bracket"></i><span>Keluar</span></a>
            </li>
        </div>
    </aside>

    <!-- Main -->
    <main class="main-content">
        <header class="top-navbar">
            <div style="display:flex;align-items:center;gap:1rem;">
                <button class="menu-toggle-btn" id="menuToggleBtn"><i class="fa-solid fa-bars"></i></button>
                <div style="display:flex;align-items:center;gap:.6rem;">
                    <a href="javascript:history.back()" style="color:var(--text-secondary);font-size:.85rem;text-decoration:none;display:flex;align-items:center;gap:.3rem;">
                        <i class="fa-solid fa-arrow-left"></i> Kembali
                    </a>
                    <span style="color:var(--border-color);">/</span>
                    <h2 style="font-size:1rem;" translate="no"><?= htmlspecialchars($target['username']) ?></h2>
                </div>
            </div>
            <div class="navbar-actions">
                <a href="profile.php" class="navbar-user" title="Edit Profil">
                    <img src="<?= $me_avatar ?>" alt="Profile" class="navbar-avatar">
                    <div class="navbar-user-info">
                        <h4 translate="no"><?= sanitize_input($me_user['username']) ?></h4>
                        <p><?= sanitize_input($me_user['email']) ?></p>
                    </div>
                </a>
            </div>
        </header>

        <!-- Profile Hero -->
        <div class="profile-hero">
            <?php if (strpos($target_avatar, 'data:') === 0): ?>
                <div class="profile-hero-avatar-init" style="background: <?= $target_color ?>;">
                    <?= strtoupper(substr($target['username'], 0, 1)) ?>
                </div>
            <?php else: ?>
                <img src="<?= $target_avatar ?>" alt="Avatar" class="profile-hero-avatar">
            <?php endif; ?>

            <div class="profile-hero-info">
                <h2 translate="no"><?= htmlspecialchars($target['username']) ?></h2>
                <p><i class="fa-solid fa-users" style="margin-right:.3rem;"></i><?= $friend_count ?> teman</p>
                <div class="profile-hero-actions">
                    <?php if ($is_friend): ?>
                        <a href="pesan.php?friend=<?= $target_id ?>" class="btn-hero btn-hero-primary">
                            <i class="fa-solid fa-comment-dots"></i> Kirim Pesan
                        </a>
                    <?php endif; ?>

                </div>
            </div>
        </div>

        <!-- Stats Row -->
        <div class="stats-row">
            <div class="stat-card">
                <div class="stat-card-icon" style="color:var(--primary);">
                    <i class="fa-solid fa-list-check"></i>
                </div>
                <div class="stat-card-value"><?= (int)($stats['total'] ?? 0) ?></div>
                <div class="stat-card-label">Total Tugas</div>
            </div>
            <div class="stat-card">
                <div class="stat-card-icon" style="color:var(--success);">
                    <i class="fa-solid fa-circle-check"></i>
                </div>
                <div class="stat-card-value"><?= (int)($stats['completed'] ?? 0) ?></div>
                <div class="stat-card-label">Selesai</div>
            </div>
            <div class="stat-card">
                <div class="stat-card-icon" style="color:var(--warning);">
                    <i class="fa-solid fa-clock"></i>
                </div>
                <div class="stat-card-value"><?= (int)($stats['pending'] ?? 0) ?></div>
                <div class="stat-card-label">Belum Selesai</div>
            </div>
            <div class="stat-card">
                <div class="stat-card-icon" style="color:var(--info, #06b6d4);">
                    <i class="fa-solid fa-handshake"></i>
                </div>
                <div class="stat-card-value"><?= $shared_tasks ?></div>
                <div class="stat-card-label">Tugas Bersama</div>
            </div>
        </div>

        <?php if (!$is_friend): ?>
            <div class="not-friend-banner">
                <i class="fa-solid fa-lock"></i>
                <h3 style="margin:0 0 .5rem;color:var(--text-primary);">Profil Terbatas</h3>
                <p style="margin:0;font-size:.9rem;">Anda belum berteman dengan pengguna ini. Tambahkan sebagai teman untuk melihat info lebih lanjut.</p>
            </div>
        <?php endif; ?>

    </main>
</div>

<script src="assets/js/script.js?v=12"></script>
<script>
    // Sidebar toggle
    const menuToggleBtn = document.getElementById('menuToggleBtn');
    const sidebar = document.getElementById('sidebar');
    if (menuToggleBtn && sidebar) {
        menuToggleBtn.addEventListener('click', () => sidebar.classList.toggle('open'));
    }
</script>
</body>
</html>
