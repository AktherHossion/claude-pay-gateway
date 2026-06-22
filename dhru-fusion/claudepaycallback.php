<?php
/**
 * Claude Pay -> Dhru callback. Works whether placed in the Dhru ROOT directory
 * or in modules/gateways/ — it auto-detects the Dhru root. Handles BOTH webhook
 * delivery formats (dhru_form = $_POST, signed_json = JSON body).
 *
 * Set your Claude Pay webhook URL to wherever you upload this file, e.g.:
 *   https://YOUR-DHRU-DOMAIN/gateways/claudepaycallback.php?secret=YOUR_WEBHOOK_SECRET
 * subscribed to payment_intent.paid. The ?secret must equal the gateway's
 * "Webhook Signing Secret" field.
 *
 * Security: the ?secret must match the gateway config secret, AND we independently
 * re-confirm the payment is "paid" via the Claude Pay API, so a spoofed POST cannot
 * credit an invoice.
 */

ini_set("display_errors", 0);
error_reporting(0);
date_default_timezone_set("UTC");

define("DEFINE_MY_ACCESS", true);
define("DEFINE_DHRU_FILE", true);

// Auto-detect Dhru root: this file may live in ROOT or in modules/gateways/.
$cpRoot = is_file(__DIR__ . "/comm.php") ? __DIR__
    : (is_file(dirname(__DIR__) . "/comm.php") ? dirname(__DIR__)
    : (is_file(dirname(__DIR__, 2) . "/comm.php") ? dirname(__DIR__, 2) : __DIR__));
define("ROOTDIR", $cpRoot);

include ROOTDIR . "/comm.php";
require ROOTDIR . "/includes/fun.inc.php";
include ROOTDIR . "/includes/gateway.fun.php";
include ROOTDIR . "/includes/invoice.fun.php";
require_once ROOTDIR . "/modules/gateways/claudepay.php";

header("Content-Type: application/json; charset=utf-8");

