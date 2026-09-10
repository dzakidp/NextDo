<?php
require_once 'config.php';

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}

$error_msg = "";
$success_msg = "";

// Check if registration success banner needs to be shown
if (isset($_SESSION['reg_success'])) {
    $success_msg = $_SESSION['reg_success'];
    unset($_SESSION['reg_success']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username_email = sanitize_input($_POST['username_email']);
    $password = $_POST['password'];
    
    if (empty($username_email) || empty($password)) {
        $error_msg = "Semua field harus diisi.";
    } else {
        try {
            // Find user by username or email
            $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR email = ?");
            $stmt->execute([$username_email, $username_email]);
            $user = $stmt->fetch();
            
            if ($user && password_verify($password, $user['password'])) {
                // Password matches, log user in
                
                // Prevent session fixation by regenerating session ID
                session_regenerate_id(true);
                
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['profile_photo'] = $user['profile_photo'];
                
                // Log Login Activity
                log_activity($user['id'], "Login berhasil", $pdo);
                
                header("Location: dashboard.php");
                exit;
            } else {
                $error_msg = "Username/Email atau Password salah.";
                // Optional: We can log a failed login event here if we have user id, or just keep it simple.
            }
        } catch (PDOException $e) {
            $error_msg = "Terjadi kesalahan database: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | NextDo</title>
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
            <h2 class="auth-title">Selamat Datang</h2>
            <p class="auth-subtitle">Masuk untuk mengakses aktivitas Anda</p>
        </div>

        <?php if (!empty($success_msg)): ?>
            <div class="deadline-notifications" style="margin-bottom: 1.5rem;">
                <div class="deadline-alert" style="background-color: var(--success-light); color: var(--success); border-color: rgba(16, 185, 129, 0.2);">
                    <span><i class="fa-solid fa-circle-check"></i> <?= $success_msg ?></span>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($error_msg)): ?>
            <div class="deadline-notifications" style="margin-bottom: 1.5rem;">
                <div class="deadline-alert" style="background-color: var(--danger-light); color: var(--danger); border-color: rgba(239, 68, 68, 0.2);">
                    <span><i class="fa-solid fa-circle-exclamation"></i> <?= $error_msg ?></span>
                </div>
            </div>
        <?php endif; ?>

        <form action="login.php" method="POST">
            <div class="form-group">
                <label for="username_email" class="form-label">Username atau Email</label>
                <input type="text" id="username_email" name="username_email" class="form-control" placeholder="Masukkan username/email" value="<?= isset($_POST['username_email']) ? sanitize_input($_POST['username_email']) : '' ?>" required autofocus>
            </div>

            <div class="form-group">
                <label for="password" class="form-label">Password</label>
                <input type="password" id="password" name="password" class="form-control" placeholder="Masukkan password" required>
            </div>

            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem;">Masuk</button>
        </form>

        <p class="text-muted" style="text-align: center; margin-top: 1.5rem; font-size: 0.875rem;">
            Belum punya akun? <a href="register.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">Daftar sekarang</a>
        </p>
    </div>

    <!-- Script file -->
    <script src="assets/js/script.js?v=4"></script>
</body>
</html>
