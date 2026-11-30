
<?php
declare(strict_types=1);

$token = getenv('BOT_TOKEN') ?: '';
$adminId = getenv('ADMIN_ID') ?: '';
$masterCode = getenv('MASTER_INVITE_CODE') ?: '71223105507';
$secret = getenv('WEBHOOK_SECRET') ?: '';
$dbPath = getenv('DATABASE_PATH') ?: '/var/data/bot.sqlite';

if (($_SERVER['REQUEST_URI'] ?? '/') === '/health') {
    http_response_code(200);
    exit('OK');
}

if (!$token || !$adminId || !$secret) {
    http_response_code(503);
    exit('Configuration missing');
}

if (($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '') !== $secret) {
    http_response_code(403);
    exit('Forbidden');
}

if (!is_dir(dirname($dbPath))) {
    mkdir(dirname($dbPath), 0775, true);
}

$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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
");

function api(string $method, array $data = []): array {
    $token = getenv('BOT_TOKEN');
    $ch = curl_init("https://api.telegram.org/bot{$token}/{$method}");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $data,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20
    ]);
    $result = curl_exec($ch);
    curl_close($ch);
    return json_decode($result ?: '{}', true) ?: [];
}

function say(int|string $id, string $message): void {
    api('sendMessage', [
        'chat_id' => $id,
        'text' => $message,
        'parse_mode' => 'HTML'
    ]);
}

function isAdmin(int $id): bool {
    return (string)$id === (string)getenv('ADMIN_ID');
}

function getCode(PDO $db, string $default): string {
    $q = $db->prepare("SELECT value FROM settings WHERE name='invite'");
    $q->execute();
    return $q->fetchColumn() ?: $default;
}

function activeUser(PDO $db, int $id): bool {
    $q = $db->prepare("SELECT active FROM users WHERE id=?");
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row && (int)$row['active'] === 1;
}

$update = json_decode(file_get_contents('php://input'), true) ?: [];
$m = $update['message'] ?? [];
if (!$m) exit('OK');

$id = (int)($m['from']['id'] ?? 0);
$chat = $m['chat']['id'] ?? 0;
$name = $m['from']['username'] ?? 'Unknown';
$t = trim($m['text'] ?? '');

if (!$id || !$chat) exit('OK');

/* ADMIN PANEL */

if (isAdmin($id)) {
    if ($t === '/admin') {
        say($chat, "👑 ADMIN PANEL\n/stats\n/code\n/setcode NEWCODE\n/block ID\n/unblock ID");
        exit('OK');
    }

    if ($t === '/stats') {
        $total = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $active = $db->query("SELECT COUNT(*) FROM users WHERE active=1")->fetchColumn();
        say($chat, "📊 Total: $total\nActive: $active");
        exit('OK');
    }

    if ($t === '/code') {
        say($chat, "Master Code: <code>" .
            htmlspecialchars(getCode($db, $masterCode), ENT_QUOTES, 'UTF-8') .
            "</code>");
        exit('OK');
    }

    if (preg_match('/^\/setcode\s+([A-Za-z0-9_-]{6,40})$/', $t, $x)) {
        $q = $db->prepare("
        INSERT INTO settings(name,value) VALUES('invite',?)
        ON CONFLICT(name) DO UPDATE SET value=excluded.value
        ");
        $q->execute([$x[1]]);
        say($chat, '✅ Invite code changed');
        exit('OK');
    }

    if (preg_match('/^\/(block|unblock)\s+(\d+)$/', $t, $x)) {
        $q = $db->prepare("UPDATE users SET active=? WHERE id=?");
        $q->execute([$x[1] === 'block' ? 0 : 1, (int)$x[2]]);
        say($chat, '✅ User status updated');
        exit('OK');
    }
}

/* REGISTRATION */

if (preg_match('/^\/start(?:\s+(.+))?$/', $t, $x)) {
    if (activeUser($db, $id)) {
        say($chat, "🎮 Welcome!\n/signal\n/history\n/help");
        exit('OK');
    }

    $entered = trim($x[1] ?? '');

    if (!hash_equals(getCode($db, $masterCode), $entered)) {
        say($chat, "🔐 Enter your invite code:\n<code>/start YOUR_CODE</code>");
        exit('OK');
    }

    $q = $db->prepare("
    INSERT OR REPLACE INTO users(id,username,active,joined_at)
    VALUES(?,?,1,?)
    ");
    $q->execute([$id, $name, date('c')]);

    say($chat, "🎉 Registration successful!\nUse /signal for a demo.");
    exit('OK');
}

/* ACCESS */

if (!activeUser($db, $id)) {
    say($chat, '🔒 Access denied. Use your invite code with /start.');
    exit('OK');
}

/* DEMO SIGNAL */

if ($t === '/signal') {
    $values = ['1.20x', '1.35x', '1.50x', '1.75x', '2.00x'];
    $value = $values[random_int(0, count($values)-1)];

    $q = $db->prepare(
        "INSERT INTO signals(user_id,multiplier,created_at) VALUES(?,?,?)"
    );
    $q->execute([$id, $value, date('c')]);

    say($chat,
        "🚀 AVIATOR DEMO SIGNAL\n\n".
        "Multiplier: <b>$value</b>\n\n".
        "⚠️ Random demo only. Not a prediction of actual results."
    );
    exit('OK');
}

/* HISTORY */

if ($t === '/history') {
    $q = $db->prepare(
        "SELECT multiplier,created_at FROM signals WHERE user_id=? ORDER BY id DESC LIMIT 10"
    );
    $q->execute([$id]);

    $out = "📊 DEMO HISTORY\n\n";
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out .= htmlspecialchars($r['multiplier']) .
            " - " . htmlspecialchars($r['created_at']) . "\n";
    }
    say($chat, $out);
    exit('OK');
}

if ($t === '/help') {
    say($chat, "/signal - Demo Signal\n/history - History\n/help - Help");
}

echo 'OK';

