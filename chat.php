<?php
session_start();
include "config.php";

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$myId = (int)$_SESSION['user_id'];

// Update my online status
$now = time();
$st = $conn->prepare("
    INSERT INTO user_online (user_id, last_activity)
    VALUES (?, ?)
    ON DUPLICATE KEY UPDATE last_activity = VALUES(last_activity)
");
$st->bind_param("ii", $myId, $now);
$st->execute();
$st->close();

// Fetch current user
$st = $conn->prepare("SELECT id, email, username, avatar, color FROM users WHERE id = ? LIMIT 1");
$st->bind_param("i", $myId);
$st->execute();
$me = $st->get_result()->fetch_assoc();
$st->close();

if (!$me) {
    session_destroy();
    header('Location: index.php');
    exit;
}

// Fetch all other users
$st = $conn->prepare("SELECT id, email, username, avatar, color FROM users WHERE id != ? ORDER BY username");
$st->bind_param("i", $myId);

$st->execute();
$others = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

// Active conversation partner
$otherId = isset($_GET['with']) ? (int)$_GET['with'] : ($others[0]['id'] ?? 0);

$other = null;
foreach ($others as $u) {
    if ($u['id'] === $otherId) { $other = $u; break; }
}

if (!$other && !empty($others)) {
    header('Location: chat.php?with=' . $others[0]['id']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GetBack<?= $other ? ' — ' . htmlspecialchars(ucfirst($other['username'])) : '' ?></title>
    <link rel="icon" type="image/png" href="image.png" sizes="32x32">
    <link rel="stylesheet" href="style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Inter:wght@300;400;500&display=swap" rel="stylesheet">
    
</head>
<body class="chat-page">

<div class="sidebar-overlay" onclick="closeSidebar()"></div>

<div class="chat-shell" >
    <!-- Sidebar -->
    <aside class="sidebar">
        <div class="sidebar-brand">
            
            <div class="sidebar-brand-text">
                <span class="sidebar-brand-name">Get</span>
                <span class="sidebar-brand-sub">Back</span>
            </div>
        </div>

        <div class="sidebar-me">
            <div class="avatar me-avatar" style="--avatar-color:<?= htmlspecialchars($me['color']) ?>">
                <?= htmlspecialchars($me['avatar']) ?>
            </div>
            <div class="sidebar-me-info">
                <span class="me-name"><?= htmlspecialchars(ucfirst($me['username'])) ?></span>
                <span class="me-email"><?= htmlspecialchars($me['email']) ?></span>
                <span class="me-status">● Online</span>
            </div>
            <a href="logout.php" class="btn-logout" title="Sign out">⏻</a>
        </div>

        <div class="sidebar-section-label">💬 Conversations</div>

        <?php if (empty($others)): ?>
            <div class="sidebar-empty">No other users yet.<br>Invite someone to join!</div>
        <?php else: ?>
            <?php foreach ($others as $u): ?>
                <a href="chat.php?with=<?= $u['id'] ?>"
                   class="conversation-item <?= $u['id'] == $otherId ? 'active' : '' ?>">
                    <div class="avatar conv-avatar" style="--avatar-color:<?= htmlspecialchars($u['color']) ?>">
                        <?= htmlspecialchars($u['avatar']) ?>
                    </div>
                    <div class="conv-info">
                        <span class="conv-name"><?= htmlspecialchars(ucfirst($u['username'])) ?></span>
                        <span class="conv-preview conv-preview-<?= $u['id'] ?>">Tap to open chat…</span>
                    </div>
                    <span class="conv-badge conv-badge-<?= $u['id'] ?>" style="display:none"></span>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>

       
    </aside>

    <!-- Main chat -->
    <main class="chat-main">
        <?php if ($other): ?>

        <header class="chat-header">
            <div class="chat-header-left">
                <button class="menu-btn" onclick="toggleSidebar()">☰</button>
                <div class="avatar header-avatar" style="--avatar-color:<?= htmlspecialchars($other['color']) ?>">
                    <?= htmlspecialchars($other['avatar']) ?>
                </div>
                <div>
                    <div class="header-name"><?= htmlspecialchars(ucfirst($other['username'])) ?></div>
                    <div class="header-status" id="typing-indicator">
                        <span class="status-dot"></span> Online
                    </div>
                </div>
            </div>
            <div class="chat-header-actions">
                <button class="header-btn" onclick="clearChat()">✕ Clear</button>
            </div>
        </header>

        <div class="chat-welcome-banner">
           
        </div>

        <div class="messages-wrap" id="messages-wrap">
            <div class="messages" id="messages"></div>
        </div>

        <div class="chat-input-bar">
            <div class="input-wrap">
                <textarea id="msg-input"
                          placeholder="Message <?= htmlspecialchars(ucfirst($other['username'])) ?>…"
                          rows="1" maxlength="2000"></textarea>
                <div class="input-actions">
                    <span class="char-counter" id="char-counter">2000</span>
                    <button class="btn-send" id="btn-send" title="Send">
                        <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M22 2L11 13" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M22 2L15 22L11 13L2 9L22 2Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </button>
                </div>
            </div>
        </div>

        <?php else: ?>
        <div class="no-chat-selected">
            <div class="empty-state">
                <div class="empty-icon">💬</div>
                <p>No users to chat with yet.<br>Invite your team or customers to register!</p>
                <a href="https://wa.me/+2348135187143" target="_blank" class="btn-whatsapp">
                    💬 Chat on WhatsApp instead
                </a>
            </div>
        </div>
        <?php endif; ?>
    </main>
</div>


<?php if ($other): ?>
<script>
    const ME            = <?= json_encode($me['id']) ?>;
    const OTHER         = <?= json_encode($other['id']) ?>;
    const ME_DISPLAY    = <?= json_encode(ucfirst($me['username'])) ?>;
    const OTHER_DISPLAY = <?= json_encode(ucfirst($other['username'])) ?>;
    const ME_COLOR      = <?= json_encode($me['color']) ?>;
    const OTHER_COLOR   = <?= json_encode($other['color']) ?>;
    const ME_AVATAR     = <?= json_encode($me['avatar']) ?>;
    const OTHER_AVATAR  = <?= json_encode($other['avatar']) ?>;
</script>
<script src="chat.js"></script>

<?php endif; ?>

</body>
</html>

