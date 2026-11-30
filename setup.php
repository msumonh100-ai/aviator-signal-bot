

<?php
declare(strict_types=1);

header('Content-Type: application/json');

$token = getenv('BOT_TOKEN') ?: '';
$secret = getenv('WEBHOOK_SECRET') ?: '';
$setupKey = getenv('SETUP_KEY') ?: '';

$provided = $_GET['key'] ?? '';

if (!$token || !$secret || !$setupKey ||
    !hash_equals($setupKey, $provided)) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Forbidden']));
}

$url = 'https://aviator-signal-bot-c7k3.onrender.com/';

$ch = curl_init("https://api.telegram.org/bot{$token}/setWebhook");

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'url' => $url,
        'secret_token' => $secret
    ]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20
]);

$result = curl_exec($ch);
$error = curl_error($ch);
curl_close($ch);

if ($result === false) {
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => $error]));
}

echo $result;
