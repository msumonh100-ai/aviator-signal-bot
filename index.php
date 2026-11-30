
<?php
declare(strict_types=1);

/*
 * AVIATOR DEMO SIGNAL BOT
 * PHP 8.1+
 */

$token = getenv('BOT_TOKEN') ?: '';
$adminId = getenv('ADMIN_ID') ?: '';
$masterCode = getenv('MASTER_INVITE_CODE') ?: '';
$secret = getenv('WEBHOOK_SECRET') ?: '';
$dbPath = getenv('DATABASE_PATH') ?: '/var/data/bot.sqlite';

/* HEALTH CHECK */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/health') {
    http_response_code(200);
    exit('OK');
}

/* CONFIGURATION */
if (
    $token === '' ||
    $adminId === '' ||
    $masterCode === '' ||
    $secret === '' ||
    !ctype_digit($adminId)
) {
    http_response_code(503);
    exit('Configuration missing');
}

/* REQUEST SECURITY */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

$providedSecret =
    $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';

if (!hash_equals($secret, $providedSecret)) {
    http_response_code(403);
    exit('Forbidden');
}

/* DATABASE */
try {
    $directory = dirname($dbPath);

    if (!is_dir($directory)) {
        if (!mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Database directory unavailable');
        }
    }

    $db = new PDO('sqlite:' . $dbPath);

    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');

    $db->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY,
            username TEXT,
            active INTEGER DEFAULT 1,
            joined_at TEXT
        );

        CREATE TABLE IF NOT EXISTS signals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            multiplier TEXT,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS settings (
            name TEXT PRIMARY KEY,
            value TEXT
        );

        CREATE INDEX IF NOT EXISTS idx_signals_user
        ON signals(user_id);
    ");

} catch (Throwable $e) {
    error_log('Database error: ' . $e->getMessage());
    http_response_code(503);
    exit('Database unavailable');
}

/* TELEGRAM API */
function api(string $method, array $data = []): array
{
    $token = getenv('BOT_TOKEN') ?: '';

    $ch = curl_init(
        "https://api.telegram.org/bot{$token}/{$method}"
    );

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/x-www-form-urlencoded'
        ]
    ]);

    $result = curl_exec($ch);

    if ($result === false) {
        error_log('Telegram API error: ' . curl_error($ch));
        curl_close($ch);
        return [];
    }

    curl_close($ch);

    return json_decode($result, true) ?: [];
}

/* SEND MESSAGE */
function say(int|string $id, string $message): void
{
    api('sendMessage', [
        'chat_id' => $id,
        'text' => $message,
        'parse_mode' => 'HTML'
    ]);
}

/* SECURITY HELPERS */
function isAdmin(int $id): bool
{
    return (string)$id === (string)getenv('ADMIN_ID');
}

