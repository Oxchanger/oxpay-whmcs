<?php
/**
 * OxPay Crypto Payment Gateway Module for WHMCS 8.x
 *
 * Accept USDT (TRC-20, TON, BEP-20, Polygon, Arbitrum, ERC-20), USDC, TON, SOL,
 * BTC, and more via OxPay (Non-Custodial Direct Wallet or Custodial Vault).
 *
 * @package   OxPay\WHMCS
 * @author    OxWallet / OxLabs <https://oxwallet.app/oxpay>
 * @license   MIT
 * @version   1.0.0
 * @link      https://github.com/Oxchanger/oxpay-whmcs
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

define('OXPAY_WHMCS_PLUGIN_VERSION', '1.0.0');

/**
 * Define module related meta data.
 *
 * @return array
 */
function oxpay_MetaData()
{
    return array(
        'DisplayName'                 => 'OxPay Crypto Payment Gateway',
        'APIVersion'                  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage'            => false,
    );
}

/**
 * Define gateway configuration options.
 *
 * @return array
 */
function oxpay_config()
{
    return array(
        'FriendlyName' => array(
            'Type'  => 'System',
            'Value' => 'Pay with Crypto (OxPay - USDT, TON, SOL, BTC)',
        ),
        'apiUrl' => array(
            'FriendlyName' => 'OxPay API Base URL',
            'Type'         => 'text',
            'Size'         => '60',
            'Default'      => 'https://oxwallet.app',
            'Description'  => 'OxPay API endpoint base URL. Default: https://oxwallet.app',
        ),
        'apiKey' => array(
            'FriendlyName' => 'OxPay API Key (X-OxPay-Key)',
            'Type'         => 'password',
            'Size'         => '60',
            'Default'      => '',
            'Description'  => 'Your Live (oxp_live_...) or Sandbox (oxp_test_...) API key from OxWallet -> OxPay.',
        ),
        'webhookSecret' => array(
            'FriendlyName' => 'Webhook Secret (HMAC-SHA256)',
            'Type'         => 'password',
            'Size'         => '60',
            'Default'      => '',
            'Description'  => 'HMAC-SHA256 secret used to verify X-OxPay-Signature headers. Configure webhook URL to {WHMCS_URL}/modules/gateways/callback/oxpay.php.',
        ),
        'custodyMode' => array(
            'FriendlyName' => 'Custody Mode',
            'Type'         => 'dropdown',
            'Options'      => array(
                ''              => 'Use Store Default',
                'non_custodial' => 'Non-Custodial (Direct to Merchant Wallet)',
                'custodial'     => 'Custodial (OxPay Merchant Vault)',
            ),
            'Default'      => '',
            'Description'  => 'Select whether funds settle directly to your non-custodial wallet or your OxPay merchant vault.',
        ),
    );
}

/**
 * Perform an HTTP request against the OxPay REST API.
 *
 * @param string     $apiUrl  Base URL (e.g. https://oxwallet.app)
 * @param string     $apiKey  OxPay X-OxPay-Key value
 * @param string     $method  HTTP method (GET or POST)
 * @param string     $path    API path (e.g. /v1/pay/invoices)
 * @param array|null $payload Optional JSON payload for POST requests
 * @return array{ok: bool, status: int, data: array, error: string}
 */
