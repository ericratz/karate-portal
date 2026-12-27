<?php
// A stand-in for PayPal's API, run by PayPalApiTest with PHP's built-in server.
// The answers come from the JSON file named in PAYPAL_STUB_STATE.

$file  = (string)getenv('PAYPAL_STUB_STATE');
$state = json_decode((string)@file_get_contents($file), true) ?: [];
$path  = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$post  = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

function answer(int $status, ?array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    if ($body !== null) echo json_encode($body);
    exit;
}

if ($path === '/v1/oauth2/token') answer(200, ['access_token' => 'stub']);
if ($path === '/v1/notifications/verify-webhook-signature') answer(200, ['verification_status' => 'SUCCESS']);

if ($post && $path === '/v1/billing/subscriptions') {
    answer(201, ['id' => $state['new_subscription'], 'links' => [['rel' => 'approve', 'href' => 'https://paypal.test/approve']]]);
}
if (preg_match('#^/v1/billing/subscriptions/([^/]+)(/cancel)?$#', $path, $m)) {
    $status = $state['subscriptions'][$m[1]] ?? null;
    if ($status === null) answer(404, ['name' => 'RESOURCE_NOT_FOUND']);
    if (!isset($m[2])) answer(200, ['id' => $m[1], 'status' => $status]);
    if ($status !== 'ACTIVE' || !empty($state['refuse_cancel'])) answer(422, ['name' => 'UNPROCESSABLE_ENTITY']);
    $state['subscriptions'][$m[1]] = 'CANCELLED';
    file_put_contents($file, (string)json_encode($state));
    answer(204, null);
}
if ($post && $path === '/v2/checkout/orders') answer(201, ['id' => 'ORDER-1']);
if (preg_match('#^/v2/checkout/orders/[^/]+(/capture)?$#', $path, $m)) {
    if (isset($m[1]) && !empty($state['lose_capture_answer'])) { echo 'gateway trouble'; exit; }
    if (isset($m[1]) && !empty($state['already_captured'])) {
        answer(422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]]);
    }
    answer(200, $state['order']);
}
answer(404, ['name' => 'NOT_FOUND']);
