<?php
require_once 'config.php';
require_login();

$user_id = $_SESSION['user_id'];

// Fetch user info for sidebar
$u_stmt = $pdo->prepare("SELECT username, email, profile_photo FROM users WHERE id = ?");
$u_stmt->execute([$user_id]);
$user = $u_stmt->fetch();
$avatar_src = 'uploads/' . $user['profile_photo'];
if ($user['profile_photo'] === 'default_avatar.svg' || !file_exists($avatar_src)) {
    $avatar_src = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

// Pending requests masuk
$req_stmt = $pdo->prepare("
    SELECT u.id, u.username, u.profile_photo, f.created_at
    FROM friendships f
    JOIN users u ON u.id = f.requester_id
    WHERE f.receiver_id = ? AND f.status = 'pending'
    ORDER BY f.created_at DESC
");
$req_stmt->execute([$user_id]);
$incoming = $req_stmt->fetchAll();

// Daftar teman yang sudah accepted
$fr_stmt = $pdo->prepare("
    SELECT u.id, u.username, u.profile_photo
    FROM friendships f
    JOIN users u ON u.id = CASE WHEN f.requester_id = :me THEN f.receiver_id ELSE f.requester_id END
    WHERE (f.requester_id = :me2 OR f.receiver_id = :me3) AND f.status = 'accepted'
    ORDER BY u.username ASC
");
$fr_stmt->execute([':me' => $user_id, ':me2' => $user_id, ':me3' => $user_id]);
$friends = $fr_stmt->fetchAll();

// Warna avatar berdasarkan inisial
function avatar_color($username) {
    $colors = ['#8f5fe8','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#06b6d4','#84cc16'];
    return $colors[ord($username[0]) % count($colors)];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teman | NextDo</title>
    <link rel="icon" href="assets/images/nexticon.png" type="image/png">
    <link rel="stylesheet" href="assets/css/style.css?v=12">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        /* ── Friends Page Styles ── */
        .friends-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.5rem;
            align-items: start;
        }

        /* Avatar lingkaran dengan inisial */
        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 1rem;
            color: #fff;
            flex-shrink: 0;
            text-transform: uppercase;
        }

        /* Kartu user di hasil pencarian & list teman */
        .user-card {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: .85rem 1rem;
            background: var(--bg-primary);
            border-radius: .75rem;
            border: 1px solid var(--border-color);
            transition: transform .2s, box-shadow .2s;
            animation: fadeSlideIn .25s ease;
        }
        .user-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-sm);
        }

        @keyframes fadeSlideIn {
            from { opacity: 0; transform: translateY(6px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        .user-card-info {
            display: flex;
            align-items: center;
            gap: .75rem;
        }

        .user-card-name {
            font-weight: 600;
            font-size: .9rem;
        }

        .user-card-sub {
            font-size: .72rem;
            color: var(--text-secondary);
            margin-top: .1rem;
        }

        /* Badge status */
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: .3rem;
            font-size: .75rem;
            font-weight: 500;
            padding: .3rem .7rem;
            border-radius: 999px;
        }
        .status-badge.accepted  { background: var(--success-light); color: var(--success); }
        .status-badge.pending   { background: var(--warning-light); color: var(--warning); }

        /* Search box */
        .friend-search-box {
            position: relative;
            margin-bottom: 1rem;
        }
        .friend-search-box > i {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-secondary);
            pointer-events: none;
        }
        .friend-search-box input {
            padding-left: 2.5rem;
            padding-right: 2.5rem;
        }
        /* Tombol clear search */
        .friend-search-box .clear-btn {
            position: absolute;
            right: .75rem;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: var(--text-secondary);
            cursor: pointer;
            font-size: .85rem;
            display: none;
        }
        .friend-search-box input:not(:placeholder-shown) + .clear-btn { display: block; }

        /* Loading spinner */
        .search-loading {
            text-align: center;
            padding: 1.5rem;
            color: var(--text-secondary);
            font-size: .85rem;
            display: none;
        }

        /* Empty hasil pencarian */
        .search-empty {
            text-align: center;
            padding: 1.5rem;
            color: var(--text-secondary);
            font-size: .85rem;
            display: none;
        }
        .search-empty i { font-size: 1.5rem; margin-bottom: .5rem; display: block; }

        /* Request card */
        .request-card {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: .85rem 1rem;
            background: var(--bg-primary);
            border-radius: .75rem;
            border: 1px solid var(--border-color);
            transition: all .3s ease;
        }
        .request-card.removing {
            opacity: 0;
            transform: translateX(20px);
        }

        /* Jumlah badge di header */
        .count-badge {
            background: var(--danger);
            color: #fff;
            border-radius: 999px;
            font-size: .68rem;
            font-weight: 700;
            padding: .15rem .5rem;
            margin-left: .4rem;
            vertical-align: middle;
        }

        /* Toast notifikasi */
        #friendToast {
            position: fixed;
            bottom: 1.5rem;
            right: 1.5rem;
            background: var(--bg-sidebar);
            color: #fff;
            padding: .75rem 1.25rem;
            border-radius: .75rem;
            font-size: .875rem;
            box-shadow: var(--shadow-lg);
            z-index: 9999;
            display: flex;
            align-items: center;
            gap: .6rem;
            opacity: 0;
            transform: translateY(10px);
            transition: all .3s ease;
            pointer-events: none;
        }
        #friendToast.show {
            opacity: 1;
            transform: translateY(0);
        }
        #friendToast.toast-success i { color: var(--success); }
        #friendToast.toast-error   i { color: var(--danger); }

        /* Section title dengan border bawah */
        .friends-section-title {
            font-size: 1rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: .5rem;
            margin-bottom: 1rem;
            padding-bottom: .75rem;
            border-bottom: 1px solid var(--border-color);
        }

        /* List container */
        .user-list {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: .6rem;
            max-height: 420px;
            overflow-y: auto;
            padding-right: .25rem;
        }
        .user-list::-webkit-scrollbar { width: 4px; }
        .user-list::-webkit-scrollbar-thumb { background: var(--border-color); border-radius: 4px; }

        /* Konfirmasi unfriend */
        .confirm-unfriend {
            display: none;
            gap: .4rem;
        }
        .confirm-unfriend.show { display: flex; }

        @media (max-width: 768px) {
            .friends-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
<div class="dashboard-container">

    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="assets/images/nexticon.png" alt="NextDo Logo" style="width: 26px; height: 26px; object-fit: contain;">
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
                <a href="logout.php" style="color:var(--danger);"><i class="fa-solid fa-right-from-bracket"></i><span>Keluar</span></a>
            </li>
        </div>
    </aside>

    <!-- Main -->
    <main class="main-content">
        <header class="top-navbar">
            <div style="display:flex;align-items:center;gap:1rem;">
                <button class="menu-toggle-btn" id="menuToggleBtn"><i class="fa-solid fa-bars"></i></button>
                <h2>Teman</h2>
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

        <div class="friends-grid">

            <!-- ═══════════════════════════════
                 KOLOM KIRI: Cari + Permintaan
                 ═══════════════════════════════ -->
            <div style="display:flex;flex-direction:column;gap:1.5rem;">

                <!-- Cari Pengguna -->
                <div class="section-card">
                    <h3 class="friends-section-title">
                        <i class="fa-solid fa-magnifying-glass" style="color:var(--primary);"></i>
                        Cari Pengguna
                    </h3>

                    <div class="friend-search-box">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input
                            type="text"
                            id="friendSearch"
                            class="form-control"
                            placeholder="Ketik username untuk mencari..."
                            autocomplete="off">
                        <button class="clear-btn" id="clearSearch" tabindex="-1">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>

                    <!-- Loading -->
                    <div class="search-loading" id="searchLoading">
                        <i class="fa-solid fa-spinner fa-spin"></i> Mencari...
                    </div>

                    <!-- Hasil pencarian -->
                    <ul class="user-list" id="searchResults" style="max-height:none;"></ul>

                    <!-- Empty state -->
                    <div class="search-empty" id="searchEmpty">
                        <i class="fa-solid fa-user-slash"></i>
                        Tidak ada pengguna ditemukan untuk "<span id="searchKeyword"></span>"
                    </div>

                    <!-- Placeholder awal -->
                    <div id="searchPlaceholder" style="text-align:center;padding:1.5rem;color:var(--text-secondary);font-size:.85rem;">
                        <i class="fa-solid fa-users" style="font-size:2rem;margin-bottom:.5rem;display:block;color:var(--border-color);"></i>
                        Ketik minimal 2 karakter untuk mencari teman
                    </div>
                </div>

                <!-- Permintaan Masuk -->
                <div class="section-card">
                    <h3 class="friends-section-title">
                        <i class="fa-solid fa-bell" style="color:var(--warning);"></i>
                        Permintaan Masuk
                        <?php if (!empty($incoming)): ?>
                            <span class="count-badge" id="incomingCount"><?= count($incoming) ?></span>
                        <?php endif; ?>
                    </h3>

                    <?php if (empty($incoming)): ?>
                        <div style="text-align:center;padding:1.5rem;color:var(--text-secondary);font-size:.85rem;" id="noIncoming">
                            <i class="fa-regular fa-bell-slash" style="font-size:1.5rem;display:block;margin-bottom:.5rem;"></i>
                            Tidak ada permintaan masuk
                        </div>
                    <?php else: ?>
                        <ul class="user-list" id="incomingList">
                            <?php foreach ($incoming as $r): 
                                $color = avatar_color($r['username']);
                                $f_avatar = 'uploads/' . $r['profile_photo'];
                                $has_avatar = ($r['profile_photo'] && $r['profile_photo'] !== 'default_avatar.svg' && file_exists($f_avatar));
                            ?>
                            <li class="request-card" id="req-<?= $r['id'] ?>">
                                <div class="user-card-info">
                                    <?php if ($has_avatar): ?>
                                    <img src="<?= $f_avatar ?>" alt="Avatar" class="user-avatar" style="object-fit:cover; border:none; background:transparent;">
                                    <?php else: ?>
                                    <div class="user-avatar" style="background:<?= $color ?>;">
                                        <?= strtoupper(substr($r['username'], 0, 1)) ?>
                                    </div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="user-card-name" translate="no"><?= sanitize_input($r['username']) ?></div>
                                        <div class="user-card-sub">
                                            <i class="fa-regular fa-clock"></i>
                                            <?= date('d M Y, H:i', strtotime($r['created_at'])) ?>
                                        </div>
                                    </div>
                                </div>
                                <div style="display:flex;gap:.4rem;">
                                    <button class="btn btn-primary btn-sm"
                                        onclick="friendAction('accept', <?= $r['id'] ?>, this)"
                                        title="Terima">
                                        <i class="fa-solid fa-check"></i> Terima
                                    </button>
                                    <button class="btn btn-secondary btn-sm"
                                        onclick="friendAction('reject', <?= $r['id'] ?>, this)"
                                        title="Tolak">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                </div>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <div style="display:none;text-align:center;padding:1.5rem;color:var(--text-secondary);font-size:.85rem;" id="noIncoming2">
                            <i class="fa-regular fa-bell-slash" style="font-size:1.5rem;display:block;margin-bottom:.5rem;"></i>
                            Tidak ada permintaan masuk
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ═══════════════════════════════
                 KOLOM KANAN: Daftar Teman
                 ═══════════════════════════════ -->
            <div>
                <div class="section-card">
                    <h3 class="friends-section-title">
                        <i class="fa-solid fa-users" style="color:var(--primary);"></i>
                        Teman Saya
                        <span style="color:var(--text-secondary);font-size:.8rem;font-weight:400;margin-left:.25rem;" id="friendCount">(<?= count($friends) ?>)</span>
                    </h3>

                    <!-- Search dalam daftar teman -->
                    <?php if (count($friends) > 4): ?>
                    <div class="friend-search-box" style="margin-bottom:.75rem;">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="filterFriends" class="form-control" placeholder="Filter teman..." autocomplete="off">
                        <button class="clear-btn" id="clearFilter" tabindex="-1">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <?php endif; ?>

                    <?php if (empty($friends)): ?>
                        <div class="empty-state" style="padding:2rem 1rem;" id="friendsEmpty">
                            <i class="fa-regular fa-face-smile"></i>
                            <p>Belum ada teman.<br>Cari username teman kamu!</p>
                        </div>
                    <?php else: ?>
                        <ul class="user-list" id="friendsList">
                            <?php foreach ($friends as $f):
                                $color = avatar_color($f['username']);
                                $f_avatar = 'uploads/' . $f['profile_photo'];
                                $has_avatar = ($f['profile_photo'] && $f['profile_photo'] !== 'default_avatar.svg' && file_exists($f_avatar));
                            ?>
                            <li class="user-card" id="friend-<?= $f['id'] ?>" data-name="<?= strtolower($f['username']) ?>">
                                <div class="user-card-info" style="cursor:pointer;" onclick="window.location='user_profile.php?id=<?= $f['id'] ?>'">
                                    <?php if ($has_avatar): ?>
                                    <img src="<?= $f_avatar ?>" alt="Avatar" class="user-avatar" style="object-fit:cover; border:none; background:transparent;">
                                    <?php else: ?>
                                    <div class="user-avatar" style="background:<?= $color ?>;">
                                        <?= strtoupper(substr($f['username'], 0, 1)) ?>
                                    </div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="user-card-name" translate="no"><?= sanitize_input($f['username']) ?></div>
                                        <div class="user-card-sub" style="margin-top:.3rem;">
                                            <span class="status-badge accepted">
                                                <i class="fa-solid fa-circle" style="font-size:.4rem;"></i> Teman
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <!-- Tombol hapus dengan konfirmasi -->
                                <div style="display:flex;align-items:center;gap:.4rem;">
                                    <button class="btn btn-secondary btn-sm unfriend-toggle"
                                        onclick="toggleUnfriendConfirm(<?= $f['id'] ?>)"
                                        title="Hapus teman">
                                        <i class="fa-solid fa-user-minus"></i>
                                    </button>
                                    <!-- Konfirmasi muncul setelah klik -->
                                    <div class="confirm-unfriend" id="confirm-<?= $f['id'] ?>">
                                        <span style="font-size:.75rem;color:var(--text-secondary);">Yakin?</span>
                                        <button class="btn btn-danger btn-sm"
                                            onclick="friendAction('unfriend', <?= $f['id'] ?>, this)">
                                            <i class="fa-solid fa-trash"></i> Hapus
                                        </button>
                                        <button class="btn btn-secondary btn-sm"
                                            onclick="toggleUnfriendConfirm(<?= $f['id'] ?>)">
                                            Batal
                                        </button>
                                    </div>
                                </div>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <div style="display:none;text-align:center;padding:1rem;color:var(--text-secondary);font-size:.85rem;" id="friendsFilterEmpty">
                            Tidak ada teman dengan nama itu
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div><!-- /.friends-grid -->
    </main>
</div>

<!-- Toast notifikasi -->
<div id="friendToast">
    <i class="fa-solid fa-circle-check"></i>
    <span id="friendToastMsg">Berhasil</span>
</div>

<!-- Modal Tambah Tugas — identik dengan dashboard.php -->
<div class="modal" id="add_task_modal">
    <div class="modal-content">
        <div class="modal-header">
            <h3>Tambah Tugas Baru</h3>
            <button class="modal-close-btn" onclick="closeModal('add_task_modal')">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form action="add_task.php" method="POST">
            <div class="modal-body">

                <!-- Kiri: field utama -->
                <div class="modal-left">
                    <div class="form-group">
                        <label for="title" class="form-label">Judul Tugas</label>
                        <input type="text" id="title" name="title" class="form-control"
                               placeholder="Contoh: Belajar Pemrograman Web" required>
                    </div>

                    <div class="form-group">
                        <label for="description" class="form-label">Deskripsi (Opsional)</label>
                        <textarea id="description" name="description" class="form-control"
                                  rows="3" placeholder="Tambahkan deskripsi mengenai tugas ini..."></textarea>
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

                <!-- Kanan: scope & anggota -->
                <div class="modal-right">
                    <div class="scope-section">

                        <div class="form-group">
                            <label class="form-label">
                                <i class="fa-solid fa-earth-asia"></i> Ruang Lingkup
                            </label>
                            <div class="scope-toggle" style="display:flex;gap:.75rem;">
                                <button type="button" class="scope-btn active" data-scope="personal"
                                    onclick="setModalScope('personal')"
                                    style="flex:1;padding:.6rem;border:2px solid var(--border-color);border-radius:.5rem;background:var(--bg-primary);color:var(--text-secondary);cursor:pointer;font-size:.875rem;font-weight:500;transition:all .2s;">
                                    <i class="fa-solid fa-lock"></i> Pribadi
                                </button>
                                <button type="button" class="scope-btn" data-scope="group"
                                    onclick="setModalScope('group')"
                                    style="flex:1;padding:.6rem;border:2px solid var(--border-color);border-radius:.5rem;background:var(--bg-primary);color:var(--text-secondary);cursor:pointer;font-size:.875rem;font-weight:500;transition:all .2s;">
                                    <i class="fa-solid fa-users"></i> Kelompok
                                </button>
                            </div>
                            <input type="hidden" name="scope" id="modalScopeInput" value="personal">
                        </div>

                        <!-- Anggota — hanya muncul saat mode Kelompok -->
                        <div id="modalMemberSection" style="display:none;">
                            <div class="form-group">
                                <label class="form-label">
                                    <i class="fa-solid fa-user-plus"></i> Tambah Anggota
                                </label>
                                <p style="font-size:.8rem;color:var(--text-secondary);margin-bottom:.6rem;">
                                    Hanya teman yang sudah terhubung.
                                </p>

                                <!-- Tag anggota yang dipilih -->
                                <div id="modalMemberTags" style="margin-bottom:.5rem;min-height:32px;"></div>

                                <!-- Input pencarian teman -->
                                <div style="position:relative;">
                                    <input type="text" id="modalMemberInput" class="form-control"
                                           placeholder="Ketik nama teman...">
                                    <ul id="modalMemberSuggestions"
                                        style="display:none;position:absolute;z-index:50;
                                               background:var(--bg-secondary);
                                               border:1px solid var(--border-color);
                                               border-radius:.5rem;width:100%;max-height:180px;
                                               overflow-y:auto;box-shadow:var(--shadow-md);
                                               top:calc(100% + 4px);left:0;list-style:none;">
                                    </ul>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

            </div><!-- /.modal-body -->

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

<script>
// ── Warna avatar berdasarkan inisial (sinkron dengan PHP) ──
const AVATAR_COLORS = ['#8f5fe8','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#06b6d4','#84cc16'];
function getAvatarColor(username) {
    return AVATAR_COLORS[username.charCodeAt(0) % AVATAR_COLORS.length];
}

// ── Toast notifikasi ──
function showToast(msg, type = 'success') {
    const toast = document.getElementById('friendToast');
    const icon  = toast.querySelector('i');
    document.getElementById('friendToastMsg').textContent = msg;
    toast.className = 'show toast-' + type;
    icon.className = type === 'success' ? 'fa-solid fa-circle-check' : 'fa-solid fa-circle-exclamation';
    clearTimeout(toast._timer);
    toast._timer = setTimeout(() => { toast.className = ''; }, 3000);
}

// ── Modal helpers ──
function openModal(id)  { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }
window.onclick = e => { document.querySelectorAll('.modal').forEach(m => { if (e.target === m) m.style.display = 'none'; }); };

// ── Friend Action (AJAX, tanpa reload) ──
function friendAction(action, targetId, btn) {
    if (btn) btn.disabled = true;

    fetch('friend_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=${action}&target_id=${targetId}`
    })
    .then(r => r.json())
    .then(res => {
        if (!res.ok) {
            showToast(res.msg, 'error');
            if (btn) btn.disabled = false;
            return;
        }

        showToast(res.msg, 'success');

        if (action === 'accept') {
            // Hapus dari daftar request
            const reqEl = document.getElementById('req-' + targetId);
            if (reqEl) {
                reqEl.classList.add('removing');
                setTimeout(() => {
                    reqEl.remove();
                    updateIncomingCount();
                    // Tambahkan ke daftar teman via reload ringan (atau DOM inject)
                    // Kita reload agar list teman terupdate dengan benar
                    location.reload();
                }, 300);
            }
        } else if (action === 'reject') {
            const reqEl = document.getElementById('req-' + targetId);
            if (reqEl) {
                reqEl.classList.add('removing');
                setTimeout(() => {
                    reqEl.remove();
                    updateIncomingCount();
                    checkIncomingEmpty();
                }, 300);
            }
        } else if (action === 'unfriend') {
            const friendEl = document.getElementById('friend-' + targetId);
            if (friendEl) {
                friendEl.style.transition = 'all .3s ease';
                friendEl.style.opacity = '0';
                friendEl.style.transform = 'translateX(20px)';
                setTimeout(() => {
                    friendEl.remove();
                    updateFriendCount();
                    // Update hasil pencarian jika user ini tampil
                    const searchCard = document.getElementById('search-user-' + targetId);
                    if (searchCard) {
                        const btnArea = searchCard.querySelector('.search-user-btn');
                        if (btnArea) {
                            btnArea.innerHTML = `<button class="btn btn-primary btn-sm" onclick="friendAction('send_request', ${targetId}, this)">
                                <i class="fa-solid fa-user-plus"></i> Tambah
                            </button>`;
                        }
                    }
                }, 300);
            }
        } else if (action === 'send_request') {
            // Update tombol di hasil pencarian
            const btnArea = btn ? btn.closest('.search-user-btn') : null;
            if (btnArea) {
                btnArea.innerHTML = `<span class="status-badge pending"><i class="fa-solid fa-clock"></i> Menunggu</span>`;
            }
        }
    })
    .catch(() => {
        showToast('Terjadi kesalahan jaringan', 'error');
        if (btn) btn.disabled = false;
    });
}

