<?php
session_start();
include "config.php";

if (isset($_SESSION['user_id'])) {
    header('Location: chat.php');
    exit;
}

$mode   = $_POST['mode'] ?? ($_GET['mode'] ?? 'login');
$errors = [];
$ok     = '';

// ── Helpers ───────────────────────────────────────────────────────────────────

function user_color(int $id): string {
    $palette = ['#e8a87c','#85c1e9','#a8e6cf','#f9ca8e','#c3aed6','#f8a5c2','#63cdda','#f7d794'];
    return $palette[$id % count($palette)];
}

function user_avatar(string $name): string {
    $parts = array_values(array_filter(preg_split('/[\s@._-]+/', trim($name))));
    if (count($parts) >= 2)
        return strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
    return strtoupper(mb_substr($parts[0] ?? '?', 0, 2));
}

// ── Register ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mode === 'register') {
    global $conn;

    $email    = strtolower(trim($_POST['email']    ?? ''));
    $username = strtolower(trim($_POST['username'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm']  ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
        $errors[] = 'Please enter a valid email address.';
    if (!preg_match('/^[a-z0-9_]{3,20}$/', $username))
        $errors[] = 'Username must be 3–20 characters (letters, numbers, underscore).';
    if (strlen($password) < 6)
        $errors[] = 'Password must be at least 6 characters.';
    if ($password !== $confirm)
        $errors[] = 'Passwords do not match.';

    if (empty($errors)) {
        // Check email uniqueness
        $st = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $st->bind_param("s", $email);
        $st->execute();
        $st->store_result();
        if ($st->num_rows > 0) $errors[] = 'That email is already registered.';
        $st->close();
    }

    if (empty($errors)) {
        // Check username uniqueness
        $st = $conn->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $st->bind_param("s", $username);
        $st->execute();
        $st->store_result();
        if ($st->num_rows > 0) $errors[] = 'That username is already taken.';
        $st->close();
    }

    if (empty($errors)) {
        $hash   = password_hash($password, PASSWORD_BCRYPT);
        $avatar = user_avatar($username);

        $st = $conn->prepare("INSERT INTO users (email, username, password, avatar, color) VALUES (?, ?, ?, ?, '')");
        $st->bind_param("ssss", $email, $username, $hash, $avatar);
        $st->execute();
        $newId = (int)$conn->insert_id;
        $st->close();

        // Assign colour now we have the id
        $color = user_color($newId);
        $st = $conn->prepare("UPDATE users SET color = ? WHERE id = ?");
        $st->bind_param("si", $color, $newId);
        $st->execute();
        $st->close();

        $ok   = 'Account created! You can now sign in.';
        $mode = 'login';
    }
}

// ── Login ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mode === 'login') {
    global $conn;

    $email    = strtolower(trim($_POST['email']    ?? ''));
    $password = $_POST['password'] ?? '';

    $st = $conn->prepare("SELECT id, password FROM users WHERE email = ? LIMIT 1");
    $st->bind_param("s", $email);
    $st->execute();
    $st->bind_result($userId, $hash);
    $found = $st->fetch();
    $st->close();

    if (!$found || !password_verify($password, $hash)) {
        $errors[] = 'Invalid email or password.';
    } else {
        $_SESSION['user_id'] = $userId;
        header('Location: chat.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" href="image.png" sizes="32x32">
    <title>GetBack — <?= $mode === 'register' ? 'Create Account' : 'Sign In' ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&family=Inter:wght@300;400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <link rel="manifest" href="manifest.json">
</head>
<body class="login-page">
    <div class="login-bg"></div>

    <div class="login-container">

        <div class="login-brand">
            
        </div>
        

        <div class="login-card">

            <div class="auth-tabs">
                <a href="?mode=login"    class="auth-tab <?= $mode === 'login'    ? 'active' : '' ?>">Sign In</a>
                <a href="?mode=register" class="auth-tab <?= $mode === 'register' ? 'active' : '' ?>">Create Account</a>
            </div>

            <?php if ($errors): ?>
                <div class="error-msg">
                    <?php foreach ($errors as $e): ?>
                        <div>⚠ <?= htmlspecialchars($e) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($ok): ?>
                <div class="success-msg">✓ <?= htmlspecialchars($ok) ?></div>
            <?php endif; ?>

            <?php if ($mode === 'login'): ?>
            <form method="POST" action="?mode=login" class="login-form">
                <input type="hidden" name="mode" value="login">
                <div class="field-group">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email"
                           placeholder="you@example.com"
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                           autocomplete="email" required>
                </div>
                <div class="field-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password"
                           placeholder="••••••••" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn-login">Sign In →</button>
            </form>

            <?php else: ?>
            <form method="POST" action="?mode=register" class="login-form">
                <input type="hidden" name="mode" value="register">
                <div class="field-group">
                    <label for="email">Email address</label>
                    <input type="email" id="email" name="email"
                           placeholder="you@example.com"
                           value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                           autocomplete="email" required>
                </div>
                <div class="field-group">
                    <label for="username">Username <span class="label-hint">3–20 chars, a–z 0–9 _</span></label>
                    <input type="text" id="username" name="username"
                           placeholder="coolname42"
                           value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                           autocomplete="username"
                           pattern="[a-zA-Z0-9_]{3,20}" required>
                </div>
                <div class="field-group">
                    <label for="password">Password <span class="label-hint">min 6 chars</span></label>
                    <input type="password" id="password" name="password"
                           placeholder="••••••••" autocomplete="new-password" required>
                </div>
                <div class="field-group">
                    <label for="confirm">Confirm password</label>
                    <input type="password" id="confirm" name="confirm"
                           placeholder="••••••••" autocomplete="new-password" required>
                </div>
                <button type="submit" class="btn-login">Create Account →</button>
            </form>
            <?php endif; ?>

            
        </div>

        
    </div>
    <script>
if ('serviceWorker' in navigator) {
  navigator.serviceWorker.register('/service-worker.js')
    .then(() => console.log("Service Worker Registered"));
}
</script>
</body>
</html>