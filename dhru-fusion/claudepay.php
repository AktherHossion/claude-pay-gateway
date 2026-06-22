<?php

if (!defined("DEFINE_MY_ACCESS")) {
    die("Restricted Access");
}

function claudepay_config()
{
    return array(
        "name" => array(
            "Type" => "System",
            "Value" => "Claude Pay - Crypto USDT/USDC (BEP-20, TRC-20, Binance C2C)"
        ),
        "api_url" => array(
            "Name" => "Claude Pay API URL",
            "Type" => "text",
            "Size" => "60",
            "Value" => "https://claude-pay.com",
            "Description" => "Your Claude Pay base URL, no trailing slash."
        ),
        "merchant_api_key" => array(
            "Name" => "Merchant API Key",
            "Type" => "text",
            "Size" => "90",
            "Value" => "",
            "Description" => "Create in Claude Pay > API keys with ability payment-intents:create."
        ),
        "webhook_secret" => array(
            "Name" => "Webhook Signing Secret",
            "Type" => "text",
            "Size" => "90",
            "Value" => "",
            "Description" => "From a Claude Pay webhook with delivery_format = dhru_form."
        )
    );
}

function claudepay_link($params)
{
    $apiBase = rtrim((string)($params["api_url"] ?? ""), "/");
    if ($apiBase === "") {
        return '<p style="color:red;">Claude Pay: API URL is not configured.</p>';
    }

    $amount = isset($params["amount"]) ? (float)$params["amount"] : 0.0;
    if (isset($params["invtax"])) {
        $amount = $amount - (float)$params["invtax"];
    }

    $customerIp = isset($_SERVER["HTTP_CF_CONNECTING_IP"]) ? $_SERVER["HTTP_CF_CONNECTING_IP"]
        : (isset($_SERVER["HTTP_X_FORWARDED_FOR"]) ? $_SERVER["HTTP_X_FORWARDED_FOR"]
        : (isset($_SERVER["REMOTE_ADDR"]) ? $_SERVER["REMOTE_ADDR"] : ""));

    // Where to send the customer back after they pay.
    $returnUrl = "";
    if (!empty($params["returnurl"])) {
        $returnUrl = (string)$params["returnurl"];
    } elseif (!empty($params["systemurl"])) {
        $returnUrl = rtrim((string)$params["systemurl"], "/") . "/";
    }

    // No method/asset here: Claude Pay decides what to offer based on the merchant's
    // plan + which gateways they've enabled. A checkout session fans out every option.
    $payload = array(
        "amount" => (string)$amount,
        "customer_email" => $params["clientdetails"]["email"] ?? "",
        "customer_name" => trim(($params["clientdetails"]["firstname"] ?? "") . " " . ($params["clientdetails"]["lastname"] ?? "")),
        "customer_ip" => $customerIp,
        "custom_id" => (string)($params["invoiceid"] ?? ""),
        "description" => "Dhru invoice #" . (string)($params["invoiceid"] ?? ""),
        "return_url" => $returnUrl,
        "metadata" => array("source" => "dhru")
    );

    $apiKey = (string)($params["merchant_api_key"] ?? "");
    if (trim($apiKey) === "") {
        return '<p style="color:red;">Claude Pay: Merchant API Key is not set in the gateway settings.</p>';
    }

    $result = claudepay_api_post($apiBase . "/api/v1/checkout-sessions", $payload, $apiKey);
    $body = $result["body"];
    $http = $result["http"];

    $token = is_array($body) && isset($body["data"]["session_token"]) ? (string)$body["data"]["session_token"] : "";
    if ($token === "") {
        $msg = claudepay_error_message($body, $http);
        return '<p style="color:red;">Claude Pay: ' . htmlspecialchars($msg, ENT_QUOTES, "UTF-8") . '</p>';
    }

    // Customer picks a method on the hosted checkout, then pays — one intent per choice.
    $checkoutUrl = $apiBase . "/checkout/?session=" . urlencode($token);

    return '<a class="btn btn-success" style="width:100%;background:#0a3fbf!important;color:#fff;" href="' . htmlspecialchars($checkoutUrl, ENT_QUOTES, "UTF-8") . '">Pay with Claude Pay (Crypto)</a>';
}

function claudepay_error_message($intent, $http)
{
    if (is_array($intent)) {
        if (isset($intent["error"]["message"])) {
            return $intent["error"]["message"];
        }
        if (isset($intent["message"]) && $intent["message"] !== "") {
            // include first validation error if present
            if (isset($intent["errors"]) && is_array($intent["errors"])) {
                foreach ($intent["errors"] as $field => $errs) {
                    if (is_array($errs) && isset($errs[0])) {
                        return $intent["message"] . " (" . $field . ": " . $errs[0] . ")";
                    }
                }
            }
            return $intent["message"];
        }
    }
    if ($http === 0) {
        return "Could not reach Claude Pay API (network/SSL). Check the API URL.";
    }
    return "Could not start payment (HTTP " . $http . "). Check API key, method, asset, and that your wallet gateway is enabled in Claude Pay.";
}

function claudepay_api_post($url, $payload, $apiKey)
{
    $body = json_encode($payload);
    $response = false;
    $http = 0;

    if (function_exists("curl_init")) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            "Content-Type: application/json",
            "Accept: application/json",
            "Authorization: Bearer " . $apiKey
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $response = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(array("http" => array(
            "method" => "POST",
            "header" => "Content-Type: application/json\r\nAccept: application/json\r\nAuthorization: Bearer " . $apiKey,
            "content" => $body,
            "timeout" => 15,
            "ignore_errors" => true
        )));
        $response = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $http = (int)$m[1];
        }
    }

    $decoded = ($response === false) ? null : json_decode((string)$response, true);
    return array("http" => $http, "body" => is_array($decoded) ? $decoded : null);
}

?>
