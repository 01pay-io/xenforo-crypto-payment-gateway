<?php
// Offline: no account, no network.
require __DIR__ . '/../upload/src/addons/OnePay/Payment/lib/OnePayLite.php';
$n = 0;
$ok = function (string $name, bool $c) use (&$n) { if (!$c) { fwrite(STDERR, "FAIL $name\n"); exit(1); } $n++; };
$secret = 'test-secret-not-real'; $now = time();
$body = json_encode(['id' => 'evt_1', 'type' => 'invoice.paid', 'data' => ['order_id' => 'A-1']]);
$sig = function (int $ts) use ($body, $secret) { return 'v1=' . hash_hmac('sha256', $ts . '.' . $body, $secret); };

$ok('a good webhook', OnePay_Lite::verifyWebhook($body, $now, $sig($now), 'evt_1', $secret) !== null);
$ok('a changed body', OnePay_Lite::verifyWebhook($body . ' ', $now, $sig($now), 'evt_1', $secret) === null);
$ok('an old webhook', OnePay_Lite::verifyWebhook($body, $now - 900, $sig($now - 900), 'evt_1', $secret) === null);
$ok('an empty secret', OnePay_Lite::verifyWebhook($body, $now, $sig($now), 'evt_1', '') === null);
$ok('https only', !OnePay_Lite::validBase('http://pay.example.com') && OnePay_Lite::validBase('https://app.01pay.io'));
echo "$n passed\n";
