<?php
require_once 'config.php';
require_login();

$user_id = $_SESSION['user_id'];
$errors   = [];
$success  = [];

// ── Fetch data user ──────────────────────────────────────────
$stmt = $pdo->prepare("SELECT id, username, email, profile_photo FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();

if (!$user) { header("Location: logout.php"); exit; }

// Avatar
$avatar_src = 'uploads/' . $user['profile_photo'];
if ($user['profile_photo'] === 'default_avatar.svg' || !file_exists($avatar_src)) {
    $avatar_src = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

// Fetch daftar teman untuk sidebar modal
$friends_stmt = $pdo->prepare("
    SELECT u.id, u.username FROM friendships f
    JOIN users u ON u.id = CASE WHEN f.requester_id = :me THEN f.receiver_id ELSE f.requester_id END
    WHERE (f.requester_id = :me2 OR f.receiver_id = :me3) AND f.status = 'accepted'
    ORDER BY u.username ASC
");
$friends_stmt->execute([':me' => $user_id, ':me2' => $user_id, ':me3' => $user_id]);
$friends_list = $friends_stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Proses POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── 1. Update info dasar (username + email) ──
    if ($action === 'update_info') {
        $new_username = trim(sanitize_input($_POST['username'] ?? ''));
        $new_email    = trim(sanitize_input($_POST['email']    ?? ''));

        if (empty($new_username))             $errors[] = "Username tidak boleh kosong.";
        elseif (strlen($new_username) < 3)    $errors[] = "Username minimal 3 karakter.";
        elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $new_username))
                                              $errors[] = "Username hanya boleh huruf, angka, dan underscore.";

        if (empty($new_email))                $errors[] = "Email tidak boleh kosong.";
        elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL))
                                              $errors[] = "Format email tidak valid.";

        if (empty($errors)) {
            // Cek duplikat username/email (exclude diri sendiri)
            $chk = $pdo->prepare("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?");
            $chk->execute([$new_username, $new_email, $user_id]);
            if ($chk->fetch()) {
                $errors[] = "Username atau email sudah digunakan akun lain.";
            } else {
                $upd = $pdo->prepare("UPDATE users SET username = ?, email = ? WHERE id = ?");
                $upd->execute([$new_username, $new_email, $user_id]);
                log_activity($user_id, "Memperbarui informasi profil", $pdo);
                $success[] = "Informasi profil berhasil diperbarui.";
                // Refresh data
                $user['username'] = $new_username;
                $user['email']    = $new_email;
            }
        }
    }

    // ── 2. Ganti password ──
    elseif ($action === 'update_password') {
        $current_pw  = $_POST['current_password']  ?? '';
        $new_pw      = $_POST['new_password']       ?? '';
        $confirm_pw  = $_POST['confirm_password']   ?? '';

        if (empty($current_pw))               $errors[] = "Password saat ini wajib diisi.";
        if (empty($new_pw))                   $errors[] = "Password baru wajib diisi.";
        elseif (strlen($new_pw) < 6)          $errors[] = "Password baru minimal 6 karakter.";
        if ($new_pw !== $confirm_pw)           $errors[] = "Konfirmasi password tidak cocok.";

        if (empty($errors)) {
            // Verifikasi password lama
            $pw_stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
            $pw_stmt->execute([$user_id]);
            $pw_row = $pw_stmt->fetch();

            if (!password_verify($current_pw, $pw_row['password'])) {
                $errors[] = "Password saat ini tidak sesuai.";
            } else {
                $hashed = password_hash($new_pw, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hashed, $user_id]);
                log_activity($user_id, "Mengubah password", $pdo);
                $success[] = "Password berhasil diubah.";
            }
        }
    }

    // ── 3. Upload foto profil ──
    elseif ($action === 'update_photo') {
        if (!isset($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "Gagal mengupload foto. Silakan coba lagi.";
        } else {
            $file     = $_FILES['profile_photo'];
            $allowed  = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $max_size = 1 * 1024 * 1024; // 1 MB

            $finfo    = finfo_open(FILEINFO_MIME_TYPE);
            $mime     = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!in_array($mime, $allowed)) {
                $errors[] = "Format foto tidak didukung. Gunakan JPG, PNG, GIF, atau WebP.";
            } elseif ($file['size'] > $max_size) {
                $errors[] = "Ukuran foto maksimal 1 MB.";
            } else {
                $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
                $filename = 'avatar_' . $user_id . '_' . time() . '.' . strtolower($ext);
                $dest     = 'uploads/' . $filename;

                if (move_uploaded_file($file['tmp_name'], $dest)) {
                    // Hapus foto lama kalau bukan default
                    $old = $user['profile_photo'];
                    if ($old && $old !== 'default_avatar.svg' && file_exists('uploads/' . $old)) {
                        @unlink('uploads/' . $old);
                    }
                    $pdo->prepare("UPDATE users SET profile_photo = ? WHERE id = ?")->execute([$filename, $user_id]);
                    log_activity($user_id, "Memperbarui foto profil", $pdo);
                    $success[] = "Foto profil berhasil diperbarui.";
                    $user['profile_photo'] = $filename;
                    $avatar_src = $dest;
                } else {
                    $errors[] = "Gagal menyimpan foto. Periksa izin folder uploads/.";
                }
            }
        }
    }
    
    // ── 4. Hapus foto profil ──
    elseif ($action === 'delete_photo') {
        $old = $user['profile_photo'];
        if ($old && $old !== 'default_avatar.svg' && file_exists('uploads/' . $old)) {
            @unlink('uploads/' . $old);
        }
        $pdo->prepare("UPDATE users SET profile_photo = 'default_avatar.svg' WHERE id = ?")->execute([$user_id]);
        log_activity($user_id, "Menghapus foto profil", $pdo);
        $success[] = "Foto profil berhasil dihapus.";
        $user['profile_photo'] = 'default_avatar.svg';
        $avatar_src = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
    }
}

