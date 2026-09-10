<?php
// pesan.php — Halaman Direct Message
require_once 'config.php';
require_login();

$me = (int)$_SESSION['user_id'];

// Ambil data user login
$u_stmt = $pdo->prepare("SELECT username, email, profile_photo FROM users WHERE id = ?");
$u_stmt->execute([$me]);
$user = $u_stmt->fetch();

$me_avatar = 'uploads/' . $user['profile_photo'];
if ($user['profile_photo'] === 'default_avatar.svg' || !file_exists($me_avatar)) {
    $me_avatar = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100' fill='%238f5fe8'><circle cx='50' cy='35' r='20'/><path d='M50,60 C30,60 15,75 15,90 L85,90 C85,75 70,60 50,60 Z'/></svg>";
}

// Friend ID awal dari URL (kalau ada)
$init_friend = (int)($_GET['friend'] ?? 0);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pesan | NextDo</title>
    <meta name="description" content="Kirim pesan langsung ke teman-teman kamu di NextDo">
    <link rel="icon" href="assets/images/nexticon.png" type="image/png">
    <link rel="stylesheet" href="assets/css/style.css?v=12">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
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

        /* ═══════════════════════════════════════════════
           LAYOUT PESAN
        ═══════════════════════════════════════════════ */
        .pesan-container {
            display: grid;
            grid-template-columns: 320px 1fr;
            flex: 1;
            min-height: 0;
            gap: 0;
            overflow: hidden;
            border-radius: 1rem;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
        }

        /* ── Panel Kiri: Daftar Teman ── */
        .conv-panel {
            border-right: 1px solid var(--border-color);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .conv-panel-header {
            padding: 1rem 1rem .75rem;
            border-bottom: 1px solid var(--border-color);
            background: var(--bg-secondary);
        }
        .conv-panel-header h3 {
            font-size: .95rem;
            font-weight: 700;
            margin: 0 0 .6rem;
            color: var(--text-primary);
        }
        .conv-search-box {
            position: relative;
        }
        .conv-search-box i {
            position: absolute;
            left: .75rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-secondary);
            font-size: .8rem;
            pointer-events: none;
        }
        .conv-search-box input {
            width: 100%;
            padding: .5rem .75rem .5rem 2rem;
            border-radius: .75rem;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: .82rem;
            box-sizing: border-box;
            transition: border-color .2s;
        }
        .conv-search-box input:focus {
            outline: none;
            border-color: var(--primary);
        }

        .conv-list {
            flex: 1;
            overflow-y: auto;
            padding: .4rem 0;
        }
        .conv-list::-webkit-scrollbar { width: 4px; }
        .conv-list::-webkit-scrollbar-thumb { background: var(--border-color); border-radius: 4px; }

        .conv-item {
            display: flex;
            align-items: center;
            gap: .75rem;
            padding: .75rem 1rem;
            cursor: pointer;
            transition: background .15s;
            position: relative;
            border-left: 3px solid transparent;
        }
        .conv-item:hover { background: var(--bg-secondary); }
        .conv-item.active {
            background: rgba(143, 95, 232, .1);
            border-left-color: var(--primary);
        }
        .conv-item-avatar {
            position: relative;
            flex-shrink: 0;
        }
        .conv-item-avatar img,
        .conv-item-avatar .avatar-init {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            object-fit: cover;
        }
        .conv-item-avatar .avatar-init {
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 1rem;
            color: #fff;
        }
        .conv-item-body {
            flex: 1;
            min-width: 0;
        }
        .conv-item-name {
            font-size: .87rem;
            font-weight: 600;
            color: var(--text-primary);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .conv-item-preview {
            font-size: .76rem;
            color: var(--text-secondary);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-top: .1rem;
        }
        .conv-item-meta {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: .25rem;
            flex-shrink: 0;
        }
        .conv-item-time {
            font-size: .7rem;
            color: var(--text-secondary);
        }
        .conv-unread-badge {
            background: var(--primary);
            color: #fff;
            font-size: .65rem;
            font-weight: 700;
            border-radius: 999px;
            padding: .1rem .4rem;
            min-width: 18px;
            text-align: center;
            animation: popIn .2s ease;
        }
        @keyframes popIn {
            from { transform: scale(0); }
            to   { transform: scale(1); }
        }
        .conv-empty {
            text-align: center;
            padding: 2.5rem 1rem;
            color: var(--text-secondary);
        }
        .conv-empty i {
            font-size: 2.5rem;
            margin-bottom: .75rem;
            display: block;
            color: var(--border-color);
        }
        .conv-empty p { font-size: .85rem; margin: 0; }

        /* ── Panel Kanan: Chat Area ── */
        .chat-panel {
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /* Empty State */
        .chat-empty-state {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 1rem;
            color: var(--text-secondary);
            padding: 2rem;
        }
        .chat-empty-icon {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            background: var(--bg-secondary);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            color: var(--border-color);
        }
        .chat-empty-state h3 {
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--text-primary);
            margin: 0;
        }
        .chat-empty-state p {
            font-size: .85rem;
            margin: 0;
            text-align: center;
        }

        /* Chat Header */
        .chat-header {
            display: flex;
            align-items: center;
            padding: .85rem 1.1rem;
            border-bottom: 1px solid var(--border-color);
            background: var(--bg-secondary);
            gap: .75rem;
        }
        .chat-header-avatar img,
        .chat-header-avatar .avatar-init {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            object-fit: cover;
        }
        .chat-header-avatar .avatar-init {
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: .95rem;
            color: #fff;
        }
        .chat-header-info {
            flex: 1;
        }
        .chat-header-name {
            font-weight: 700;
            font-size: .95rem;
            color: var(--text-primary);
        }
        .chat-header-sub {
            font-size: .72rem;
            color: var(--text-secondary);
        }
        .chat-header-actions {
            display: flex;
            gap: .35rem;
        }
        .chat-action-btn {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            border: none;
            background: transparent;
            color: var(--text-secondary);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: .9rem;
            transition: background .15s, color .15s;
            position: relative;
        }
        .chat-action-btn:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
        }

        /* Search Bar in Chat — inline di header */
        .chat-search-inline {
            display: none;
            flex: 1;
            align-items: center;
            gap: .5rem;
        }
        .chat-search-inline.visible { display: flex; }
        .chat-search-inline input {
            flex: 1;
            padding: .4rem .85rem;
            border-radius: .75rem;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: .83rem;
            min-width: 0;
        }
        .chat-search-inline input:focus { outline: none; border-color: var(--primary); }
        .chat-search-inline .search-count {
            font-size: .72rem;
            color: var(--text-secondary);
            white-space: nowrap;
            flex-shrink: 0;
        }
        .chat-search-inline .search-nav {
            display: flex;
            gap: .2rem;
            flex-shrink: 0;
        }
        .chat-search-inline .search-nav button {
            width: 26px; height: 26px;
            border-radius: .4rem;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-secondary);
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            font-size: .7rem;
            transition: all .15s;
        }
        .chat-search-inline .search-nav button:hover { background: var(--primary); color: #fff; border-color: var(--primary); }

        /* Select Mode Bar */
        .select-mode-bar {
            padding: .6rem 1rem;
            border-bottom: 1px solid var(--border-color);
            background: rgba(143, 95, 232, .08);
            display: none;
            align-items: center;
            justify-content: space-between;
        }
        .select-mode-bar.visible { display: flex; }
        .select-mode-bar .sel-info {
            font-size: .85rem;
            font-weight: 600;
            color: var(--primary);
        }
        .select-mode-bar .sel-actions { display: flex; gap: .5rem; }
        .sel-del-btn {
            padding: .35rem .9rem;
            border-radius: .6rem;
            border: none;
            background: var(--danger-light, rgba(239,68,68,.1));
            color: var(--danger, #ef4444);
            cursor: pointer;
            font-size: .8rem;
            font-weight: 600;
            transition: background .15s;
        }
        .sel-del-btn:hover { background: var(--danger, #ef4444); color: #fff; }
        .sel-cancel-btn {
            padding: .35rem .9rem;
            border-radius: .6rem;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-secondary);
            cursor: pointer;
            font-size: .8rem;
            font-weight: 600;
            transition: all .15s;
        }
        .sel-cancel-btn:hover { border-color: var(--text-secondary); color: var(--text-primary); }

        /* Messages Area */
        .messages-area {
            flex: 1;
            overflow-y: auto;
            padding: 1rem 1.1rem;
            display: flex;
            flex-direction: column;
            gap: .35rem;
        }
        .messages-area::-webkit-scrollbar { width: 4px; }
        .messages-area::-webkit-scrollbar-thumb { background: var(--border-color); border-radius: 4px; }

        /* Date divider */
        .msg-date-divider {
            display: flex;
            align-items: center;
            gap: .75rem;
            margin: .75rem 0;
            color: var(--text-secondary);
            font-size: .72rem;
        }
        .msg-date-divider::before,
        .msg-date-divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: var(--border-color);
        }

        /* Message bubble */
        .msg-row {
            display: flex;
            align-items: flex-end;
            gap: .5rem;
            animation: msgSlideIn .2s ease;
        }
        @keyframes msgSlideIn {
            from { opacity: 0; transform: translateY(6px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .msg-row.me {
            flex-direction: row-reverse;
        }
        .msg-row.selecting {
            cursor: pointer;
        }
        .msg-select-check {
            display: none;
            width: 18px;
            height: 18px;
            border-radius: 50%;
            border: 2px solid var(--border-color);
            flex-shrink: 0;
            align-items: center;
            justify-content: center;
            font-size: .65rem;
            color: #fff;
            background: transparent;
            transition: all .15s;
        }
        .msg-row.selecting .msg-select-check { display: flex; }
        .msg-row.selected .msg-select-check {
            background: var(--primary);
            border-color: var(--primary);
        }

        .msg-bubble {
            max-width: 62%;
            padding: .5rem .8rem;
            border-radius: 1rem;
            font-size: .87rem;
            line-height: 1.5;
            word-break: break-word;
        }
        .msg-row:not(.me) .msg-bubble {
            background: var(--bg-secondary);
            color: var(--text-primary);
            border-bottom-left-radius: .25rem;
        }
        .msg-row.me .msg-bubble {
            background: var(--primary);
            color: #fff;
            border-bottom-right-radius: .25rem;
        }
        .msg-bubble.highlighted {
            outline: 2px solid var(--warning);
            outline-offset: 1px;
        }
        /* Timestamp di luar bubble */
        .msg-time-outer {
            font-size: .67rem;
            color: var(--text-secondary);
            align-self: flex-end;
            white-space: nowrap;
            flex-shrink: 0;
            margin-bottom: 3px;
            padding: 0 2px;
        }

        /* Image attachment */
        .msg-img-attach {
            max-width: 220px;
            border-radius: .75rem;
            overflow: hidden;
            cursor: pointer;
        }
        .msg-img-attach img {
            width: 100%;
            display: block;
            object-fit: cover;
        }

        /* Document attachment */
        .msg-doc-attach {
            display: flex;
            align-items: center;
            gap: .6rem;
            background: rgba(0,0,0,.12);
            border-radius: .6rem;
            padding: .6rem .8rem;
            text-decoration: none;
            color: inherit;
            transition: background .15s;
            max-width: 240px;
        }
        .msg-row.me .msg-doc-attach { background: rgba(0,0,0,.18); }
        .msg-row:not(.me) .msg-doc-attach { background: var(--bg-primary); border: 1px solid var(--border-color); color: var(--text-primary); }
        .msg-doc-attach:hover { background: rgba(0,0,0,.22); }
        .msg-doc-icon {
            width: 32px; height: 32px;
            border-radius: .4rem;
            background: rgba(255,255,255,.2);
            display: flex; align-items: center; justify-content: center;
            font-size: .9rem;
            flex-shrink: 0;
        }
        .msg-row:not(.me) .msg-doc-icon { background: rgba(143, 95, 232, .1); color: var(--primary); }
        .msg-doc-name {
            font-size: .78rem;
            font-weight: 600;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            flex: 1;
        }

        /* Audio attachment */
        .msg-audio-attach {
            display: flex;
            align-items: center;
            gap: .6rem;
            padding: .5rem .8rem;
            background: rgba(0,0,0,.12);
            border-radius: .6rem;
            max-width: 240px;
        }
        .msg-row:not(.me) .msg-audio-attach { background: var(--bg-primary); border: 1px solid var(--border-color); color: var(--text-primary); }
        .msg-audio-attach audio { flex: 1; height: 28px; }

        /* Input Area */
        .chat-input-area {
            padding: .75rem 1rem;
            border-top: 1px solid var(--border-color);
            background: var(--bg-secondary);
            display: flex;
            align-items: center;
            gap: .6rem;
        }
        .attach-btn-wrap {
            position: relative;
        }
        .attach-btn {
            width: 38px; height: 38px;
            border-radius: 50%;
            border: none;
            background: var(--bg-primary);
            color: var(--text-secondary);
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.1rem;
            transition: all .2s;
            flex-shrink: 0;
        }
        .attach-btn:hover { background: var(--primary); color: #fff; transform: rotate(45deg); }

        /* Attachment popup */
        .attach-popup {
            position: absolute;
            bottom: calc(100% + .5rem);
            left: 0;
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            border-radius: 1rem;
            padding: .4rem;
            box-shadow: 0 8px 24px rgba(0,0,0,.15);
            display: none;
            flex-direction: column;
            gap: .2rem;
            z-index: 100;
            min-width: 160px;
            transform-origin: bottom left;
            animation: popupIn .2s cubic-bezier(.34,1.56,.64,1);
        }
        .attach-popup.visible { display: flex; }
        @keyframes popupIn {
            from { opacity: 0; transform: scale(.85); }
            to   { opacity: 1; transform: scale(1); }
        }
        .attach-popup-item {
            display: flex;
            align-items: center;
            gap: .6rem;
            padding: .55rem .75rem;
            border-radius: .7rem;
            cursor: pointer;
            transition: background .15s;
            font-size: .85rem;
            font-weight: 500;
            color: var(--text-primary);
            border: none;
            background: transparent;
            text-align: left;
            width: 100%;
        }
        .attach-popup-item:hover { background: var(--bg-secondary); }
        .attach-popup-item .item-icon {
            width: 32px; height: 32px;
            border-radius: .55rem;
            display: flex; align-items: center; justify-content: center;
            font-size: .9rem;
            flex-shrink: 0;
        }

        .msg-input-wrap {
            flex: 1;
            position: relative;
        }
        #msgInput {
            width: 100%;
            padding: .6rem 1rem;
            border-radius: 1.2rem;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: .87rem;
            resize: none;
            max-height: 120px;
            overflow-y: auto;
            box-sizing: border-box;
            transition: border-color .2s;
            font-family: inherit;
            line-height: 1.5;
        }
        #msgInput:focus { outline: none; border-color: var(--primary); }
        #msgInput::placeholder { color: var(--text-secondary); }

        .send-btn {
            width: 38px; height: 38px;
            border-radius: 50%;
            border: none;
            background: var(--primary);
            color: #fff;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            font-size: .95rem;
            transition: all .2s;
            flex-shrink: 0;
        }
        .send-btn:hover { background: #7c4fd4; transform: scale(1.08); }
        .send-btn:active { transform: scale(.95); }
        .send-btn:disabled { opacity: .5; cursor: not-allowed; transform: none; }

        /* Dots menu popup */
        .dots-popup {
            position: absolute;
            top: calc(100% + .35rem);
            right: 0;
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            border-radius: 1rem;
            padding: .4rem;
            box-shadow: 0 8px 24px rgba(0,0,0,.15);
            display: none;
            flex-direction: column;
            gap: .2rem;
            z-index: 100;
            min-width: 185px;
            transform-origin: top right;
            animation: popupIn .2s cubic-bezier(.34,1.56,.64,1);
        }
        .dots-popup.visible { display: flex; }
        .dots-popup-item {
            display: flex;
            align-items: center;
            gap: .6rem;
            padding: .55rem .75rem;
            border-radius: .7rem;
            cursor: pointer;
            transition: background .15s;
            font-size: .84rem;
            font-weight: 500;
            color: var(--text-primary);
            border: none;
            background: transparent;
            text-align: left;
            width: 100%;
        }
        .dots-popup-item:hover { background: var(--bg-secondary); }
        .dots-popup-item.danger { color: var(--danger, #ef4444); }
        .dots-popup-item.danger:hover { background: rgba(239,68,68,.08); }
        .dots-popup-item .item-icon {
            width: 28px; height: 28px;
            border-radius: .45rem;
            display: flex; align-items: center; justify-content: center;
            font-size: .8rem;
            flex-shrink: 0;
            background: var(--bg-secondary);
        }
        .dots-popup-item.danger .item-icon { background: rgba(239,68,68,.1); }

        /* Hidden file inputs */
        #photoInput, #docInput, #audioInput { display: none; }

        /* Image lightbox */
        .lightbox {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.85);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            animation: fadeIn .2s ease;
        }
        .lightbox.visible { display: flex; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        .lightbox img {
            max-width: 90vw;
            max-height: 88vh;
            object-fit: contain;
            border-radius: 1rem;
            box-shadow: 0 20px 60px rgba(0,0,0,.5);
        }
        .lightbox-close {
            position: fixed;
            top: 1.25rem; right: 1.25rem;
            width: 40px; height: 40px;
            border-radius: 50%;
            background: rgba(255,255,255,.15);
            border: none;
            color: #fff;
            font-size: 1.2rem;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: background .15s;
        }
        .lightbox-close:hover { background: rgba(255,255,255,.25); }

        /* Upload progress */
        .upload-progress-bar {
            height: 3px;
            background: var(--primary);
            border-radius: 3px;
            position: absolute;
            bottom: 0; left: 0;
            transition: width .3s;
            display: none;
        }

        /* Confirm clear modal */
        .confirm-modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.5);
            z-index: 9998;
            align-items: center;
            justify-content: center;
        }
        .confirm-modal.visible { display: flex; }
        .confirm-modal-box {
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            border-radius: 1.25rem;
            padding: 1.75rem;
            max-width: 360px;
            width: 90%;
            animation: popupIn .25s ease;
        }
        .confirm-modal-box h3 { margin: 0 0 .5rem; font-size: 1.05rem; }
        .confirm-modal-box p { margin: 0 0 1.25rem; font-size: .87rem; color: var(--text-secondary); }
        .confirm-modal-actions { display: flex; gap: .6rem; justify-content: flex-end; }

        /* Responsive */
        /* ─── Mobile WhatsApp-style Layout ─────────────────── */
        @media (max-width: 768px) {
            .pesan-container {
                grid-template-columns: 1fr;
                position: relative;
            }
            /* Tampilkan daftar kontak secara default di mobile */
            .conv-panel {
                display: flex !important;
                position: absolute;
                inset: 0;
                z-index: 10;
                transition: transform 0.3s cubic-bezier(.4,0,.2,1), opacity 0.3s ease;
                transform: translateX(0);
                opacity: 1;
            }
            /* Sembunyikan chat-panel saat conv-panel aktif */
            .chat-panel {
                position: absolute;
                inset: 0;
                z-index: 5;
                transform: translateX(100%);
                transition: transform 0.3s cubic-bezier(.4,0,.2,1);
                opacity: 0;
                pointer-events: none;
            }
            /* Saat chat aktif: geser conv-panel ke kiri, tampilkan chat-panel */
            .pesan-container.mobile-chat-open .conv-panel {
                transform: translateX(-100%);
                opacity: 0;
                pointer-events: none;
            }
            .pesan-container.mobile-chat-open .chat-panel {
                transform: translateX(0);
                opacity: 1;
                pointer-events: all;
            }
            /* Tampilkan tombol back hanya di mobile */
            .mobile-back-btn {
                display: flex !important;
            }
        }
        /* Sembunyikan tombol back di desktop */
        .mobile-back-btn {
            display: none;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            border-radius: 50%;
            border: none;
            background: transparent;
            color: var(--text-primary);
            font-size: 1.1rem;
            cursor: pointer;
            flex-shrink: 0;
            transition: background 0.15s;
        }
        .mobile-back-btn:hover { background: var(--bg-primary); }

        /* Loading dots */
        .typing-dots {
            display: inline-flex;
            gap: 3px;
            padding: .4rem .6rem;
        }
        .typing-dots span {
            width: 6px; height: 6px;
            border-radius: 50%;
            background: var(--text-secondary);
            animation: typingBounce 1.2s infinite ease;
        }
        .typing-dots span:nth-child(2) { animation-delay: .2s; }
        .typing-dots span:nth-child(3) { animation-delay: .4s; }
        @keyframes typingBounce {
            0%, 60%, 100% { transform: translateY(0); }
            30% { transform: translateY(-5px); }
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
            <li class="sidebar-item">
                <a href="friends.php"><i class="fa-solid fa-user-group"></i><span>Teman</span></a>
            </li>
            <li class="sidebar-item active">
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
                <span translate="no"><?= sanitize_input($user['username']) ?></span>
            </a>
            <li class="sidebar-item" style="list-style:none;">
                <a href="logout.php" style="color:var(--danger);"><i class="fa-solid fa-right-from-bracket"></i><span>Keluar</span></a>
            </li>
        </div>
    </aside>

    <!-- Main -->
    <main class="main-content" style="height: 100vh; min-height: unset; overflow: hidden; display: flex; flex-direction: column; box-sizing: border-box;">
        <header class="top-navbar" style="flex-shrink: 0;">
            <div style="display:flex;align-items:center;gap:1rem;">
                <button class="menu-toggle-btn" id="menuToggleBtn"><i class="fa-solid fa-bars"></i></button>
                <h2>Pesan</h2>
            </div>
            <div class="navbar-actions">
                <a href="profile.php" class="navbar-user" title="Edit Profil">
                    <img src="<?= $me_avatar ?>" alt="Profile" class="navbar-avatar">
                    <div class="navbar-user-info">
                        <h4 translate="no"><?= sanitize_input($user['username']) ?></h4>
                        <p><?= sanitize_input($user['email']) ?></p>
                    </div>
                </a>
            </div>
        </header>

        <!-- ═══════════════ PESAN CONTAINER ═══════════════ -->
        <div class="pesan-container">

            <!-- Kiri: Daftar Percakapan -->
            <div class="conv-panel" id="convPanel">
                <div class="conv-panel-header">
                    <h3><i class="fa-solid fa-comment-dots" style="color:var(--primary);margin-right:.4rem;"></i>Percakapan</h3>
                    <div class="conv-search-box">
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <input type="text" id="convSearch" placeholder="Cari teman...">
                    </div>
                </div>
                <div class="conv-list" id="convList">
                    <!-- Loaded via JS -->
                    <div class="conv-empty" id="convLoading">
                        <div class="typing-dots"><span></span><span></span><span></span></div>
                    </div>
                </div>
            </div>

            <!-- Kanan: Area Chat -->
            <div class="chat-panel" id="chatPanel">

                <!-- Empty State -->
                <div class="chat-empty-state" id="chatEmptyState">
                    <div class="chat-empty-icon">
                        <i class="fa-solid fa-comment-dots"></i>
                    </div>
                    <h3>Mulai Percakapan Anda</h3>
                    <p>Pilih teman di sebelah kiri untuk mulai chatting</p>
                </div>

                <!-- Chat View (hidden until friend selected) -->
                <div id="chatView" style="display:none;flex-direction:column;height:100%;overflow:hidden;">

                    <!-- Header -->
                    <div class="chat-header" id="chatHeader">
                        <!-- Tombol Back (khusus mobile) -->
                        <button class="mobile-back-btn" id="mobileBackBtn" title="Kembali">
                            <i class="fa-solid fa-arrow-left"></i>
                        </button>
                        <!-- Normal header info (avatar + nama) -->
                        <div class="chat-header-avatar" id="chatHeaderAvatar"></div>
                        <div class="chat-header-info" id="chatNormalInfo">
                            <div class="chat-header-name" id="chatHeaderName"></div>
                            <div class="chat-header-sub" id="chatHeaderSub">Teman</div>
                        </div>

                        <!-- Search inline (tampil saat klik cari) -->
                        <div class="chat-search-inline" id="chatSearchInline">
                            <input type="text" id="msgSearchInput" placeholder="Cari di percakapan..." autocomplete="off">
                            <span class="search-count" id="searchCount"></span>
                            <div class="search-nav">
                                <button id="searchPrevBtn" title="Sebelumnya"><i class="fa-solid fa-chevron-up"></i></button>
                                <button id="searchNextBtn" title="Berikutnya"><i class="fa-solid fa-chevron-down"></i></button>
                            </div>
                            <button class="chat-action-btn" id="closeSearchBtn" style="width:28px;height:28px;font-size:.8rem;flex-shrink:0;">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>

                        <div class="chat-header-actions">
                            <button class="chat-action-btn" id="searchToggleBtn" title="Cari Pesan">
                                <i class="fa-solid fa-magnifying-glass"></i>
                            </button>
                            <div style="position:relative;">
                                <button class="chat-action-btn" id="dotsBtn" title="Opsi">
                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                </button>
                                <div class="dots-popup" id="dotsPopup">
                                    <button class="dots-popup-item" id="selectModeBtn">
                                        <span class="item-icon" style="color:#8f5fe8;"><i class="fa-regular fa-square-check"></i></span>
                                        Pilih Pesan
                                    </button>
                                    <button class="dots-popup-item" id="clearChatBtn">
                                        <span class="item-icon" style="color:#f59e0b;"><i class="fa-solid fa-broom"></i></span>
                                        Bersihkan Chat
                                    </button>
                                    <hr style="border:none;border-top:1px solid var(--border-color);margin:.2rem 0;">
                                    <button class="dots-popup-item" id="viewProfileBtn">
                                        <span class="item-icon" style="color:#10b981;"><i class="fa-solid fa-user"></i></span>
                                        Lihat Profil
                                    </button>
                                    <button class="dots-popup-item" id="muteBtn">
                                        <span class="item-icon" style="color:#06b6d4;"><i class="fa-solid fa-bell-slash"></i></span>
                                        <span id="muteBtnText">Bisukan Notifikasi</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Select Mode Bar -->
                    <div class="select-mode-bar" id="selectModeBar">
                        <span class="sel-info"><span id="selCount">0</span> pesan dipilih</span>
                        <div class="sel-actions">
                            <button class="sel-del-btn" id="deleteSelectedBtn"><i class="fa-solid fa-trash"></i> Hapus</button>
                            <button class="sel-cancel-btn" id="cancelSelectBtn"><i class="fa-solid fa-xmark"></i> Batal</button>
                        </div>
                    </div>

                    <!-- Messages -->
                    <div class="messages-area" id="messagesArea"></div>

                    <!-- Input Area -->
                    <div class="chat-input-area" style="flex-direction:column; align-items:stretch; gap:0;">
                        <div id="replyIndicator" style="display:none; width:100%; background:rgba(255,255,255,0.05); padding: 0.4rem 0.6rem; border-left:3px solid var(--primary); font-size:0.75rem; color:#ccc; border-radius:4px; justify-content:space-between; align-items:center; margin-bottom:0.6rem;">
                            <div style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:90%;">
                                <i class="fa-solid fa-reply" style="margin-right:0.3rem;"></i> Membalas: <span id="replyIndicatorText"></span>
                            </div>
                            <i class="fa-solid fa-xmark" style="cursor:pointer; font-size:1rem;" onclick="cancelReply()"></i>
                        </div>
                        <div style="display:flex; width:100%; align-items:flex-end; gap:0.6rem;">
                        <div class="attach-btn-wrap">
                            <button class="attach-btn" id="attachBtn" title="Lampiran">
                                <i class="fa-solid fa-plus"></i>
                            </button>
                            <div class="attach-popup" id="attachPopup">
                                <button class="attach-popup-item" id="docBtn">
                                    <span class="item-icon" style="background:rgba(239,68,68,.12);color:#ef4444;"><i class="fa-solid fa-file-lines"></i></span>
                                    Dokumen
                                </button>
                                <button class="attach-popup-item" id="photoBtn">
                                    <span class="item-icon" style="background:rgba(16,185,129,.12);color:#10b981;"><i class="fa-solid fa-image"></i></span>
                                    Foto
                                </button>
                                <button class="attach-popup-item" id="audioBtn">
                                    <span class="item-icon" style="background:rgba(6,182,212,.12);color:#06b6d4;"><i class="fa-solid fa-music"></i></span>
                                    Audio
                                </button>
                            </div>
                        </div>

                        <div class="msg-input-wrap">
                            <textarea id="msgInput" placeholder="Ketik pesan..." rows="1"></textarea>
                        </div>
                        <button class="send-btn" id="sendBtn" title="Kirim">
                            <i class="fa-solid fa-paper-plane"></i>
                        </button>
                        </button>
                        </div>
                    </div>

            </div><!-- /.chat-panel -->
        </div><!-- /.pesan-container -->

    </main>
</div>

<!-- Hidden file inputs -->
<input type="file" id="photoInput" accept="image/jpeg,image/png,image/gif,image/webp">
<input type="file" id="docInput" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.rar,.jpg,.jpeg,.png">
<input type="file" id="audioInput" accept="audio/mpeg,audio/wav,audio/ogg,audio/mp4,audio/aac">

<!-- Image Lightbox -->
<div class="lightbox" id="lightbox">
    <button class="lightbox-close" id="lightboxClose"><i class="fa-solid fa-xmark"></i></button>
    <img src="" alt="Preview" id="lightboxImg">
</div>

<!-- Confirm Clear Modal -->
<div class="confirm-modal" id="confirmModal">
    <div class="confirm-modal-box">
        <h3><i class="fa-solid fa-broom" style="color:var(--warning);margin-right:.4rem;"></i>Bersihkan Chat?</h3>
        <p>Semua pesan di percakapan ini akan dihapus dari sisi kamu. Teman kamu masih bisa melihatnya.</p>
        <div class="confirm-modal-actions">
            <button class="btn btn-secondary" id="confirmCancelBtn">Batal</button>
            <button class="btn btn-danger" id="confirmOkBtn">Ya, Bersihkan</button>
        </div>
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

<script src="assets/js/script.js?v=12"></script>
<script>
// ═══════════════════════════════════════════════════════════
//  PESAN.PHP — Direct Message JavaScript
// ═══════════════════════════════════════════════════════════

const ME_ID = <?= $me ?>;
const INIT_FRIEND = <?= $init_friend ?>;

// State
let activeFriendId   = null;
let activeFriendName = '';
let activeFriendColor= '#8f5fe8';
let pollTimer        = null;
let lastMsgId        = 0;
let isSelectMode     = false;
let selectedMsgIds   = new Set();
let isMuted          = false;
let searchMatches    = [];
let searchCurrent    = -1;
let currentMessagesHash = '';
let lastNotifMsgId   = 0;  // ID pesan terakhir yang sudah dinotifikasi
let notifPollTimer   = null;

// ─── Notification System ────────────────────────────────────
async function initNotifications() {
    // Daftar Service Worker
    if ('serviceWorker' in navigator) {
        try {
            await navigator.serviceWorker.register('/sw.js');
        } catch(e) {
            console.warn('[SW] Gagal daftar Service Worker:', e);
        }
    }

    // Minta izin notifikasi saat pertama kali
    if ('Notification' in window && Notification.permission === 'default') {
        await Notification.requestPermission();
    }

    // Mulai polling notifikasi (cek pesan baru dari SEMUA percakapan)
    startNotifPolling();
}

async function startNotifPolling() {
    if (notifPollTimer) return; // Sudah jalan
    notifPollTimer = setInterval(checkNewMessagesForNotif, 5000);
}

async function checkNewMessagesForNotif() {
    if (isMuted) return;
    if (Notification.permission !== 'granted') return;
    if (document.hidden === false && activeFriendId) {
        // Jika tab aktif dan chat terbuka, update last_id tapi jangan notifikasi
        // (user sudah lihat pesannya)
    }

    try {
        const res = await fetch(`api_dm.php?action=check_new_messages&last_id=${lastNotifMsgId}`);
        const json = await res.json();
        if (json.status !== 'success' || !json.messages.length) return;

        for (const msg of json.messages) {
            // Update lastNotifMsgId
            if (msg.id > lastNotifMsgId) lastNotifMsgId = msg.id;

            // Jangan tampilkan notif jika chat dengan pengirim ini sedang aktif & tab visible
            if (!document.hidden && activeFriendId === msg.sender_id) continue;

            // Tampilkan notifikasi OS
            showPushNotification(msg.sender_name, msg.body, msg.sender_id);
        }
    } catch(e) {
        // Silent fail — tidak perlu log
    }
}

function showPushNotification(senderName, body, senderId) {
    if (!('Notification' in window) || Notification.permission !== 'granted') return;

    const notif = new Notification(`💬 ${senderName}`, {
        body: body,
        icon: '/assets/images/nexticon.png',
        badge: '/assets/images/nexticon.png',
        tag: `nextdo-msg-${senderId}`,   // Satu notif per pengirim (replace, tidak tumpuk)
        renotify: true,
        silent: false,
    });

    // Klik notifikasi → buka/fokus tab pesan
    notif.onclick = () => {
        window.focus();
        notif.close();
        // Jika teman sudah ada di list, buka chatnya
        const convItem = document.querySelector(`.conv-item[data-id="${senderId}"]`);
        if (convItem) convItem.click();
    };

    // Auto tutup setelah 6 detik
    setTimeout(() => notif.close(), 6000);
}

// Inisialisasi ID pesan terakhir (agar tidak notif pesan lama saat pertama buka)
async function initLastMsgId() {
    try {
        const res = await fetch('api_dm.php?action=check_new_messages&last_id=999999999');
        // Kita tidak perlu hasilnya — kita cukup set lastNotifMsgId ke ID terbaru
        // Ambil dari percakapan yang ada
        const convRes = await fetch('api_dm.php?action=get_friends');
        const convJson = await convRes.json();
        if (convJson.status === 'success' && convJson.friends?.length) {
            // Ambil last_msg_id dari percakapan pertama (yang terbaru)
            // Tidak bisa langsung, jadi kita set ke waktu sekarang sebagai marker
            // Gunakan polling dengan last_id = 0 sekali untuk set baseline
            const initRes = await fetch('api_dm.php?action=check_new_messages&last_id=0');
            const initJson = await initRes.json();
            if (initJson.status === 'success' && initJson.messages.length) {
                // Set lastNotifMsgId ke ID pesan terbaru saat pertama load
                lastNotifMsgId = Math.max(...initJson.messages.map(m => m.id));
            }
        }
    } catch(e) {}
}

// Avatar color helper
const COLORS = ['#8f5fe8','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#06b6d4','#84cc16'];
function getAvatarColor(name) {
    return COLORS[name.charCodeAt(0) % COLORS.length];
}

// ─── Build avatar HTML ───────────────────────────────────
function buildAvatarHTML(username, avatarSrc, size = 44) {
    if (avatarSrc && !avatarSrc.startsWith('data:image/svg')) {
        return `<img src="${avatarSrc}" alt="${username}" style="width:${size}px;height:${size}px;border-radius:50%;object-fit:cover;">`;
    }
    const color = getAvatarColor(username);
    return `<div class="avatar-init" style="width:${size}px;height:${size}px;background:${color};">${username[0].toUpperCase()}</div>`;
}

// ─── Load conversation list ──────────────────────────────
async function loadConversations() {
    const list = document.getElementById('convList');
    try {
        const res  = await fetch('api_dm.php?action=get_conversations');
        
        // Cek apakah response valid JSON
        let json;
        try {
            json = await res.json();
        } catch(parseErr) {
            const rawText = await res.text().catch(() => 'No response');
            list.innerHTML = `<div class="conv-empty"><p style="color:var(--danger);font-size:.8rem;">Server error. Coba refresh halaman.</p></div>`;
            console.error('Response bukan JSON:', rawText);
            return;
        }

        if (json.status !== 'success') {
            list.innerHTML = `<div class="conv-empty"><p style="color:var(--danger);font-size:.8rem;">Error: ${json.message || 'Gagal memuat percakapan'}</p></div>`;
            return;
        }

        list.innerHTML = '';

        if (json.data.length === 0) {
            list.innerHTML = `<div class="conv-empty"><i class="fa-solid fa-user-slash"></i><p>Belum ada teman untuk diajak chat.<br>Tambah teman dulu!</p></div>`;
            return;
        }

        // Filter
        const q = document.getElementById('convSearch').value.toLowerCase();

        json.data.forEach(f => {
            if (q && !f.username.toLowerCase().includes(q)) return;

            const div = document.createElement('div');
            div.className = 'conv-item' + (f.id === activeFriendId ? ' active' : '');
            div.dataset.id       = f.id;
            div.dataset.username = f.username;
            div.dataset.avatar   = f.avatar;

            const unreadBadge = f.unread > 0
                ? `<span class="conv-unread-badge">${f.unread}</span>` : '';
            
            let previewText = f.preview || '';

            div.innerHTML = `
                <div class="conv-item-avatar">${buildAvatarHTML(f.username, f.avatar, 44)}</div>
                <div class="conv-item-body">
                    <div class="conv-item-name" translate="no">${f.username}</div>
                    <div class="conv-item-preview">${f.is_mine ? '<i class="fa-solid fa-reply" style="font-size:.65rem;margin-right:.2rem;opacity:.7;"></i>' : ''}${previewText}</div>
                </div>
                <div class="conv-item-meta">
                    <span class="conv-item-time">${f.last_time}</span>
                    ${unreadBadge}
                </div>`;
            div.addEventListener('click', () => openChat(f.id, f.username, f.avatar));
            list.appendChild(div);
        });

        if (list.children.length === 0) {
            list.innerHTML = `<div class="conv-empty"><i class="fa-solid fa-magnifying-glass"></i><p>Tidak ada teman dengan nama itu</p></div>`;
        }
    } catch (e) {
        console.error('loadConversations error:', e);
        if (list) {
            list.innerHTML = `<div class="conv-empty"><p style="color:var(--danger);font-size:.8rem;">Gagal terhubung ke server.<br>Coba refresh halaman (F5).</p></div>`;
        }
    }
}

// ─── Open Chat ───────────────────────────────────────────
async function openChat(friendId, friendName, friendAvatar) {
    // Deactivate prev
    document.querySelectorAll('.conv-item.active').forEach(el => el.classList.remove('active'));
    const convItem = document.querySelector(`.conv-item[data-id="${friendId}"]`);
    if (convItem) convItem.classList.add('active');

    activeFriendId   = friendId;
    activeFriendName = friendName;
    activeFriendColor= getAvatarColor(friendName);

    // Show chat view
    document.getElementById('chatEmptyState').style.display = 'none';
    const chatView = document.getElementById('chatView');
    chatView.style.display = 'flex';

    // Update header
    document.getElementById('chatHeaderAvatar').innerHTML = buildAvatarHTML(friendName, friendAvatar, 38);
    document.getElementById('chatHeaderName').textContent = friendName;

    // Exit select mode
    exitSelectMode();
    closeSearchBar();

    // Mobile: Geser ke panel chat (WA-style)
    if (window.innerWidth <= 768) {
        document.querySelector('.pesan-container').classList.add('mobile-chat-open');
    }

    // Clear & load messages
    lastMsgId = 0;
    currentMessagesHash = '';
    document.getElementById('messagesArea').innerHTML = `<div style="text-align:center;padding:2rem;"><div class="typing-dots"><span></span><span></span><span></span></div></div>`;
    await loadMessages(true);

    // Start polling
    clearInterval(pollTimer);
    pollTimer = setInterval(() => loadMessages(false), 3000);
}

// ─── Mobile Back Button ───────────────────────────────────
function goBackToConvList() {
    document.querySelector('.pesan-container').classList.remove('mobile-chat-open');
    // Stop polling saat kembali ke list
    clearInterval(pollTimer);
    pollTimer = null;
    activeFriendId = null;
    // Refresh daftar kontak agar unread badge terupdate
    loadConversations();
}

// ─── Load Messages ───────────────────────────────────────
async function loadMessages(initial = false) {
    if (!activeFriendId) return;

    // Jangan reload DOM jika search sedang aktif agar tidak kedip-kedip
    const searchInline = document.getElementById('chatSearchInline');
    if (!initial && searchInline && searchInline.classList.contains('visible')) {
        return;
    }

    try {
        const res  = await fetch(`api_dm.php?action=get_messages&friend_id=${activeFriendId}`);
        const json = await res.json();
        if (json.status !== 'success') return;

        // Cek apakah pesan benar-benar berubah, jika tidak, jangan ubah DOM (mencegah kedip-kedip)
        const newHash = JSON.stringify(json.data);
        if (!initial && newHash === currentMessagesHash) {
            return;
        }
        currentMessagesHash = newHash;

        renderMessages(json.data, initial);
        // Refresh conv list untuk update preview & unread
        loadConversations();
    } catch(e) { console.error('loadMessages error:', e); }
}

// ─── Render Messages ─────────────────────────────────────
function renderMessages(msgs, scrollToBottom = false) {
    const area = document.getElementById('messagesArea');
    const wasAtBottom = area.scrollHeight - area.clientHeight <= area.scrollTop + 80;

    area.innerHTML = '';
    lastMsgId = 0;

    if (msgs.length === 0) {
        area.innerHTML = `<div style="text-align:center;padding:3rem;color:var(--text-secondary);font-size:.85rem;">
            <i class="fa-regular fa-comment" style="font-size:2.5rem;display:block;margin-bottom:.75rem;color:var(--border-color);"></i>
            Belum ada pesan. Mulai percakapan!
        </div>`;
        return;
    }

    let lastDate = '';
    msgs.forEach(m => {
        const date = m.created_at.split(',')[0];
        if (date !== lastDate) {
            const div = document.createElement('div');
            div.className = 'msg-date-divider';
            div.textContent = date;
            area.appendChild(div);
            lastDate = date;
        }

        const row = buildMessageRow(m);
        area.appendChild(row);
        if (m.id > lastMsgId) lastMsgId = m.id;
    });

    if (scrollToBottom || wasAtBottom) {
        area.scrollTop = area.scrollHeight;
    }

    // Re-apply select mode if active
    if (isSelectMode) {
        applySelectMode();
        document.querySelectorAll('.msg-row').forEach(row => {
            if (selectedMsgIds.has(parseInt(row.dataset.id))) {
                row.classList.add('selected');
            }
        });
    }
}

// ─── Build Message Row ───────────────────────────────────
function buildMessageRow(m) {
    const row = document.createElement('div');
    row.className = 'msg-row' + (m.is_me ? ' me' : '');
    row.dataset.id = m.id;

    let bubbleContent = '';
    
    // Handle Reply Block
    let displayMessage = m.message || '';
    
    // Siapkan escape message untuk attribute oncontextmenu
    const safeMessage = m.message ? m.message.replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '&quot;').replace(/\n/g, '\\n').replace(/\r/g, '\\r') : '';
    const ctxMenuAction = `oncontextmenu="showChatContextMenu(event, ${m.id}, '${safeMessage}', '${m.created_at_raw || m.time_only}')"`;

    const replyMatch = displayMessage.match(/^\[REPLY(?:|:(\d+))\]([\s\S]*?)\[\/REPLY\]\r?\n([\s\S]*)$/);
    if (replyMatch) {
        const rId = replyMatch[1];
        const clickAction = rId ? `onclick="scrollToMsg('${rId}')"` : '';
        const cursorStyle = rId ? 'cursor:pointer;' : '';
        displayMessage = `
            <div ${clickAction} ${ctxMenuAction} style="background:rgba(255,255,255,0.1); border-left:3px solid var(--primary); padding:0.3rem 0.5rem; margin-bottom:0.4rem; border-radius:4px; font-size:0.8rem; color:#ddd; ${cursorStyle}">
                <div style="font-weight:600; margin-bottom:0.1rem; font-size:0.75rem;"><i class="fa-solid fa-reply" style="font-size:0.7rem; margin-right:4px;"></i> Membalas pesan</div>
                <div style="opacity:0.8; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width: 250px;">${replyMatch[2]}</div>
            </div>
            ${replyMatch[3].replace(/\n/g, '<br>')}
        `;
    } else {
        displayMessage = displayMessage.replace(/\n/g, '<br>');
    }

    if (m.attachment_type === 'image' && m.attachment_path) {
        bubbleContent = `<div class="msg-img-attach" onclick="openLightbox('${m.attachment_path}')">
            <img src="${m.attachment_path}" alt="Foto" loading="lazy">
        </div>`;
    } else if (m.attachment_type === 'document' && m.attachment_path) {
        const ext = m.attachment_name.split('.').pop().toUpperCase();
        bubbleContent = `<a href="${m.attachment_path}" download="${m.attachment_name}" class="msg-doc-attach" onclick="event.stopPropagation()">
            <span class="msg-doc-icon"><i class="fa-solid fa-file-lines"></i></span>
            <span class="msg-doc-name">${m.attachment_name}</span>
            <i class="fa-solid fa-download" style="font-size:.75rem;opacity:.7;"></i>
        </a>`;
    } else if (m.attachment_type === 'audio' && m.attachment_path) {
        bubbleContent = `<div class="msg-audio-attach">
            <i class="fa-solid fa-music" style="flex-shrink:0;opacity:.7;"></i>
            <audio controls src="${m.attachment_path}"></audio>
        </div>`;
    } else {
        bubbleContent = `<span>${displayMessage}</span>`;
    }
    
    row.innerHTML = `
        <div class="msg-select-check"><i class="fa-solid fa-check" style="font-size:.6rem;"></i></div>
        <div class="msg-bubble" ${ctxMenuAction}>${bubbleContent}</div>
        <span class="msg-time-outer">${m.time_only}</span>`;

    row.addEventListener('click', () => {
        if (isSelectMode) toggleSelectMsg(m.id, row);
    });

    return row;
}

// ─── Send Message ─────────────────────────────────────────
async function sendMessage() {
    const input = document.getElementById('msgInput');
    const text  = input.value.trim();
    if (!text && !currentReplyText) return; // Allow sending just reply, or nothing

    const sendBtn = document.getElementById('sendBtn');
    sendBtn.disabled = true;
    input.value = '';
    input.style.height = 'auto';
    cancelReply();

    try {
        const fd = new FormData();
        fd.append('action', 'send_message');
        fd.append('friend_id', activeFriendId);
        
        let finalMessage = text;
        if (currentReplyText) {
            const rIdStr = currentReplyId ? `:${currentReplyId}` : '';
            finalMessage = `[REPLY${rIdStr}]${currentReplyText}[/REPLY]\n${finalMessage}`;
        }
        fd.append('message', finalMessage);

        const res  = await fetch('api_dm.php', { method: 'POST', body: fd });
        const json = await res.json();
        if (json.status === 'success') {
            await loadMessages(true);
        }
    } catch(e) {
        console.error('sendMessage error:', e);
    } finally {
        sendBtn.disabled = false;
        input.focus();
    }
}

// ─── Send Attachment ─────────────────────────────────────
async function sendAttachment(file) {
    if (!file || !activeFriendId) return;
    closeAttachPopup();

    const area = document.getElementById('messagesArea');
    // Show uploading indicator
    const uploadRow = document.createElement('div');
    uploadRow.className = 'msg-row me';
    uploadRow.innerHTML = `<div class="msg-bubble" style="opacity:.6;">
        <div class="typing-dots"><span></span><span></span><span></span></div>
        <span class="msg-time">Mengirim...</span>
    </div>`;
    area.appendChild(uploadRow);
    area.scrollTop = area.scrollHeight;

    try {
        const fd = new FormData();
        fd.append('action', 'send_attachment');
        fd.append('friend_id', activeFriendId);
        fd.append('file', file);

        const res  = await fetch('api_dm.php', { method: 'POST', body: fd });
        const json = await res.json();

        uploadRow.remove();
        if (json.status === 'success') {
            await loadMessages(true);
        } else {
            showToast('Gagal mengirim file: ' + json.message, 'error');
        }
    } catch(e) {
        uploadRow.remove();
        showToast('Gagal mengirim file', 'error');
        console.error('sendAttachment error:', e);
    }
}

// ─── Clear Chat ───────────────────────────────────────────
async function clearChat() {
    if (!activeFriendId) return;
    try {
        const fd = new FormData();
        fd.append('action', 'clear_chat');
        fd.append('friend_id', activeFriendId);
        const res  = await fetch('api_dm.php', { method: 'POST', body: fd });
        const json = await res.json();
        if (json.status === 'success') {
            await loadMessages(true);
            showToast('Chat berhasil dibersihkan');
        }
    } catch(e) { console.error('clearChat error:', e); }
}

// ─── Select Mode ─────────────────────────────────────────
function enterSelectMode() {
    isSelectMode = true;
    selectedMsgIds.clear();
    document.getElementById('selCount').textContent = '0';
    document.getElementById('selectModeBar').classList.add('visible');
    applySelectMode();
    closeDotsMenu();
}

function applySelectMode() {
    document.querySelectorAll('.msg-row').forEach(row => row.classList.add('selecting'));
}

function exitSelectMode() {
    isSelectMode = false;
    selectedMsgIds.clear();
    document.getElementById('selectModeBar').classList.remove('visible');
    document.querySelectorAll('.msg-row').forEach(row => {
        row.classList.remove('selecting', 'selected');
    });
}

function toggleSelectMsg(id, row) {
    if (selectedMsgIds.has(id)) {
        selectedMsgIds.delete(id);
        row.classList.remove('selected');
    } else {
        selectedMsgIds.add(id);
        row.classList.add('selected');
    }
    document.getElementById('selCount').textContent = selectedMsgIds.size;
}

async function deleteSelectedMessages() {
    if (selectedMsgIds.size === 0) return;
    const ids = Array.from(selectedMsgIds).join(',');
    try {
        const fd = new FormData();
        fd.append('action', 'delete_messages');
        fd.append('ids', ids);
        const res  = await fetch('api_dm.php', { method: 'POST', body: fd });
        const json = await res.json();
        if (json.status === 'success') {
            exitSelectMode();
            await loadMessages(false);
            showToast(`${json.deleted_count} pesan dihapus`);
        }
    } catch(e) { console.error('deleteSelectedMessages error:', e); }
}

// ─── Search in Chat ───────────────────────────────────────
function openSearchBar() {
    // Sembunyikan info normal, tampilkan search inline
    document.getElementById('chatNormalInfo').style.display = 'none';
    document.getElementById('chatSearchInline').classList.add('visible');
    document.getElementById('searchToggleBtn').style.display = 'none';
    document.getElementById('msgSearchInput').focus();
    closeDotsMenu();
}
function closeSearchBar() {
    document.getElementById('chatNormalInfo').style.display = '';
    document.getElementById('chatSearchInline').classList.remove('visible');
    document.getElementById('searchToggleBtn').style.display = '';
    document.getElementById('msgSearchInput').value = '';
    clearSearchHighlights();
    searchMatches = [];
    searchCurrent = -1;
    document.getElementById('searchCount').textContent = '';
    
    // Muat ulang DOM jika ada pesan yang masuk saat pencarian aktif
    loadMessages(false);
}
function runSearch(q) {
    clearSearchHighlights();
    searchMatches = [];
    searchCurrent = -1;
    if (!q) { document.getElementById('searchCount').textContent = ''; return; }
    
    const ql = q.toLowerCase();
    // Gunakan RegExp untuk replace text preserving case, hindari regex error
    const escapedQ = q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const regex = new RegExp(`(${escapedQ})`, 'gi');

    document.querySelectorAll('.msg-bubble').forEach(bubble => {
        const textNode = bubble.querySelector('span'); // Hanya proses text message (span), abaikan attachment
        if (!textNode) return;
        
        const originalText = textNode.textContent || '';
        if (originalText.toLowerCase().includes(ql)) {
            // Replace matched text dengan span highlight
            textNode.innerHTML = originalText.replace(regex, '<span class="chat-search-highlight">$1</span>');
            
            // Tambahkan semua highlight span yang baru ke array matches
            const highlights = textNode.querySelectorAll('.chat-search-highlight');
            highlights.forEach(hl => {
                searchMatches.push(hl);
            });
        }
    });
    
    document.getElementById('searchCount').textContent = searchMatches.length
        ? `1/${searchMatches.length}` : '0 hasil';
    if (searchMatches.length > 0) { searchCurrent = 0; scrollToMatch(0); }
}
function clearSearchHighlights() {
    document.querySelectorAll('.msg-bubble span').forEach(textNode => {
        // Kembalikan ke text original tanpa html highlight
        textNode.innerHTML = textNode.innerHTML.replace(/<span class="chat-search-highlight[^>]*">(.*?)<\/span>/gi, '$1');
    });
}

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
    document.getElementById('msgInput').focus();
}

function scrollToMsg(id) {
    const el = document.getElementById('msg-' + id);
    if(el) {
        const container = document.getElementById('messagesArea');
        if (container) {
            const topPos = el.offsetTop - container.offsetTop - (container.clientHeight / 2) + (el.clientHeight / 2);
            container.scrollTo({ top: topPos, behavior: 'smooth' });
        } else {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        
        const bubble = el.querySelector('.bubble-wrap');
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

function scrollToMatch(idx) {
    if (!searchMatches[idx]) return;
    
    // Hapus class .current dari semua highlight
    searchMatches.forEach(hl => hl.classList.remove('current'));
    // Tambah class .current ke highlight yang aktif
    searchMatches[idx].classList.add('current');
    
    searchMatches[idx].scrollIntoView({ behavior: 'smooth', block: 'center' });
    document.getElementById('searchCount').textContent = `${idx + 1}/${searchMatches.length}`;
}

// ─── Popup Helpers ────────────────────────────────────────
function toggleDotsMenu() {
    const p = document.getElementById('dotsPopup');
    p.classList.toggle('visible');
    if (document.getElementById('attachPopup').classList.contains('visible')) closeAttachPopup();
}
function closeDotsMenu() { document.getElementById('dotsPopup').classList.remove('visible'); }
function toggleAttachPopup() {
    const p = document.getElementById('attachPopup');
    p.classList.toggle('visible');
    if (document.getElementById('dotsPopup').classList.contains('visible')) closeDotsMenu();
}
function closeAttachPopup() { document.getElementById('attachPopup').classList.remove('visible'); }

// ─── Context Menu (Klik Kanan) ──────────────────────────
let ctxChatId = null;
let ctxChatTime = '';
let ctxChatMessage = '';
const ctxMenu = document.getElementById('chatContextMenu');
const ctxInfo = document.getElementById('ctxMenuInfo');
const ctxReply = document.getElementById('ctxMenuReply');
const ctxDelete = document.getElementById('ctxMenuDelete');

function showChatContextMenu(e, id, message, time) {
    e.preventDefault();
    e.stopPropagation();
    ctxChatId = id;
    ctxChatMessage = message;
    ctxChatTime = time;
    
    ctxMenu.style.display = 'block';
    let x = e.clientX;
    let y = e.clientY;
    
    const maxW = window.innerWidth;
    const maxH = window.innerHeight;
    const rect = ctxMenu.getBoundingClientRect();
    
    if (x + rect.width > maxW) x = maxW - rect.width - 10;
    if (y + rect.height > maxH) y = maxH - rect.height - 10;
    
    ctxMenu.style.left = x + 'px';
    ctxMenu.style.top  = y + 'px';
}

function hideChatContextMenu() {
    ctxMenu.style.display = 'none';
    ctxChatId = null;
    ctxInfo.style.background = '';
    ctxInfo.style.color = '#ccc';
    ctxReply.style.background = '';
    ctxReply.style.color = '#ccc';
    ctxDelete.style.background = '';
    ctxDelete.style.color = '#ccc';
}

function showChatInfoModal(message, timeStr) {
    let plainMsg = message;
    const replyMatch = plainMsg.match(/^\[REPLY(?:|:(\d+))\]([\s\S]*?)\[\/REPLY\]\r?\n([\s\S]*)$/);
    if (replyMatch) {
        plainMsg = replyMatch[3];
    }
    document.getElementById('chatInfoContent').textContent = plainMsg;
    if (timeStr) {
        const bulanId = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        const d = new Date(timeStr);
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

// Hover & active effects - Info
ctxInfo.addEventListener('mouseenter', () => { ctxInfo.style.background='#8f5fe8'; ctxInfo.style.color='#fff'; });
ctxInfo.addEventListener('mouseleave', () => { ctxInfo.style.background=''; ctxInfo.style.color='#ccc'; });
ctxInfo.addEventListener('mousedown',  () => { ctxInfo.style.background='#9872df'; });
ctxInfo.addEventListener('mouseup',    () => { ctxInfo.style.background='#8f5fe8'; });

// Hover & active effects - Reply
ctxReply.addEventListener('mouseenter', () => { ctxReply.style.background='#8f5fe8'; ctxReply.style.color='#fff'; });
ctxReply.addEventListener('mouseleave', () => { ctxReply.style.background=''; ctxReply.style.color='#ccc'; });
ctxReply.addEventListener('mousedown',  () => { ctxReply.style.background='#9872df'; });
ctxReply.addEventListener('mouseup',    () => { ctxReply.style.background='#8f5fe8'; });

// Hover & active effects - Delete
ctxDelete.addEventListener('mouseenter', () => { ctxDelete.style.background='#ef4444'; ctxDelete.style.color='#fff'; });
ctxDelete.addEventListener('mouseleave', () => { ctxDelete.style.background=''; ctxDelete.style.color='#ccc'; });
ctxDelete.addEventListener('mousedown',  () => { ctxDelete.style.background='#ef6767'; });
ctxDelete.addEventListener('mouseup',    () => { ctxDelete.style.background='#ef4444'; });

document.addEventListener('click', e => {
    if (!ctxMenu.contains(e.target)) hideChatContextMenu();
});
document.addEventListener('contextmenu', e => {
    if (!e.target.closest('.msg-bubble')) hideChatContextMenu();
});

// Tutup info modal jika klik di luar box
document.getElementById('chatInfoModal').addEventListener('click', function(e) {
    if (e.target === this) this.style.display = 'none';
});

ctxInfo.addEventListener('click', () => {
    if (!ctxChatId) return;
    hideChatContextMenu();
    showChatInfoModal(ctxChatMessage, ctxChatTime);
});

ctxReply.addEventListener('click', () => {
    if (!ctxChatId) return;
    hideChatContextMenu();
    
    let plainMsg = ctxChatMessage;
    const replyMatch = plainMsg.match(/^\[REPLY(?:|:\d+)\][\s\S]*?\[\/REPLY\]\r?\n([\s\S]*)$/);
    if (replyMatch) {
        plainMsg = replyMatch[1];
    }
    
    setReply(plainMsg, ctxChatId);
});

document.getElementById('ctxMenuDelete').addEventListener('click', async () => {
    if (!ctxChatId) return;
    const id = ctxChatId;
    hideChatContextMenu();
    
    const fd = new FormData();
    fd.append('ids', id);
    
    try {
        const res = await fetch('api_dm.php?action=delete_messages', { method: 'POST', body: fd });
        const json = await res.json();
        if (json.status === 'success') {
            document.querySelector(`.msg-row[data-id="${id}"]`)?.remove();
            showToast('Pesan dihapus', 'success');
            // Force hash reset so next poll will fetch updated state
            currentMessagesHash = ''; 
        } else {
            showToast('Gagal menghapus pesan', 'error');
        }
    } catch(e) { console.error(e); }
});

// ─── Lightbox ─────────────────────────────────────────────
function openLightbox(src) {
    document.getElementById('lightboxImg').src = src;
    document.getElementById('lightbox').classList.add('visible');
}

// ─── Toast ────────────────────────────────────────────────
function showToast(msg, type = 'success') {
    const colors = { success: '#10b981', error: '#ef4444', info: '#8f5fe8' };
    const t = document.createElement('div');
    t.style.cssText = `
        position:fixed;bottom:1.5rem;left:50%;transform:translateX(-50%) translateY(20px);
        background:${colors[type] || colors.success};color:#fff;padding:.65rem 1.25rem;
        border-radius:999px;font-size:.83rem;font-weight:600;z-index:9999;
        opacity:0;transition:all .3s;box-shadow:0 4px 16px rgba(0,0,0,.2);
        white-space:nowrap;`;
    t.textContent = msg;
    document.body.appendChild(t);
    requestAnimationFrame(() => { t.style.opacity = '1'; t.style.transform = 'translateX(-50%) translateY(0)'; });
    setTimeout(() => {
        t.style.opacity = '0'; t.style.transform = 'translateX(-50%) translateY(10px)';
        setTimeout(() => t.remove(), 300);
    }, 2500);
}

// ─── Event Listeners ─────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    // Sidebar toggle
    document.getElementById('menuToggleBtn').addEventListener('click', () => {
        document.getElementById('sidebar').classList.toggle('open');
    });

    // Load conversations
    loadConversations();

    // Inisialisasi sistem notifikasi
    initLastMsgId().then(() => initNotifications());

    // Conv search filter
    document.getElementById('convSearch').addEventListener('input', loadConversations);

    // Dots menu
    document.getElementById('dotsBtn').addEventListener('click', toggleDotsMenu);

    // Attach popup
    document.getElementById('attachBtn').addEventListener('click', toggleAttachPopup);

    // File inputs
    document.getElementById('photoBtn').addEventListener('click', () => {
        closeAttachPopup();
        document.getElementById('photoInput').click();
    });
    document.getElementById('docBtn').addEventListener('click', () => {
        closeAttachPopup();
        document.getElementById('docInput').click();
    });
    document.getElementById('audioBtn').addEventListener('click', () => {
        closeAttachPopup();
        document.getElementById('audioInput').click();
    });
    document.getElementById('photoInput').addEventListener('change', e => {
        const file = e.target.files[0];
        if (file) {
            if (file.size > 5 * 1024 * 1024) {
                showToast('Ukuran file terlalu besar! Maksimal Foto 5 MB.', 'error');
            } else {
                sendAttachment(file);
            }
        }
        e.target.value = '';
    });
    document.getElementById('docInput').addEventListener('change', e => {
        const file = e.target.files[0];
        if (file) {
            if (file.size > 10 * 1024 * 1024) {
                showToast('Ukuran file terlalu besar! Maksimal Dokumen 10 MB.', 'error');
            } else {
                sendAttachment(file);
            }
        }
        e.target.value = '';
    });
    document.getElementById('audioInput').addEventListener('change', e => {
        const file = e.target.files[0];
        if (file) {
            if (file.size > 15 * 1024 * 1024) {
                showToast('Ukuran file terlalu besar! Maksimal Audio 15 MB.', 'error');
            } else {
                sendAttachment(file);
            }
        }
        e.target.value = '';
    });

    // Send button
    document.getElementById('sendBtn').addEventListener('click', sendMessage);

    // Mobile back button
    document.getElementById('mobileBackBtn').addEventListener('click', goBackToConvList);

    // Enter to send (Shift+Enter = newline)
    document.getElementById('msgInput').addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            sendMessage();
        }
    });

    // Auto-resize textarea
    document.getElementById('msgInput').addEventListener('input', function() {
        this.style.height = 'auto';
        this.style.height = Math.min(this.scrollHeight, 120) + 'px';
    });

    // Select mode
    document.getElementById('selectModeBtn').addEventListener('click', enterSelectMode);
    document.getElementById('cancelSelectBtn').addEventListener('click', exitSelectMode);
    document.getElementById('deleteSelectedBtn').addEventListener('click', deleteSelectedMessages);

    // Clear chat
    document.getElementById('clearChatBtn').addEventListener('click', () => {
        closeDotsMenu();
        document.getElementById('confirmModal').classList.add('visible');
    });
    document.getElementById('confirmCancelBtn').addEventListener('click', () => {
        document.getElementById('confirmModal').classList.remove('visible');
    });
    document.getElementById('confirmOkBtn').addEventListener('click', async () => {
        document.getElementById('confirmModal').classList.remove('visible');
        await clearChat();
    });

    // View profile
    document.getElementById('viewProfileBtn').addEventListener('click', () => {
        if (activeFriendId) window.location.href = `user_profile.php?id=${activeFriendId}`;
        closeDotsMenu();
    });

    // Mute toggle
    document.getElementById('muteBtn').addEventListener('click', () => {
        isMuted = !isMuted;
        document.getElementById('muteBtnText').textContent = isMuted ? 'Aktifkan Notifikasi' : 'Bisukan Notifikasi';
        document.querySelector('#muteBtn .item-icon i').className = isMuted ? 'fa-solid fa-bell' : 'fa-solid fa-bell-slash';
        showToast(isMuted ? 'Notifikasi dimatikan' : 'Notifikasi diaktifkan', 'info');
        closeDotsMenu();
    });

    // Search in chat
    document.getElementById('searchToggleBtn').addEventListener('click', () => {
        const inline = document.getElementById('chatSearchInline');
        if (inline.classList.contains('visible')) {
            closeSearchBar();
        } else {
            openSearchBar();
        }
    });
    document.getElementById('closeSearchBtn').addEventListener('click', closeSearchBar);
    document.getElementById('msgSearchInput').addEventListener('input', e => runSearch(e.target.value));
    document.getElementById('searchPrevBtn').addEventListener('click', () => {
        if (searchMatches.length === 0) return;
        searchCurrent = (searchCurrent - 1 + searchMatches.length) % searchMatches.length;
        scrollToMatch(searchCurrent);
    });
    document.getElementById('searchNextBtn').addEventListener('click', () => {
        if (searchMatches.length === 0) return;
        searchCurrent = (searchCurrent + 1) % searchMatches.length;
        scrollToMatch(searchCurrent);
    });
    // ESC untuk close search
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') closeSearchBar();
    });

    // Lightbox close
    document.getElementById('lightboxClose').addEventListener('click', () => {
        document.getElementById('lightbox').classList.remove('visible');
    });
    document.getElementById('lightbox').addEventListener('click', e => {
        if (e.target === document.getElementById('lightbox')) {
            document.getElementById('lightbox').classList.remove('visible');
        }
    });

    // Close popups on outside click
    document.addEventListener('click', e => {
        if (!e.target.closest('#dotsBtn') && !e.target.closest('#dotsPopup')) closeDotsMenu();
        if (!e.target.closest('#attachBtn') && !e.target.closest('#attachPopup')) closeAttachPopup();
    });

    // Open chat if INIT_FRIEND set (dari URL ?friend=X)
    if (INIT_FRIEND > 0) {
        // Wait for conv list to load
        setTimeout(async () => {
            const item = document.querySelector(`.conv-item[data-id="${INIT_FRIEND}"]`);
            if (item) {
                item.click();
            } else {
                // Fetch friend info
                try {
                    const res = await fetch(`api_dm.php?action=get_friend_info&friend_id=${INIT_FRIEND}`);
                    const json = await res.json();
                    if (json.status === 'success') {
                        openChat(json.data.id, json.data.username, json.data.avatar);
                    }
                } catch(e) {}
            }
        }, 500);
    }
});
</script>
</body>
</html>