// ── Update jumlah permintaan masuk ──
function updateIncomingCount() {
    const list  = document.getElementById('incomingList');
    const badge = document.getElementById('incomingCount');
    if (!list) return;
    const count = list.querySelectorAll('li').length;
    if (badge) badge.textContent = count > 0 ? count : '';
}

function checkIncomingEmpty() {
    const list = document.getElementById('incomingList');
    if (!list) return;
    const count = list.querySelectorAll('li:not(.removing)').length;
    if (count === 0) {
        const noIncoming = document.getElementById('noIncoming2') || document.getElementById('noIncoming');
        if (noIncoming) noIncoming.style.display = 'block';
        if (list) list.style.display = 'none';
    }
}

// ── Update jumlah teman ──
function updateFriendCount() {
    const list  = document.getElementById('friendsList');
    const badge = document.getElementById('friendCount');
    if (!list || !badge) return;
    const count = list.querySelectorAll('li').length;
    badge.textContent = '(' + count + ')';
    if (count === 0) {
        list.style.display = 'none';
        const empty = document.getElementById('friendsEmpty');
        if (empty) empty.style.display = 'block';
    }
}

// ── Toggle konfirmasi unfriend ──
function toggleUnfriendConfirm(id) {
    const confirm = document.getElementById('confirm-' + id);
    if (!confirm) return;
    confirm.classList.toggle('show');
}

