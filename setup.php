
<?php
$token = getenv('BOT_TOKEN') ?: '';
$secret = getenv('WEBHOOK_SECRET') ?: '';
$setupKey = getenv('SETUP_KEY') ?: '';
$provided = $_GET['key'] ?? '';

if (!$token || !$secret || !$setupKey ||
    !hash_equals($setupKey, $provided)) {
    exit('Forbidden: Check setup key and environment variables');
}

$ch = curl_init("https://api.telegram.org/bot".$token."/setWebhook");

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => [
        'url' => 'https://aviator-signal-bot-c7k3.onrender.com/',
        'secret_token' => $secret
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20
]);

$result = curl_exec($ch);

if ($result === false) {
    exit('Telegram connection error');
}

curl_close($ch);
echo $result;
