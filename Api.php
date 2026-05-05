<?php
session_start();
include "config.php";

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$myId    = (int)$_SESSION['user_id'];
$action  = $_GET['action'] ?? 'poll';
$otherId = isset($_GET['with']) ? (int)$_GET['with'] : 0;

if (!$otherId && $action !== 'users') {
    http_response_code(400);
    echo json_encode(['error' => 'Missing ?with= parameter']);
    exit;
}

// ── Helper: fetch a single message row by id ──────────────────────────────────
function fetch_message(mysqli $conn, string $id): array {
    $st = $conn->prepare("
        SELECT id, from_user AS `from`, to_user AS `to`,
               text, is_read AS `read`, created_at AS timestamp
        FROM   messages WHERE id = ? LIMIT 1
    ");
    $st->bind_param("s", $id);
    $st->execute();
    return $st->get_result()->fetch_assoc();
}

// ── Helper: user is online if last_seen within 20 seconds ────────────────────
function is_online(mysqli $conn, int $userId): bool {
    $st = $conn->prepare("SELECT last_seen FROM users WHERE id = ? LIMIT 1");
    $st->bind_param("i", $userId);
    $st->execute();
    $st->bind_result($lastSeen);
    $st->fetch();
    $st->close();
    return (time() - (int)$lastSeen) < 20;
}

// ── Update my own last_seen on every request ──────────────────────────────────
$now = time();
$st  = $conn->prepare("UPDATE users SET last_seen = ? WHERE id = ?");
$st->bind_param("ii", $now, $myId);
$st->execute();
$st->close();

// ═════════════════════════════════════════════════════════════════════════════

switch ($action) {

    // ── Send ─────────────────────────────────────────────────────────────────
    case 'send':
        $body = json_decode(file_get_contents('php://input'), true);
        $text = trim($body['text'] ?? '');

        if ($text === '' || mb_strlen($text) > 2000) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid message']);
            exit;
        }

        $id = uniqid('', true);
        $ts = time();

        $st = $conn->prepare("
            INSERT INTO messages (id, from_user, to_user, text, created_at)
            VALUES (?, ?, ?, ?, ?)
        ");
        $st->bind_param("siisi", $id, $myId, $otherId, $text, $ts);
        $st->execute();
        $st->close();

        echo json_encode(['ok' => true, 'message' => fetch_message($conn, $id)]);
        break;

    // ── Poll ─────────────────────────────────────────────────────────────────
    case 'poll':
        $since = (int)($_GET['since'] ?? 0);

        // Mark messages FROM other TO me as read
        $st = $conn->prepare("
            UPDATE messages SET is_read = 1
            WHERE  from_user = ? AND to_user = ? AND is_read = 0
        ");
        $st->bind_param("ii", $otherId, $myId);
        $st->execute();
        $st->close();

        // Fetch new messages since last poll
        $st = $conn->prepare("
            SELECT id, from_user AS `from`, to_user AS `to`,
                   text, is_read AS `read`, created_at AS timestamp
            FROM   messages
            WHERE  ((from_user = ? AND to_user = ?)
                OR  (from_user = ? AND to_user = ?))
              AND  created_at > ?
            ORDER  BY created_at ASC, id ASC
            LIMIT  200
        ");
        $st->bind_param("iiiii", $myId, $otherId, $otherId, $myId, $since);
        $st->execute();
        $messages = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();

        // Re-fetch read status of MY sent messages
        // (so the sender sees ✓✓ only after the other user has actually read)
        $st = $conn->prepare("
            SELECT id, is_read AS `read`
            FROM   messages
            WHERE  from_user = ? AND to_user = ?
            ORDER  BY created_at ASC
        ");
        $st->bind_param("ii", $myId, $otherId);
        $st->execute();
        $myReadStatuses = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();

        // Typing indicator
        $otherTyping = false;
        $st = $conn->prepare("SELECT updated_at FROM typing WHERE user_id = ? LIMIT 1");
        $st->bind_param("i", $otherId);
        $st->execute();
        $st->bind_result($updatedAt);
        if ($st->fetch()) {
            $otherTyping = (time() - (int)$updatedAt) < 4;
        }
        $st->close();

        // Real online status — online if last_seen within 20 seconds
        $otherOnline = is_online($conn, $otherId);

        echo json_encode([
            'messages'      => $messages,
            'readStatuses'  => $myReadStatuses,   // [{id, read}, ...]
            'otherTyping'   => $otherTyping,
            'otherOnline'   => $otherOnline,
            'serverTime'    => time(),
        ]);
        break;

    // ── History ──────────────────────────────────────────────────────────────
    case 'history':
        // Mark incoming as read
        $st = $conn->prepare("
            UPDATE messages SET is_read = 1
            WHERE  from_user = ? AND to_user = ? AND is_read = 0
        ");
        $st->bind_param("ii", $otherId, $myId);
        $st->execute();
        $st->close();

        $st = $conn->prepare("
            SELECT id, from_user AS `from`, to_user AS `to`,
                   text, is_read AS `read`, created_at AS timestamp
            FROM   messages
            WHERE  (from_user = ? AND to_user = ?)
                OR (from_user = ? AND to_user = ?)
            ORDER  BY created_at ASC, id ASC
            LIMIT  200
        ");
        $st->bind_param("iiii", $myId, $otherId, $otherId, $myId);
        $st->execute();
        $messages = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();

        // Real online status on load
        $otherOnline = is_online($conn, $otherId);

        echo json_encode([
            'messages'    => $messages,
            'otherOnline' => $otherOnline,
        ]);
        break;

    // ── Typing ───────────────────────────────────────────────────────────────
    case 'typing':
        $ts = time();
        $st = $conn->prepare("
            INSERT INTO typing (user_id, updated_at)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)
        ");
        $st->bind_param("ii", $myId, $ts);
        $st->execute();
        $st->close();

        echo json_encode(['ok' => true]);
        break;

    // ── Clear ────────────────────────────────────────────────────────────────
    case 'clear':
        $st = $conn->prepare("
            DELETE FROM messages
            WHERE (from_user = ? AND to_user = ?)
               OR (from_user = ? AND to_user = ?)
        ");
        $st->bind_param("iiii", $myId, $otherId, $otherId, $myId);
        $st->execute();
        $st->close();

        echo json_encode(['ok' => true]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
}