// ── Filter teman di daftar kanan ──
const filterInput = document.getElementById('filterFriends');
if (filterInput) {
    filterInput.addEventListener('input', function() {
        const q = this.value.toLowerCase();
        const items = document.querySelectorAll('#friendsList li');
        let visible = 0;
        items.forEach(li => {
            const name = li.dataset.name || '';
            const show = name.includes(q);
            li.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        const empty = document.getElementById('friendsFilterEmpty');
        if (empty) empty.style.display = visible === 0 ? 'block' : 'none';
    });

    const clearFilterBtn = document.getElementById('clearFilter');
    if (clearFilterBtn) {
        clearFilterBtn.addEventListener('click', () => {
            filterInput.value = '';
            filterInput.dispatchEvent(new Event('input'));
            filterInput.focus();
        });
    }
}

// ── Pencarian pengguna (AJAX real-time) ──
const searchInput   = document.getElementById('friendSearch');
const searchResults = document.getElementById('searchResults');
const searchLoading = document.getElementById('searchLoading');
const searchEmpty   = document.getElementById('searchEmpty');
const searchPlaceholder = document.getElementById('searchPlaceholder');
const clearBtn      = document.getElementById('clearSearch');
let searchTimer;

searchInput.addEventListener('input', function() {
    clearTimeout(searchTimer);
    const q = this.value.trim();

    // Reset UI
    searchResults.innerHTML = '';
    searchEmpty.style.display = 'none';
    searchLoading.style.display = 'none';

    if (q.length < 2) {
        searchPlaceholder.style.display = 'block';
        return;
    }

    searchPlaceholder.style.display = 'none';
    searchLoading.style.display = 'block';

    searchTimer = setTimeout(() => {
        fetch('friend_search.php?q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(users => {
                searchLoading.style.display = 'none';

                if (!users.length) {
                    document.getElementById('searchKeyword').textContent = q;
                    searchEmpty.style.display = 'block';
                    return;
                }

                searchResults.innerHTML = users.map(u => {
                    const color = getAvatarColor(u.username);
                    let avatarHtml = `<div class="user-avatar" style="background:${color};">${u.username.charAt(0).toUpperCase()}</div>`;
                    if (u.profile_photo && u.profile_photo !== 'default_avatar.svg') {
                        avatarHtml = `<img src="uploads/${u.profile_photo}" alt="Avatar" class="user-avatar" style="object-fit:cover; border:none; background:transparent;" onerror="this.outerHTML='<div class=\\'user-avatar\\' style=\\'background:${color};\\'>${u.username.charAt(0).toUpperCase()}</div>'">`;
                    }
                    
                    let btnHtml = '';

                    if (u.friendship_status === 'accepted') {
                        btnHtml = `<span class="status-badge accepted"><i class="fa-solid fa-check"></i> Teman</span>`;
                    } else if (u.friendship_status === 'pending' && u.my_role === 'sent') {
                        btnHtml = `<span class="status-badge pending"><i class="fa-solid fa-clock"></i> Menunggu</span>`;
                    } else if (u.friendship_status === 'pending' && u.my_role === 'received') {
                        btnHtml = `<button class="btn btn-primary btn-sm" onclick="friendAction('accept', ${u.id}, this)">
                            <i class="fa-solid fa-check"></i> Terima
                        </button>`;
                    } else {
                        btnHtml = `<button class="btn btn-primary btn-sm" onclick="friendAction('send_request', ${u.id}, this)">
                            <i class="fa-solid fa-user-plus"></i> Tambah
                        </button>`;
                    }

                    return `<li class="user-card" id="search-user-${u.id}">
                        <div class="user-card-info">
                            ${avatarHtml}
                            <div>
                                <div class="user-card-name">${u.username}</div>
                                <div class="user-card-sub">@${u.username.toLowerCase()}</div>
                            </div>
                        </div>
                        <div class="search-user-btn">${btnHtml}</div>
                    </li>`;
                }).join('');
            })
            .catch(() => {
                searchLoading.style.display = 'none';
                showToast('Gagal melakukan pencarian', 'error');
            });
    }, 350);
});

// Tombol clear search
if (clearBtn) {
    clearBtn.addEventListener('click', () => {
        searchInput.value = '';
        searchResults.innerHTML = '';
        searchEmpty.style.display = 'none';
        searchLoading.style.display = 'none';
        searchPlaceholder.style.display = 'block';
        searchInput.focus();
    });
}
</script>

<script src="assets/js/script.js?v=6"></script>
<script>window.modalFriends = <?= json_encode($friends) ?>;</script>
</body>
</html>
