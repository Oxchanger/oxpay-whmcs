<?php
/**
 * OxPay Crypto Payment Gateway Callback Handler for WHMCS 8.x
 *
 * Verifies HMAC-SHA256 webhook signatures and processes OxPay invoice events
 * idempotently using WHMCS native callback helpers.
 *
 * @package   OxPay\WHMCS
 * @author    OxWallet / OxLabs <https://oxwallet.app/oxpay>
 * @license   MIT
 * @version   1.0.0
 * @link      https://github.com/Oxchanger/oxpay-whmcs
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../oxpay.php';

header('Content-Type: application/json; charset=utf-8');

$gatewayModuleName = 'oxpay';
$gatewayParams     = getGatewayVariables($gatewayModuleName);

if (empty($gatewayParams['type'])) {
    http_response_code(403);
    echo json_encode(array('ok' => false, 'error' => 'Module not activated'));
    exit;
}

$rawBody   = file_get_contents('php://input');
if ($rawBody === false) {
    $rawBody = '';
}

$eventHeader = isset($_SERVER['HTTP_X_OXPAY_EVENT']) ? trim((string) $_SERVER['HTTP_X_OXPAY_EVENT']) : '';
$timestamp   = isset($_SERVER['HTTP_X_OXPAY_TIMESTAMP']) ? trim((string) $_SERVER['HTTP_X_OXPAY_TIMESTAMP']) : '';
$signature   = isset($_SERVER['HTTP_X_OXPAY_SIGNATURE']) ? trim((string) $_SERVER['HTTP_X_OXPAY_SIGNATURE']) : '';

$webhookSecret = isset($gatewayParams['webhookSecret']) ? trim((string) $gatewayParams['webhookSecret']) : '';

if ($webhookSecret === '') {
    http_response_code(401);
    echo json_encode(array('ok' => false, 'error' => 'Webhook secret is not configured'));
    exit;
}

$expectedSignature = hash_hmac('sha256', $timestamp . '.' . $rawBody, $webhookSecret);
if ($signature === '' || !hash_equals($expectedSignature, $signature)) {
    logTransaction($gatewayParams['name'], array(
        'error'     => 'Invalid HMAC-SHA256 signature',
        'timestamp' => $timestamp,
        'event'     => $eventHeader,
    ), 'Signature Verification Failed');
    http_response_code(401);
    echo json_encode(array('ok' => false, 'error' => 'Invalid HMAC signature'));
    exit;
}

$data = json_decode($rawBody, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(array('ok' => false, 'error' => 'Invalid JSON payload'));
    exit;
}

$event = $eventHeader !== '' ? $eventHeader : (isset($data['event']) ? trim((string) $data['event']) : '');

if ($event === 'webhook.test') {
    http_response_code(200);
    echo json_encode(array(
        'ok'      => true,
        'message' => 'OxPay WHMCS webhook verified',
    ));
    exit;
}

$invoice = isset($data['invoice']) && is_array($data['invoice']) ? $data['invoice'] : array();

$rawOrderId = '';
if (!empty($invoice['externalOrderId'])) {
    $rawOrderId = (string) $invoice['externalOrderId'];
} elseif (!empty($invoice['orderId'])) {
    $rawOrderId = (string) $invoice['orderId'];
}

$invoiceId = (int) $rawOrderId;
if ($invoiceId <= 0) {
    http_response_code(400);
    echo json_encode(array('ok' => false, 'error' => 'Missing or invalid invoice ID'));
    exit;
}

$invoiceId = checkCbInvoiceID($invoiceId, $gatewayParams['name']);

$status      = isset($invoice['status']) ? strtoupper(trim((string) $invoice['status'])) : '';
$invoiceCode = isset($invoice['invoiceCode']) ? trim((string) $invoice['invoiceCode']) : '';
$txHash      = isset($invoice['txHash']) ? trim((string) $invoice['txHash']) : '';
$transactionId = $txHash !== '' ? $txHash : $invoiceCode;

$paymentAmount = 0.0;
if (isset($invoice['fiatAmount']) && is_numeric($invoice['fiatAmount'])) {
    $paymentAmount = (float) $invoice['fiatAmount'];
} elseif (isset($invoice['amount']) && is_numeric($invoice['amount'])) {
    $paymentAmount = (float) $invoice['amount'];
}

$logData = array(
    'event'          => $event,
    'invoiceId'      => $invoiceId,
    'invoiceCode'    => $invoiceCode,
    'status'         => $status,
    'txHash'         => $txHash,
    'amount'         => $paymentAmount,
    'currency'       => isset($invoice['currency']) ? (string) $invoice['currency'] : '',
    'symbol'         => isset($invoice['symbol']) ? (string) $invoice['symbol'] : '',
    'receivedCrypto' => isset($invoice['receivedCrypto']) ? (string) $invoice['receivedCrypto'] : '',
);

if ($status === 'PAID' || $status === 'OVERPAID') {
    if ($transactionId === '') {
        http_response_code(400);
        echo json_encode(array('ok' => false, 'error' => 'Missing transaction identifier'));
        exit;
    }

    // Prevents duplicate payment recording (idempotency guard).
    checkCbTransID($transactionId);

    addInvoicePayment(
        $invoiceId,
        $transactionId,
        $paymentAmount,
        0.0,
        $gatewayModuleName
    );

    logTransaction($gatewayParams['name'], $logData, 'Successful (' . $status . ')');
} elseif ($status === 'PARTIALLY_PAID') {
    logTransaction($gatewayParams['name'], $logData, 'Partially Paid');
} elseif ($status === 'EXPIRED' || $status === 'FAILED') {
    logTransaction($gatewayParams['name'], $logData, $status === 'EXPIRED' ? 'Expired' : 'Failed');
} else {
    logTransaction($gatewayParams['name'], $logData, 'Unhandled Status (' . $status . ')');
}

http_response_code(200);
echo json_encode(array('ok' => true));
exit;
