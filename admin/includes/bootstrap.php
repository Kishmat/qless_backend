<?php

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        "httponly" => true,
        "secure" => !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off",
        "samesite" => "Lax"
    ]);

    session_start();
}

require_once dirname(__DIR__, 2) . "/config/database.php";

// Determine the Q-Less project URL.
$projectPath = dirname(dirname($_SERVER["SCRIPT_NAME"]));
$projectPath = rtrim(str_replace("\\", "/", $projectPath), "/");

if ($projectPath === "") {
    $projectPath = "";
}

$protocol = (
    !empty($_SERVER["HTTPS"]) &&
    $_SERVER["HTTPS"] !== "off"
) ? "https" : "http";

$host = $_SERVER["HTTP_HOST"];

define("QL_API_BASE_URL", $protocol . "://" . $host . $projectPath . "/api/");


// Escape output before displaying it in HTML.
function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}


// Check administrator session.
function requireAdmin()
{
    if (
        empty($_SESSION["admin_id"]) ||
        empty($_SESSION["api_token"]) ||
        ($_SESSION["admin_role"] ?? "") !== "admin"
    ) {
        header("Location: login.php");
        exit;
    }
}


// Communicate with the existing PHP API.
function callApi($endpoint, $method = "GET", $payload = null)
{
    $url = QL_API_BASE_URL . $endpoint;

    $headers = [
        "Content-Type: application/json"
    ];

    if (!empty($_SESSION["api_token"])) {
        $headers[] = "Authorization: Bearer " . $_SESSION["api_token"];
    }

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15
    ]);

    if ($payload !== null) {
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            json_encode($payload)
        );
    }

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($response === false) {
        return [
            "success" => false,
            "message" => "API connection failed: " . $error,
            "data" => null,
            "status_code" => $status
        ];
    }

    $result = json_decode($response, true);

    if (!is_array($result)) {
        return [
            "success" => false,
            "message" => "Invalid API response.",
            "data" => null,
            "status_code" => $status
        ];
    }

    $result["status_code"] = $status;

    return $result;
}
?>