function claudepay_cb_json($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

$GATEWAY = loadGatewayModule("claudepay");
if (!isset($GATEWAY["active"]) || (int)$GATEWAY["active"] !== 1) {
    claudepay_cb_json(array("ok" => false, "message" => "Claude Pay gateway is not active."), 403);
}

// 1) Auth. Two accepted methods (the secret is the gateway "Webhook Signing Secret"):
//    a) HMAC signature header (signed_json format) — preferred, no URL secret needed.
//    b) ?secret= query param (matches the gateway secret) — fallback for dhru_form.
$rawBody = file_get_contents("php://input");
$secret = (string)($GATEWAY["webhook_secret"] ?? "");

$sig = isset($_SERVER["HTTP_X_CLAUDE_PAY_SIGNATURE"]) ? (string)$_SERVER["HTTP_X_CLAUDE_PAY_SIGNATURE"] : "";
$ts = (int)(isset($_SERVER["HTTP_X_CLAUDE_PAY_TIMESTAMP"]) ? $_SERVER["HTTP_X_CLAUDE_PAY_TIMESTAMP"] : 0);
$authed = false;

if ($secret !== "" && $sig !== "" && $ts > 0 && $rawBody !== "") {
    $expected = "sha256=" . hash_hmac("sha256", $ts . "." . $rawBody, $secret);
    if (hash_equals($expected, $sig) && abs(time() - $ts) <= 300) {
        $authed = true;
    }
}
if (!$authed) {
    $provided = isset($_GET["secret"]) ? (string)$_GET["secret"] : "";
    if ($secret !== "" && $provided !== "" && hash_equals($secret, $provided)) {
        $authed = true;
    }
}
if (!$authed) {
    claudepay_cb_json(array("ok" => false, "message" => "Unauthorized."), 401);
}

// 2) Pull identifiers from the webhook body — supports both delivery formats.
$input = $_POST;
if (empty($input["custom_id"]) && empty($input["id"])) {
    $json = json_decode((string)$rawBody, true);
    if (is_array($json)) {
        $input = $json;
    }
}

// 2a) Test event short-circuit. The merchant dashboard's "Send test event"
// button posts a payload with test=true (no real invoice). We've already
// authenticated the request above, so this is a safe early return that
// proves connectivity + signature setup without dragging a fake invoice
// through Dhru's invoice tables. Without this, the dashboard test would
// always 400 with "Missing invoice id" — which looks like a setup error
// to a merchant who just installed the module correctly.
if (!empty($input["test"])) {
    claudepay_cb_json(array("ok" => true, "message" => "Test event received — endpoint and signing secret OK."), 200);
}

$intentId = isset($input["id"]) ? trim((string)$input["id"]) : "";
$invoiceId = (int)(isset($input["custom_id"]) ? $input["custom_id"] : 0);
if ($intentId === "" || $invoiceId <= 0) {
    claudepay_cb_json(array("ok" => false, "message" => "Missing intent id or invoice id."), 400);
}

// 3) Independently confirm the payment is really paid (don't trust the POST alone).
$apiBase = rtrim((string)($GATEWAY["api_url"] ?? ""), "/");
$verify = claudepay_cb_get($apiBase . "/api/v1/payment-intents/" . rawurlencode($intentId));
$status = isset($verify["data"]["status"]) ? (string)$verify["data"]["status"] : "";
if ($status !== "paid") {
    claudepay_cb_json(array("ok" => false, "message" => "Payment not confirmed (status: " . $status . ").", "status" => $status), 409);
}

// 3b) Resolve the rail-native transaction id. Order of preference:
//   a) webhook POST body — fastest, present on every v9+ webhook
//   b) verify-API response — backstop for older webhooks / replays
//   c) intent UUID — final fallback so old gateways still work
// Recorded into Dhru's `transid` column so the merchant can cross-reference
// against Binance Pay history / bKash app / block explorer / fiat PSP
// dashboard. Pre-v9 modules wrote the intent UUID here, which Dhru's UI
// truncated to gibberish like "1fMkYuyJ" — useless for verification.
$txId = "";
if (isset($input["transaction_id"]) && trim((string)$input["transaction_id"]) !== "") {
    $txId = trim((string)$input["transaction_id"]);
} elseif (isset($verify["data"]["transaction_id"]) && trim((string)$verify["data"]["transaction_id"]) !== "") {
    $txId = trim((string)$verify["data"]["transaction_id"]);
}
if ($txId === "") {
    // Last-resort fallback so payments never silently drop when the rail
    // (or scanner) hasn't supplied a TX id yet.
    $txId = $intentId;
}

// 4) Load the invoice; must exist and be Unpaid.
$order = claudepay_cb_invoice($invoiceId);
if (!$order) {
    claudepay_cb_json(array("ok" => false, "message" => "Invoice not found."), 404);
}
if ((string)$order["status"] !== "Unpaid") {
    claudepay_cb_json(array("ok" => true, "message" => "Invoice already " . $order["status"] . "."));
}

// 5) Block duplicate transactions. Check BOTH the new TX id and the legacy
// intent UUID — covers replays of pre-v9 webhooks that recorded the UUID,
// so we don't double-credit on an upgrade boundary.
if (claudepay_cb_txid_exists($txId) || ($txId !== $intentId && claudepay_cb_txid_exists($intentId))) {
    claudepay_cb_json(array("ok" => true, "message" => "Already processed."));
}

// 6) Credit the ACTUAL amount received — NOT blindly the invoice total. On
// rails where the customer can underpay (e.g. an exchange fee turns a 10 into
// a 9), crediting the full total would over-deliver and the merchant eats the
// difference. We take the received amount from the webhook (or verify API),
// and credit min(received, invoice total) so:
//   - exact / overpayment  → invoice fully paid
//   - underpayment (9/10)  → partial payment recorded (1 still due), the order
//                            is NOT auto-completed, merchant decides.
$dhruTotal = isset($order["total"]) ? (float)$order["total"] : (isset($order["subtotal"]) ? (float)$order["subtotal"] : 0.0);
// Prefer the VERIFY-API value (fetched directly from Claude Pay over our own
// authenticated GET) as the authoritative received amount — the POST body is
// only a fallback. This way a tampered/replayed POST body cannot understate
// the credited amount even if the webhook secret were ever exposed.
$received = null;
if (isset($verify["data"]["received_amount"]) && is_numeric($verify["data"]["received_amount"])) {
    $received = (float)$verify["data"]["received_amount"];
} elseif (isset($input["received_amount"]) && is_numeric($input["received_amount"])) {
    $received = (float)$input["received_amount"];
}
// Fall back to the invoice total only if no received amount is available
// (pre-v10 webhooks). Never credit more than the order total.
$creditAmount = ($received !== null) ? min($received, $dhruTotal) : $dhruTotal;
addPayment($invoiceId, $txId, $creditAmount, 0, $GATEWAY["paymentmethod"]);

claudepay_cb_json(array(
    "ok" => true,
    "message" => "Payment recorded.",
    "invoice" => $invoiceId,
    "transaction_id" => $txId,
    "intent_id" => $intentId,
    "credited" => $creditAmount,
    "invoice_total" => $dhruTotal,
));

/* ---- helpers ---- */

function claudepay_cb_get($url)
{
    $response = false;
    if (function_exists("curl_init")) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array("Accept: application/json"));
        $response = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(array("http" => array("method" => "GET", "header" => "Accept: application/json", "timeout" => 15, "ignore_errors" => true)));
        $response = @file_get_contents($url, false, $ctx);
    }
    if ($response === false) {
        return array();
    }
    $decoded = json_decode((string)$response, true);
    return is_array($decoded) ? $decoded : array();
}

function claudepay_cb_invoice($invoiceId)
{
    $id = intval($invoiceId);
    $result = dquery("SELECT * FROM `tbl_invoices` WHERE `id` = '$id' LIMIT 1");
    if (!$result) {
        return false;
    }
    return mysqli_fetch_assoc($result);
}

function claudepay_cb_txid_exists($transactionId)
{
    $result = select_query("tbl_transaction", "id", array("transid" => $transactionId));
    return $result && mysqli_num_rows($result) > 0;
}