function oxpay_api_request($apiUrl, $apiKey, $method, $path, $payload = null)
{
    $baseUrl = rtrim(trim((string) $apiUrl), '/');
    if ($baseUrl === '') {
        $baseUrl = 'https://oxwallet.app';
    }

    $url = $baseUrl . $path;
    $ch = curl_init($url);
    if ($ch === false) {
        return array(
            'ok'     => false,
            'status' => 0,
            'data'   => array(),
            'error'  => 'Failed to initialize cURL session.',
        );
    }

    $headers = array(
        'Accept: application/json',
        'X-OxPay-Key: ' . trim((string) $apiKey),
    );

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    if (strtoupper($method) === 'POST') {
        $json = json_encode($payload);
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $responseBody = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($responseBody === false) {
        return array(
            'ok'     => false,
            'status' => $httpCode,
            'data'   => array(),
            'error'  => 'OxPay connection error: ' . $curlError,
        );
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        $decoded = array();
    }

    if ($httpCode < 200 || $httpCode >= 300 || empty($decoded['ok'])) {
        $errMsg = !empty($decoded['error']) ? (string) $decoded['error'] : ('HTTP ' . $httpCode . ' returned by OxPay API.');
        return array(
            'ok'     => false,
            'status' => $httpCode,
            'data'   => $decoded,
            'error'  => $errMsg,
        );
    }

    return array(
        'ok'     => true,
        'status' => $httpCode,
        'data'   => $decoded,
        'error'  => '',
    );
}

/**
 * Fetch an existing OxPay invoice by invoiceCode.
 *
 * @param string $apiUrl
 * @param string $apiKey
 * @param string $invoiceCode
 * @return array{ok: bool, status: int, data: array, error: string}
 */
function oxpay_get_invoice($apiUrl, $apiKey, $invoiceCode)
{
    return oxpay_api_request(
        $apiUrl,
        $apiKey,
        'GET',
        '/v1/pay/invoices/' . rawurlencode((string) $invoiceCode)
    );
}

/**
 * Generate the payment link/form rendered on the WHMCS invoice page.
 *
 * @param array $params WHMCS gateway & invoice parameters
 * @return string HTML output
 */
function oxpay_link($params)
{
    $apiUrl      = !empty($params['apiUrl']) ? trim((string) $params['apiUrl']) : 'https://oxwallet.app';
    $apiKey      = isset($params['apiKey']) ? trim((string) $params['apiKey']) : '';
    $custodyMode = isset($params['custodyMode']) ? trim((string) $params['custodyMode']) : '';

    if ($apiKey === '') {
        return '<div class="alert alert-danger">OxPay gateway is not configured (missing API Key).</div>';
    }

    if (!in_array($custodyMode, array('', 'non_custodial', 'custodial'), true)) {
        $custodyMode = '';
    }

    $invoiceId   = (string) $params['invoiceid'];
    $amount      = number_format((float) $params['amount'], 2, '.', '');
    $currency    = strtoupper((string) $params['currency']);
    $systemUrl   = rtrim((string) $params['systemurl'], '/');
    $companyName = !empty($params['companyname']) ? (string) $params['companyname'] : 'WHMCS';
    $description = !empty($params['description']) ? (string) $params['description'] : ('Invoice #' . $invoiceId);
    $returnUrl   = !empty($params['returnurl']) ? (string) $params['returnurl'] : ($systemUrl . '/viewinvoice.php?id=' . rawurlencode($invoiceId));
    $cancelUrl   = $systemUrl . '/viewinvoice.php?id=' . rawurlencode($invoiceId) . '&paymentfailed=true';
    $webhookUrl  = $systemUrl . '/modules/gateways/callback/oxpay.php';

    $clientDetails = isset($params['clientdetails']) && is_array($params['clientdetails']) ? $params['clientdetails'] : array();
    $customerEmail = isset($clientDetails['email']) ? (string) $clientDetails['email'] : '';
    $customerName  = trim(
        (isset($clientDetails['firstname']) ? (string) $clientDetails['firstname'] : '') . ' ' .
        (isset($clientDetails['lastname']) ? (string) $clientDetails['lastname'] : '')
    );

    $payload = array(
        'amount'      => $amount,
        'currency'    => $currency,
        'orderId'     => $invoiceId,
        'title'       => $companyName . ' - ' . $description,
        'custodyMode' => $custodyMode,
        'returnUrl'   => $returnUrl,
        'cancelUrl'   => $cancelUrl,
        'webhookUrl'  => $webhookUrl,
        'customer'    => array(
            'email' => $customerEmail,
            'name'  => $customerName,
        ),
        'metadata'    => array(
            'platform'      => 'whmcs',
            'pluginVersion' => OXPAY_WHMCS_PLUGIN_VERSION,
        ),
    );

    $result = oxpay_api_request($apiUrl, $apiKey, 'POST', '/v1/pay/invoices', $payload);

    if (!$result['ok'] || empty($result['data']['invoice']['checkoutUrl'])) {
        $safeError = htmlspecialchars($result['error'] ?: 'Unable to create OxPay invoice.', ENT_QUOTES, 'UTF-8');
        return '<div class="alert alert-danger">OxPay Payment Error: ' . $safeError . '</div>';
    }

    $checkoutUrl = (string) $result['data']['invoice']['checkoutUrl'];
    $safeUrl     = htmlspecialchars($checkoutUrl, ENT_QUOTES, 'UTF-8');
    $langPayNow  = !empty($params['langpaynow']) ? (string) $params['langpaynow'] : 'Pay with Crypto (OxPay)';
    $safeBtnText = htmlspecialchars($langPayNow, ENT_QUOTES, 'UTF-8');

    $html  = '<form method="get" action="' . $safeUrl . '">';
    $html .= '<button type="submit" class="btn btn-primary">' . $safeBtnText . '</button>';
    $html .= '</form>';

    return $html;
}
