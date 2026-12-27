<?php
// PayPal webhook receiver — no user session, called directly by PayPal.
// Register this URL in the PayPal dashboard under Notifications > Webhooks.

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/paypal.php';
require_once __DIR__ . '/../includes/paypal_events.php';

$body = (string) file_get_contents('php://input');

$headers = [
    'PAYPAL-AUTH-ALGO'         => $_SERVER['HTTP_PAYPAL_AUTH_ALGO']         ?? '',
    'PAYPAL-CERT-URL'          => $_SERVER['HTTP_PAYPAL_CERT_URL']           ?? '',
    'PAYPAL-TRANSMISSION-ID'   => $_SERVER['HTTP_PAYPAL_TRANSMISSION_ID']   ?? '',
    'PAYPAL-TRANSMISSION-SIG'  => $_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG']  ?? '',
    'PAYPAL-TRANSMISSION-TIME' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] ?? '',
];

if (!paypal_verify_webhook(PAYPAL_WEBHOOK_ID, $headers, $body)) {
    log_event('warning', 'security', 'PayPal webhook signature verification failed');
    http_response_code(400);
    exit('Invalid signature');
}

$event = json_decode($body, true);

try {
    $applied = handle_paypal_event(is_array($event) ? $event : []);
} catch (Throwable $e) {
    log_event('critical', 'payment', 'PayPal webhook could not be saved — PayPal will send it again', [
        'message' => $e->getMessage(),
    ]);
    http_response_code(500);
    exit('Not processed');
}

http_response_code(200);
echo $applied ? 'OK' : 'Already processed';