function escapeText(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

/* USER HELPERS */
function findUser(PDO $db, int $id): array|false
{
    $q = $db->prepare(
        "SELECT * FROM users WHERE id = ? LIMIT 1"
    );

    $q->execute([$id]);

    return $q->fetch();
}

function getCode(PDO $db): string
{
    $q = $db->prepare(
        "SELECT value FROM settings WHERE name = 'invite'"
    );

    $q->execute();

    $value = $q->fetchColumn();

    return $value !== false
        ? (string)$value
        : (getenv('MASTER_INVITE_CODE') ?: '');
}

function adminMenu(int|string $chat): void
{
    say($chat,
        "👑 <b>ADMIN PANEL</b>\n\n" .
        "/stats - User statistics\n" .
        "/code - Show invite code\n" .
        "/setcode NEWCODE - Change code\n" .
        "/block ID - Block user\n" .
        "/unblock ID - Unblock user"
    );
}

/* READ UPDATE */
$update = json_decode(
    file_get_contents('php://input'),
    true
) ?: [];

$message = $update['message'] ?? [];

if (!$message) {
    exit('OK');
}

$id = (int)($message['from']['id'] ?? 0);
$chat = $message['chat']['id'] ?? null;

$username = (string)(
    $message['from']['username'] ?? 'Unknown'
);

$text = trim((string)($message['text'] ?? ''));

if ($id <= 0 || $chat === null) {
    exit('OK');
}

/* SUPPORT BOT USERNAME SUFFIX */
$text = preg_replace(
    '/^\/([A-Za-z_]+)@[A-Za-z0-9_]+/',
    '/$1',
    $text
) ?? $text;

/* ADMIN COMMANDS */
if (isAdmin($id)) {

    if ($text === '/admin') {
        adminMenu($chat);
        exit('OK');
    }

    if ($text === '/stats') {

        $total = $db->query(
            "SELECT COUNT(*) FROM users"
        )->fetchColumn();

        $active = $db->query(
            "SELECT COUNT(*) FROM users WHERE active = 1"
        )->fetchColumn();

        $blocked = $db->query(
            "SELECT COUNT(*) FROM users WHERE active = 0"
        )->fetchColumn();

        say($chat,
            "📊 <b>BOT STATISTICS</b>\n\n" .
            "Total Users: {$total}\n" .
            "Active Users: {$active}\n" .
            "Blocked Users: {$blocked}"
        );

        exit('OK');
    }

    if ($text === '/code') {
        say($chat,
            "🔐 Invite Code: <code>" .
            escapeText(getCode($db)) .
            "</code>"
        );

        exit('OK');
    }

    if (preg_match(
        '/^\/setcode\s+([A-Za-z0-9_-]{6,40})$/',
        $text,
        $match
    )) {

        $q = $db->prepare("
            INSERT INTO settings(name, value)
            VALUES('invite', ?)
            ON CONFLICT(name)
            DO UPDATE SET value = excluded.value
        ");

        $q->execute([$match[1]]);

        say($chat, '✅ Invite code updated');

        exit('OK');
    }

    if (preg_match(
        '/^\/(block|unblock)\s+(\d+)$/',
        $text,
        $match
    )) {

        $userId = (int)$match[2];

        if ($userId <= 0) {
            say($chat, '❌ Invalid user ID');
            exit('OK');
        }

        $status = $match[1] === 'block' ? 0 : 1;

        $q = $db->prepare(
            "UPDATE users SET active = ? WHERE id = ?"
        );

        $q->execute([$status, $userId]);

        say($chat,
            $q->rowCount() > 0
                ? '✅ User status updated'
                : '⚠️ User not found'
        );

        exit('OK');
    }
}

/* START / REGISTRATION */
if (preg_match(
    '/^\/start(?:\s+(.+))?$/',
    $text,
    $match
)) {

    if (isAdmin($id)) {
        adminMenu($chat);
        exit('OK');
    }

    $user = findUser($db, $id);

    if ($user !== false) {

        if ((int)$user['active'] === 0) {
            say($chat, '🔒 Your account is blocked.');
            exit('OK');
        }

        say($chat,
            "🎮 <b>Welcome Back!</b>\n\n" .
            "/signal - Demo Signal\n" .
            "/history - Signal History\n" .
            "/help - Help"
        );

        exit('OK');
    }

    $enteredCode = trim($match[1] ?? '');
    $correctCode = getCode($db);

    if (
        $enteredCode === '' ||
        !hash_equals($correctCode, $enteredCode)
    ) {
        say($chat,
            "🔐 <b>Enter Invite Code</b>\n\n" .
            "Send:\n<code>/start YOUR_CODE</code>"
        );

        exit('OK');
    }

    $q = $db->prepare("
        INSERT INTO users(id, username, active, joined_at)
        VALUES(?, ?, 1, ?)
    ");

    $q->execute([
        $id,
        $username,
        date('c')
    ]);

    say($chat,
        "🎉 <b>Registration Successful!</b>\n\n" .
        "Welcome to Aviator Demo Bot.\n\n" .
        "Use /signal to get a demo signal."
    );

    exit('OK');
}

/* ADMIN ACCESS */
if (isAdmin($id)) {
    say($chat, 'Use /admin to open Admin Panel.');
    exit('OK');
}

/* USER ACCESS */
$user = findUser($db, $id);

if ($user === false) {
    say($chat, '🔒 Access denied. Use /start with your invite code.');
    exit('OK');
}

if ((int)$user['active'] !== 1) {
    say($chat, '🔒 Your account is blocked.');
    exit('OK');
}

/* DEMO SIGNAL */
if ($text === '/signal') {

    $values = [
        '1.20x',
        '1.35x',
        '1.50x',
        '1.75x',
        '2.00x'
    ];

    $value = $values[random_int(0, count($values) - 1)];

    $q = $db->prepare("
        INSERT INTO signals(user_id, multiplier, created_at)
        VALUES(?, ?, ?)
    ");

    $q->execute([
        $id,
        $value,
        date('c')
    ]);

    say($chat,
        "🚀 <b>AVIATOR DEMO SIGNAL</b>\n\n" .
        "Multiplier: <b>{$value}</b>\n\n" .
        "⚠️ Random demo only.\n" .
        "This is not a prediction of actual game results."
    );

    exit('OK');
}

/* HISTORY */
if ($text === '/history') {

    $q = $db->prepare("
        SELECT multiplier, created_at
        FROM signals
        WHERE user_id = ?
        ORDER BY id DESC
        LIMIT 10
    ");

    $q->execute([$id]);

    $rows = $q->fetchAll();

    if (!$rows) {
        say($chat, '📊 No demo signal history found.');
        exit('OK');
    }

    $out = "📊 <b>DEMO SIGNAL HISTORY</b>\n\n";

    foreach ($rows as $row) {
        $out .=
            escapeText((string)$row['multiplier']) .
            ' - ' .
            escapeText((string)$row['created_at']) .
            "\n";
    }

    say($chat, $out);
    exit('OK');
}

/* USER ID */
if ($text === '/id') {
    say($chat, "Your Telegram ID: <code>{$id}</code>");
    exit('OK');
}

/* HELP */
if ($text === '/help') {

    say($chat,
        "📚 <b>BOT COMMANDS</b>\n\n" .
        "/signal - Demo Signal\n" .
        "/history - Signal History\n" .
        "/id - Your Telegram ID\n" .
        "/help - Help"
    );

    exit('OK');
}

say($chat, 'Unknown command. Use /help');

echo 'OK';
