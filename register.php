<?php
require_once 'config.php';

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}

$errors = [];
$success_msg = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = sanitize_input($_POST['username']);
    $email = sanitize_input($_POST['email']);
    $password = $_POST['password'];
    $confirm_password = $_POST['confirm_password'];
    
    // Form Validation
    if (empty($username)) {
        $errors[] = "Username tidak boleh kosong.";
    } elseif (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
        $errors[] = "Username harus 3-30 karakter alfanumerik (huruf, angka, underscore).";
    }

    if (empty($email)) {
        $errors[] = "Email tidak boleh kosong.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Format email tidak valid.";
    }

    if (empty($password)) {
        $errors[] = "Password tidak boleh kosong.";
    } elseif (strlen($password) < 6) {
        $errors[] = "Password minimal terdiri dari 6 karakter.";
    }

    if ($password !== $confirm_password) {
        $errors[] = "Konfirmasi password tidak cocok.";
    }

    // Process Profile Picture Upload
    $profile_photo = 'default_avatar.svg'; // Default value
    
    if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['profile_photo'];
        $allowed_types = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
        $max_size = 1 * 1024 * 1024; // 1MB
        
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "Terjadi kesalahan saat mengunggah foto profil.";
        } else {
            $file_type = mime_content_type($file['tmp_name']);
            if (!in_array($file_type, $allowed_types)) {
                $errors[] = "Tipe file tidak didukung. Hanya JPG, PNG, dan WEBP yang diperbolehkan.";
            }
            if ($file['size'] > $max_size) {
                $errors[] = "Ukuran file melebihi batas. Maksimal 1 MB.";
            }
            
            if (empty($errors)) {
                // Create uploads directory if not exists
                if (!is_dir('uploads')) {
                    mkdir('uploads', 0755, true);
                }
                
                $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
                $new_filename = md5(uniqid(rand(), true)) . '.' . $extension;
                $upload_path = 'uploads/' . $new_filename;
                
                if (move_uploaded_file($file['tmp_name'], $upload_path)) {
                    $profile_photo = $new_filename;
                } else {
                    $errors[] = "Gagal memindahkan file yang diunggah.";
                }
            }
        }
    }

    // Database check and Insert
    if (empty($errors)) {
        try {
            // Check if username or email already exists
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
            $stmt->execute([$username, $email]);
            if ($stmt->fetch()) {
                $errors[] = "Username atau Email sudah terdaftar.";
            } else {
                // Hash Password
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                
                // Insert User
                $insert_stmt = $pdo->prepare("INSERT INTO users (username, email, password, profile_photo) VALUES (?, ?, ?, ?)");
                $insert_stmt->execute([$username, $email, $hashed_password, $profile_photo]);
                
                // Log temporary registration success and redirect
                $_SESSION['reg_success'] = "Registrasi berhasil! Silakan login.";
                header("Location: login.php");
                exit;
            }
        } catch (PDOException $e) {
            $errors[] = "Terjadi kesalahan database: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daftar Akun | NextDo</title>
    <link rel="icon" href="assets/images/nexticon.png" type="image/png">
    <!-- CSS style link -->
    <link rel="stylesheet" href="assets/css/style.css?v=6">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="auth-wrapper">

    <div class="auth-card">
        <div class="auth-header">
            <div class="auth-logo" style="display:flex; align-items:center; justify-content:center; gap:0.5rem;">
                <img src="assets/images/nexticon.png" alt="NextDo Logo" style="width: 28px; height: 28px; object-fit: contain;"> NextDo
            </div>
            <h2 class="auth-title">Daftar Baru</h2>
            <p class="auth-subtitle">Buat akun untuk mengelola tugas harian Anda</p>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="deadline-notifications" style="margin-bottom: 1.5rem;">
                <?php foreach ($errors as $error): ?>
                    <div class="deadline-alert" style="background-color: var(--danger-light); color: var(--danger); border-color: rgba(239, 68, 68, 0.2);">
                        <span><i class="fa-solid fa-circle-exclamation"></i> <?= $error ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form action="register.php" method="POST" enctype="multipart/form-data">
            <div class="form-group">
                <label for="username" class="form-label">Username</label>
                <input type="text" id="username" name="username" class="form-control" placeholder="Masukkan username" value="<?= isset($_POST['username']) ? sanitize_input($_POST['username']) : '' ?>" required>
            </div>

            <div class="form-group">
                <label for="email" class="form-label">Email</label>
                <input type="email" id="email" name="email" class="form-control" placeholder="nama@email.com" value="<?= isset($_POST['email']) ? sanitize_input($_POST['email']) : '' ?>" required>
            </div>

            <div class="form-group">
                <label for="password" class="form-label">Password</label>
                <input type="password" id="password" name="password" class="form-control" placeholder="Minimal 6 karakter" required>
            </div>

            <div class="form-group">
                <label for="confirm_password" class="form-label">Konfirmasi Password</label>
                <input type="password" id="confirm_password" name="confirm_password" class="form-control" placeholder="Ulangi password" required>
            </div>

            <div class="form-group">
                <label class="form-label">Foto Profil (Opsional)</label>
                <div class="file-upload-wrapper">
                    <input type="file" id="profile_photo" name="profile_photo" class="file-upload-input" accept="image/*">
                    <div class="file-upload-btn">
                        <i class="fa-solid fa-cloud-arrow-up"></i>
                        <span>Pilih Foto Profil (Maks. 1 MB)</span>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem;">Daftar Akun</button>
        </form>

        <p class="text-muted" style="text-align: center; margin-top: 1.5rem; font-size: 0.875rem;">
            Sudah punya akun? <a href="login.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">Login di sini</a>
        </p>
    </div>

    <!-- Script file -->
    <script src="assets/js/script.js?v=4"></script>
    <script>
        document.getElementById('profile_photo').addEventListener('change', function(e) {
            const file = e.target.files[0];
            if (file && file.size > 1 * 1024 * 1024) {
                alert('Ukuran file melebihi batas. Maksimal 1 MB.');
                e.target.value = '';
            }
        });
    </script>
</body>
</html>
