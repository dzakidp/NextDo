-- ============================================================
--  MIGRATION FILE: nextdo — VERSI INFINITYFREE
--  Kompatibel dengan MySQL 5.6 / 5.7 / MariaDB 10.x
--
--  CARA PAKAI:
--  1. Masuk ke phpMyAdmin InfinityFree
--  2. Pilih database kamu
--  3. Klik tab "SQL"
--  4. Paste isi file ini, lalu klik "Go"
--
--  JIKA ADA ERROR "Duplicate column":
--  -> Berarti kolom sudah ada, bisa diabaikan / hapus baris ALTER itu
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================
-- [LANGKAH 1] Buat semua tabel dari awal (jika belum ada)
-- ============================================================

-- Tabel: users
CREATE TABLE IF NOT EXISTS `users` (
    `id`            INT AUTO_INCREMENT PRIMARY KEY,
    `username`      VARCHAR(50)  NOT NULL UNIQUE,
    `email`         VARCHAR(100) NOT NULL UNIQUE,
    `password`      VARCHAR(255) NOT NULL,
    `profile_photo` VARCHAR(255) DEFAULT 'default_avatar.svg',
    `created_at`    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Tabel: tasks (versi lengkap dengan scope & owner_id)
CREATE TABLE IF NOT EXISTS `tasks` (
    `id`               INT AUTO_INCREMENT PRIMARY KEY,
    `user_id`          INT NOT NULL,
    `owner_id`         INT DEFAULT NULL,
    `title`            VARCHAR(255) NOT NULL,
    `description`      TEXT NULL,
    `priority`         ENUM('Low', 'Medium', 'High') DEFAULT 'Medium',
    `category`         VARCHAR(50) DEFAULT 'General',
    `deadline`         DATETIME NULL,
    `status`           ENUM('Pending', 'Completed') DEFAULT 'Pending',
    `reminder_minutes` INT DEFAULT 0,
    `created_at`       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at`     TIMESTAMP NULL DEFAULT NULL,
    `scope`            ENUM('personal', 'group') NOT NULL DEFAULT 'personal',
    CONSTRAINT `fk_tasks_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Tabel: activity_log (dengan actor_id)
CREATE TABLE IF NOT EXISTS `activity_log` (
    `id`         INT AUTO_INCREMENT PRIMARY KEY,
    `user_id`    INT NOT NULL,
    `actor_id`   INT DEFAULT NULL,
    `action`     VARCHAR(255) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_activity_log_user`  FOREIGN KEY (`user_id`)  REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_activity_log_actor` FOREIGN KEY (`actor_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Tabel: friendships
CREATE TABLE IF NOT EXISTS `friendships` (
    `id`           INT NOT NULL AUTO_INCREMENT,
    `requester_id` INT NOT NULL,
    `receiver_id`  INT NOT NULL,
    `status`       ENUM('pending', 'accepted', 'rejected') NOT NULL DEFAULT 'pending',
    `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_friendship`  (`requester_id`, `receiver_id`),
    KEY `idx_receiver`          (`receiver_id`),
    KEY `idx_status`            (`status`),
    CONSTRAINT `fk_friendship_requester` FOREIGN KEY (`requester_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_friendship_receiver`  FOREIGN KEY (`receiver_id`)  REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- Tabel: task_members
CREATE TABLE IF NOT EXISTS `task_members` (
    `id`        INT NOT NULL AUTO_INCREMENT,
    `task_id`   INT NOT NULL,
    `user_id`   INT NOT NULL,
    `joined_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_task_member` (`task_id`, `user_id`),
    KEY `idx_task_id` (`task_id`),
    KEY `idx_user_id` (`user_id`),
    CONSTRAINT `fk_task_members_task` FOREIGN KEY (`task_id`) REFERENCES `tasks`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_task_members_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
--  SELESAI
-- ============================================================