// Statistik ringkas
try {
    $stat_stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'Completed') AS completed,
            SUM(status = 'Pending')   AS pending
        FROM (
            SELECT t.id, t.status FROM tasks t WHERE t.user_id = ?
            UNION
            SELECT t.id, t.status FROM tasks t
            INNER JOIN task_members tm ON tm.task_id = t.id
            WHERE tm.user_id = ? AND t.user_id != ?
        ) AS my_tasks
    ");
    $stat_stmt->execute([$user_id, $user_id, $user_id]);
    $stats = $stat_stmt->fetch();
} catch (PDOException $e) {
    $stats = ['total' => 0, 'completed' => 0, 'pending' => 0];
}

// Hitung teman
try {
    $friend_count_stmt = $pdo->prepare("
        SELECT COUNT(*) FROM friendships
        WHERE (requester_id = ? OR receiver_id = ?) AND status = 'accepted'
    ");
    $friend_count_stmt->execute([$user_id, $user_id]);
    $friend_count = $friend_count_stmt->fetchColumn();
} catch (PDOException $e) {
    $friend_count = 0;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil | NextDo</title>
    <link rel="icon" href="assets/images/nexticon.png" type="image/png">
    <link rel="stylesheet" href="assets/css/style.css?v=12">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.css">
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
            <!-- User link — active karena kita di halaman profil -->
            <a href="profile.php" class="sidebar-user-link" style="background:var(--sidebar-bg-hover);">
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

    <!-- Main -->
    <main class="main-content">
        <header class="top-navbar">
            <div style="display:flex;align-items:center;gap:1rem;">
                <button class="menu-toggle-btn" id="menuToggleBtn"><i class="fa-solid fa-bars"></i></button>
                <h2>Profil Saya</h2>
            </div>
            <div class="navbar-actions">
            </div>
        </header>

        <!-- Alert messages -->
        <?php if (!empty($errors)): ?>
            <div class="deadline-notifications">
                <?php foreach ($errors as $err): ?>
                <div class="deadline-alert">
                    <span><i class="fa-solid fa-circle-exclamation"></i> <?= $err ?></span>
                    <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="this.parentElement.remove()"></i>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($success)): ?>
            <div class="deadline-notifications">
                <?php foreach ($success as $msg): ?>
                <div class="deadline-alert" style="background:var(--success-light);color:var(--success);border-color:rgba(16,185,129,.2);">
                    <span><i class="fa-solid fa-circle-check"></i> <?= $msg ?></span>
                    <i class="fa-solid fa-xmark" style="cursor:pointer;" onclick="this.parentElement.remove()"></i>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div style="display:grid;grid-template-columns:300px 1fr;gap:1.5rem;align-items:start;">

            <!-- Kolom Kiri: Avatar + Stats -->
            <div>
                <!-- Card Avatar -->
                <div class="section-card" style="text-align:center;">

                    <div style="position:relative; display:inline-block; margin-bottom:1rem;">
                        <form action="profile.php" method="POST" enctype="multipart/form-data" id="photoForm">
                            <input type="hidden" name="action" value="update_photo">
                            <div class="profile-avatar-wrap" style="display:inline-block;">
                                <img src="<?= $avatar_src ?>" alt="Avatar" id="avatarPreview">
                                <label for="photoInput" title="Ganti foto">
                                    <i class="fa-solid fa-camera"></i>
                                </label>
                                <input type="file" id="photoInput" name="profile_photo"
                                       accept="image/jpeg,image/png,image/gif,image/webp"
                                       onchange="previewAndSubmit(this)">
                            </div>
                        </form>
                        
                        <?php if ($user['profile_photo'] !== 'default_avatar.svg' && $user['profile_photo'] !== ''): ?>
                        <form action="profile.php" method="POST" style="position:absolute; bottom:5px; right:-15px;">
                            <input type="hidden" name="action" value="delete_photo">
                            <button type="submit" title="Hapus foto" onclick="return confirm('Yakin ingin menghapus foto profil?')" style="background:var(--danger);color:white;border:none;border-radius:50%;width:32px;height:32px;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:var(--shadow-sm);transition:all 0.2s;" onmouseover="this.style.transform='scale(1.1)';" onmouseout="this.style.transform='scale(1)';">
                                <i class="fa-solid fa-trash" style="font-size:0.8rem;"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>

                    <h3 style="font-size:1.1rem;font-weight:700;margin-bottom:.25rem;" translate="no">
                        <?= sanitize_input($user['username']) ?>
                    </h3>
                    <p style="font-size:.85rem;color:var(--text-secondary);margin-bottom:1.25rem;">
                        <?= sanitize_input($user['email']) ?>
                    </p>

                    <!-- Mini stats -->
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:.5rem;margin-top:.5rem;">
                        <div style="background:var(--bg-primary);border-radius:.75rem;padding:.75rem .5rem;border:1px solid var(--border-color);">
                            <div style="font-size:1.3rem;font-weight:700;color:var(--primary);"><?= $stats['total'] ?></div>
                            <div style="font-size:.7rem;color:var(--text-secondary);margin-top:.2rem;">Total</div>
                        </div>
                        <div style="background:var(--bg-primary);border-radius:.75rem;padding:.75rem .5rem;border:1px solid var(--border-color);">
                            <div style="font-size:1.3rem;font-weight:700;color:var(--success);"><?= $stats['completed'] ?></div>
                            <div style="font-size:.7rem;color:var(--text-secondary);margin-top:.2rem;">Selesai</div>
                        </div>
                        <div style="background:var(--bg-primary);border-radius:.75rem;padding:.75rem .5rem;border:1px solid var(--border-color);">
                            <div style="font-size:1.3rem;font-weight:700;color:var(--primary);"><?= $friend_count ?></div>
                            <div style="font-size:.7rem;color:var(--text-secondary);margin-top:.2rem;">Teman</div>
                        </div>
                    </div>

                    <div style="margin-top:1.25rem;padding-top:1rem;border-top:1px solid var(--border-color);">
                        <a href="dashboard.php" class="btn btn-secondary btn-sm" style="width:100%;justify-content:center;">
                            <i class="fa-solid fa-arrow-left"></i> Kembali ke Dashboard
                        </a>
                    </div>
                </div>
            </div>

            <!-- Kolom Kanan: Form Edit -->
            <div style="display:flex;flex-direction:column;gap:1.5rem;">

                <!-- Form: Info Dasar -->
                <div class="section-card">
                    <h3 class="section-title" style="margin-bottom:1.25rem;">
                        <i class="fa-solid fa-user"></i> Informasi Akun
                    </h3>

                    <form action="profile.php" method="POST">
                        <input type="hidden" name="action" value="update_info">

                        <div class="form-group">
                            <label class="form-label">Username</label>
                            <div class="input-icon-wrap">
                                <i class="fa-solid fa-at"></i>
                                <input type="text" name="username" class="form-control"
                                       value="<?= sanitize_input($user['username']) ?>"
                                       placeholder="Username" required>
                            </div>
                            <small style="font-size:.75rem;color:var(--text-secondary);margin-top:.3rem;display:block;">
                                Hanya huruf, angka, dan underscore. Minimal 3 karakter.
                            </small>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Email</label>
                            <div class="input-icon-wrap">
                                <i class="fa-solid fa-envelope"></i>
                                <input type="email" name="email" class="form-control"
                                       value="<?= sanitize_input($user['email']) ?>"
                                       placeholder="Email" required>
                            </div>
                        </div>

                        <div style="display:flex;justify-content:flex-end;">
                            <button type="submit" class="btn btn-primary">
                                <i class="fa-solid fa-floppy-disk"></i> Simpan Perubahan
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Form: Ganti Password -->
                <div class="section-card">
                    <h3 class="section-title" style="margin-bottom:1.25rem;">
                        <i class="fa-solid fa-lock"></i> Ganti Password
                    </h3>

                    <form action="profile.php" method="POST" id="passwordForm">
                        <input type="hidden" name="action" value="update_password">

                        <div class="form-group">
                            <label class="form-label">Password Saat Ini</label>
                            <div class="input-icon-wrap" style="position:relative;">
                                <i class="fa-solid fa-key" style="position:absolute;left:1rem;top:50%;transform:translateY(-50%);color:var(--text-secondary);pointer-events:none;z-index:1;"></i>
                                <input type="password" name="current_password" id="currentPw"
                                       class="form-control" style="padding-left:2.5rem;padding-right:3rem;"
                                       placeholder="Masukkan password saat ini">
                                <button type="button" onclick="togglePw('currentPw', this)"
                                        style="position:absolute;right:.6rem;top:50%;transform:translateY(-50%);background:none;border:none;outline:none;cursor:pointer;color:var(--text-secondary);width:28px;height:28px;display:flex;align-items:center;justify-content:center;border-radius:.375rem;padding:0;z-index:2;">
                                    <i class="fa-solid fa-eye"></i>
                                </button>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Password Baru</label>
                            <div style="position:relative;">
                                <i class="fa-solid fa-lock" style="position:absolute;left:1rem;top:50%;transform:translateY(-50%);color:var(--text-secondary);pointer-events:none;z-index:1;"></i>
                                <input type="password" name="new_password" id="newPw"
                                       class="form-control" style="padding-left:2.5rem;padding-right:3rem;"
                                       placeholder="Minimal 6 karakter"
                                       oninput="checkPwStrength(this.value)">
                                <button type="button" onclick="togglePw('newPw', this)"
                                        style="position:absolute;right:.6rem;top:50%;transform:translateY(-50%);background:none;border:none;outline:none;cursor:pointer;color:var(--text-secondary);width:28px;height:28px;display:flex;align-items:center;justify-content:center;border-radius:.375rem;padding:0;z-index:2;">
                                    <i class="fa-solid fa-eye"></i>
                                </button>
                            </div>
                            <div id="pwStrengthBar" style="height:4px;border-radius:2px;margin-top:.4rem;background:var(--border-color);overflow:hidden;">
                                <div id="pwStrengthFill" style="height:100%;width:0%;transition:width .3s,background .3s;border-radius:2px;"></div>
                            </div>
                            <small id="pwStrengthLabel" style="font-size:.72rem;color:var(--text-secondary);margin-top:.2rem;display:block;"></small>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Konfirmasi Password Baru</label>
                            <div style="position:relative;">
                                <i class="fa-solid fa-lock" style="position:absolute;left:1rem;top:50%;transform:translateY(-50%);color:var(--text-secondary);pointer-events:none;z-index:1;"></i>
                                <input type="password" name="confirm_password" id="confirmPw"
                                       class="form-control" style="padding-left:2.5rem;padding-right:3rem;"
                                       placeholder="Ulangi password baru"
                                       oninput="checkPwMatch()">
                                <button type="button" onclick="togglePw('confirmPw', this)"
                                        style="position:absolute;right:.6rem;top:50%;transform:translateY(-50%);background:none;border:none;outline:none;cursor:pointer;color:var(--text-secondary);width:28px;height:28px;display:flex;align-items:center;justify-content:center;border-radius:.375rem;padding:0;z-index:2;">
                                    <i class="fa-solid fa-eye"></i>
                                </button>
                            </div>
                            <small id="pwMatchLabel" style="font-size:.72rem;margin-top:.2rem;display:block;"></small>
                        </div>

                        <div style="display:flex;justify-content:flex-end;">
                            <button type="submit" class="btn btn-primary">
                                <i class="fa-solid fa-shield-halved"></i> Ubah Password
                            </button>
                        </div>
                    </form>
                </div>

            </div><!-- /.kolom kanan -->
        </div><!-- /.grid -->
    </main>
</div>

<!-- Modal Tambah Tugas (konsisten dengan halaman lain) -->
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
                        <label class="form-label">Judul Tugas</label>
                        <input type="text" name="title" class="form-control" placeholder="Contoh: Belajar Pemrograman Web" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Deskripsi (Opsional)</label>
                        <textarea name="description" class="form-control" rows="3" placeholder="Tambahkan deskripsi..."></textarea>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
                        <div class="form-group">
                            <label class="form-label">Prioritas</label>
                            <select name="priority" class="form-control">
                                <option value="Low">Low</option>
                                <option value="Medium" selected>Medium</option>
                                <option value="High">High</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Kategori</label>
                            <select name="category" class="form-control">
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
                            <label class="form-label">Deadline</label>
                            <input type="datetime-local" name="deadline" class="form-control">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Pengingat</label>
                            <select name="reminder_minutes" class="form-control">
                                <option value="0" selected>Tanpa Pengingat</option>
                                <option value="15">15 Menit sebelum</option>
                                <option value="30">30 Menit sebelum</option>
                                <option value="60">1 Jam sebelum</option>
                                <option value="1440">1 Hari sebelum</option>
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

<!-- Modal Cropper Profil -->
<div class="modal" id="cropModal" style="z-index: 10000;">
    <div class="modal-content" style="max-width:500px;">
        <div class="modal-header">
            <h3>Sesuaikan Foto Profil</h3>
            <button type="button" class="modal-close-btn" onclick="closeCropModal()"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="modal-body" style="padding: 0; background: var(--bg-secondary); display: flex; justify-content: center; align-items: center;">
            <div style="max-height:400px; width:100%; display:flex; justify-content:center; align-items:center;">
                <img id="cropImage" src="" style="max-width:100%; max-height:400px; display:block; margin: 0 auto;">
            </div>
        </div>
        <div class="modal-footer" style="gap:10px;">
            <button type="button" class="btn btn-secondary" onclick="closeCropModal()">Batal</button>
            <button type="button" class="btn btn-primary" id="btnCropUpload" onclick="cropAndUpload()">
                <i class="fa-solid fa-crop"></i> Simpan Potongan
            </button>
        </div>
    </div>
</div>

<script>
// ── Variabel global cropper ──
let cropper;

// ── Preview foto dan buka modal crop ──
function previewAndSubmit(input) {
    if (!input.files || !input.files[0]) return;
    const file   = input.files[0];
    const maxMB  = 2 * 1024 * 1024;
    if (file.size > maxMB) {
        alert('Ukuran foto maksimal 2 MB.');
        input.value = '';
        return;
    }
    const reader = new FileReader();
    reader.onload = e => {
        const cropImg = document.getElementById('cropImage');
        cropImg.src = e.target.result;
        openModal('cropModal');
        
        if (cropper) cropper.destroy();
        
        cropper = new Cropper(cropImg, {
            aspectRatio: 1,
            viewMode: 1,
            autoCropArea: 1,
            background: false
        });
    };
    reader.readAsDataURL(file);
}

function closeCropModal() {
    closeModal('cropModal');
    document.getElementById('photoInput').value = '';
    if (cropper) {
        cropper.destroy();
        cropper = null;
    }
}

function cropAndUpload() {
    if (!cropper) return;
    const btn = document.getElementById('btnCropUpload');
    const originalText = btn.innerHTML;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Menyimpan...';
    btn.disabled = true;

    cropper.getCroppedCanvas({
        width: 400,
        height: 400,
        imageSmoothingEnabled: true,
        imageSmoothingQuality: 'high',
    }).toBlob((blob) => {
        const formData = new FormData();
        formData.append('profile_photo', blob, 'avatar.jpg');
        formData.append('action', 'update_photo');

        fetch('profile.php', {
            method: 'POST',
            body: formData
        })
        .then(res => res.text())
        .then(() => {
            window.location.href = 'profile.php';
        })
        .catch(err => {
            alert('Gagal mengupload foto.');
            btn.innerHTML = originalText;
            btn.disabled = false;
        });
    }, 'image/jpeg', 0.9);
}

// ── Toggle show/hide password ──
function togglePw(inputId, btn) {
    const input = document.getElementById(inputId);
    const icon  = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'fa-solid fa-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'fa-solid fa-eye';
    }
    btn.blur(); // hilangkan focus agar tidak ada outline
}

