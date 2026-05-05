<?php
/**
 * db.php — MySQL helpers using PDO
 * Relies on $host, $username, $password, $dbname already set in config.php
 */

function get_db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    // Pull the variables set in config.php into this scope
    global $host, $username, $password, $dbname;

    $dsn = "mysql:host={$host};dbname={$dbname};charset=utf8mb4";

    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // ── Auto-create tables if they don't exist ────────────────────────────────

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
            email      VARCHAR(255)  NOT NULL,
            username   VARCHAR(20)   NOT NULL,
            password   VARCHAR(255)  NOT NULL,
            avatar     VARCHAR(4)    NOT NULL DEFAULT '',
            color      VARCHAR(10)   NOT NULL DEFAULT '#85c1e9',
            created_at INT UNSIGNED  NOT NULL DEFAULT (UNIX_TIMESTAMP()),
            PRIMARY KEY (id),
            UNIQUE KEY uq_email    (email),
            UNIQUE KEY uq_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS messages (
            id          VARCHAR(32)  NOT NULL,
            from_user   INT UNSIGNED NOT NULL,
            to_user     INT UNSIGNED NOT NULL,
            text        TEXT         NOT NULL,
            is_read     TINYINT(1)   NOT NULL DEFAULT 0,
            created_at  INT UNSIGNED NOT NULL DEFAULT (UNIX_TIMESTAMP()),
            PRIMARY KEY (id),
            KEY idx_conversation (from_user, to_user, created_at),
            CONSTRAINT fk_msg_from FOREIGN KEY (from_user) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_msg_to   FOREIGN KEY (to_user)   REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS typing (
            user_id    INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL DEFAULT (UNIX_TIMESTAMP()),
            PRIMARY KEY (user_id),
            CONSTRAINT fk_typing_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    return $pdo;
}

// ── User helpers ──────────────────────────────────────────────────────────────

function find_user_by_email(string $email): ?array {
    $st = get_db()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $st->execute([strtolower(trim($email))]);
    return $st->fetch() ?: null;
}

function find_user_by_id(int $id): ?array {
    $st = get_db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function find_user_by_username(string $username): ?array {
    $st = get_db()->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $st->execute([strtolower(trim($username))]);
    return $st->fetch() ?: null;
}

/** Return all users except $excludeId */
function get_other_users(int $excludeId): array {
    $st = get_db()->prepare(
        'SELECT id, email, username, avatar, color FROM users WHERE id != ? ORDER BY username'
    );
    $st->execute([$excludeId]);
    return $st->fetchAll();
}

/** Pick a deterministic colour from a palette based on user id */
function user_color(int $id): string {
    $palette = ['#e8a87c','#85c1e9','#a8e6cf','#f9ca8e','#c3aed6','#f8a5c2','#63cdda','#f7d794'];
    return $palette[$id % count($palette)];
}

/** Generate initials avatar text from a username */
function user_avatar(string $name): string {
    $parts = array_values(array_filter(preg_split('/[\s@._-]+/', trim($name))));
    if (count($parts) >= 2) {
        return strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
    }
    return strtoupper(mb_substr($parts[0] ?? '?', 0, 2));
}

// ── Message helpers ───────────────────────────────────────────────────────────

function get_messages(int $userA, int $userB, int $since = 0, int $limit = 200): array {
    $st = get_db()->prepare("
        SELECT
            m.id,
            m.from_user  AS `from`,
            m.to_user    AS `to`,
            m.text,
            m.is_read    AS `read`,
            m.created_at AS `timestamp`
        FROM messages m
        WHERE ((m.from_user = :a AND m.to_user = :b)
            OR (m.from_user = :b AND m.to_user = :a))
          AND m.created_at > :since
        ORDER BY m.created_at ASC, m.id ASC
        LIMIT :lim
    ");
    $st->bindValue(':a',     $userA, PDO::PARAM_INT);
    $st->bindValue(':b',     $userB, PDO::PARAM_INT);
    $st->bindValue(':since', $since, PDO::PARAM_INT);
    $st->bindValue(':lim',   $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

function save_message(string $id, int $from, int $to, string $text): array {
    $db = get_db();

    $db->prepare("
        INSERT INTO messages (id, from_user, to_user, text, created_at)
        VALUES (?, ?, ?, ?, UNIX_TIMESTAMP())
    ")->execute([$id, $from, $to, $text]);

    $st = $db->prepare("
        SELECT id, from_user AS `from`, to_user AS `to`,
               text, is_read AS `read`, created_at AS `timestamp`
        FROM messages WHERE id = ?
    ");
    $st->execute([$id]);
    return $st->fetch();
}

function mark_read(int $fromUser, int $toUser): void {
    get_db()->prepare("
        UPDATE messages
        SET    is_read = 1
        WHERE  from_user = ? AND to_user = ? AND is_read = 0
    ")->execute([$fromUser, $toUser]);
}

function clear_messages(int $userA, int $userB): void {
    get_db()->prepare("
        DELETE FROM messages
        WHERE (from_user = :a AND to_user = :b)
           OR (from_user = :b AND to_user = :a)
    ")->execute([':a' => $userA, ':b' => $userB]);
}

// ── Typing helpers ────────────────────────────────────────────────────────────

function set_typing(int $userId): void {
    get_db()->prepare("
        INSERT INTO typing (user_id, updated_at)
        VALUES (?, UNIX_TIMESTAMP())
        ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()
    ")->execute([$userId]);
}

function is_typing(int $userId): bool {
    $st = get_db()->prepare('SELECT updated_at FROM typing WHERE user_id = ?');
    $st->execute([$userId]);
    $row = $st->fetch();
    if (!$row) return false;
    return (time() - (int)$row['updated_at']) < 4;
}