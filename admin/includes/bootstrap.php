<?php

// Start the session with secure cookie settings.
if (session_status() === PHP_SESSION_NONE) {

    session_set_cookie_params([
        "secure"   => isset($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off",
        "samesite" => "Lax",
        "httponly" => true
    ]);

    session_start();
}

require_once dirname(__DIR__, 2) . "/config/database.php";


// Build the base URL for the Q-Less API.
$scriptDirectory = dirname($_SERVER["SCRIPT_NAME"]);

$projectPath = str_replace("\\", "/", dirname($scriptDirectory));
$projectPath = rtrim($projectPath, "/");

$protocol = "http";

if (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off") {
    $protocol = "https";
}

$host = $_SERVER["HTTP_HOST"];

define(
    "QL_API_BASE_URL",
    $protocol . "://" . $host . $projectPath . "/api/"
);


// Convert values into safe HTML output.
function e($value)
{
    $value = (string) $value;

    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}


// Verify that the current user has administrator access.
function requireAdmin()
{
    $isLoggedIn = !empty($_SESSION["admin_id"]);
    $hasToken = !empty($_SESSION["api_token"]);
    $isAdmin = ($_SESSION["admin_role"] ?? "") === "admin";

    if (!$isLoggedIn || !$hasToken || !$isAdmin) {
        header("Location: login.php");
        exit;
    }
}


// Send requests to the existing PHP API.
function callApi($endpoint, $method = "GET", $payload = null)
{
    $url = QL_API_BASE_URL . $endpoint;

    $headers = ["Content-Type: application/json"];

    $token = $_SESSION["api_token"] ?? "";

    if (!empty($token)) {
        $headers[] = "Authorization: Bearer " . $token;
    }

    $ch = curl_init($url);

    $options = [
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15
    ];

    curl_setopt_array($ch, $options);

    if ($payload !== null) {
        $jsonPayload = json_encode($payload);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
    }

    $response = curl_exec($ch);

    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    curl_close($ch);


    // Handle connection errors.
    if ($response === false) {
        return [
            "success"     => false,
            "message"     => "API connection failed: " . $error,
            "data"        => null,
            "status_code" => $status
        ];
    }

    // Decode the API response.
    $result = json_decode($response, true);

    if (!is_array($result)) {
        return [
            "success"     => false,
            "message"     => "Invalid API response.",
            "data"        => null,
            "status_code" => $status
        ];
    }

    $result["status_code"] = $status;

    return $result;
}

?>