// ── Password strength indicator ──
function checkPwStrength(pw) {
    const fill  = document.getElementById('pwStrengthFill');
    const label = document.getElementById('pwStrengthLabel');
    if (!pw) { fill.style.width = '0%'; label.textContent = ''; return; }

    let score = 0;
    if (pw.length >= 6)                          score++;
    if (pw.length >= 10)                         score++;
    if (/[A-Z]/.test(pw) && /[a-z]/.test(pw))   score++;
    if (/[0-9]/.test(pw))                        score++;
    if (/[^A-Za-z0-9]/.test(pw))                score++;

    const levels = [
        { pct: '20%', color: '#ef4444', text: 'Sangat lemah' },
        { pct: '40%', color: '#f59e0b', text: 'Lemah' },
        { pct: '60%', color: '#f59e0b', text: 'Cukup' },
        { pct: '80%', color: '#10b981', text: 'Kuat' },
        { pct: '100%',color: '#10b981', text: 'Sangat kuat' },
    ];
    const lvl = levels[Math.min(score - 1, 4)] || levels[0];
    fill.style.width      = lvl.pct;
    fill.style.background = lvl.color;
    label.textContent     = lvl.text;
    label.style.color     = lvl.color;
}

// ── Cek kecocokan password ──
function checkPwMatch() {
    const pw1   = document.getElementById('newPw').value;
    const pw2   = document.getElementById('confirmPw').value;
    const label = document.getElementById('pwMatchLabel');
    if (!pw2) { label.textContent = ''; return; }
    if (pw1 === pw2) {
        label.textContent = '✓ Password cocok';
        label.style.color = 'var(--success)';
    } else {
        label.textContent = '✗ Password tidak cocok';
        label.style.color = 'var(--danger)';
    }
}

// ── Modal helpers ──
function openModal(id)  { const m = document.getElementById(id); if (m) { m.style.display = 'flex'; document.body.style.overflow = 'hidden'; } }
function closeModal(id) { const m = document.getElementById(id); if (m) { m.style.display = 'none';  document.body.style.overflow = ''; } }
window.addEventListener('click', e => {
    document.querySelectorAll('.modal').forEach(m => { if (e.target === m) { m.style.display = 'none'; document.body.style.overflow = ''; } });
});
</script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>
<script src="assets/js/script.js?v=6"></script>
<script>window.modalFriends = <?= json_encode($friends_list ?? []) ?>;</script>

<style>
/* Responsive profile grid */
@media (max-width: 768px) {
    .main-content > div[style*="grid-template-columns:300px"] {
        grid-template-columns: 1fr !important;
    }
}
</style>
</body>
</html>
