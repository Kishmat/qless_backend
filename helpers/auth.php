<?php

require_once __DIR__ . "/response.php";

function requireAuth($pdo)
{
    $headers = function_exists("getallheaders") ? getallheaders() : [];

    $authorization = $headers["X-Authorization"]
        ?? $headers["x-authorization"]
        ?? $_SERVER["HTTP_X_AUTHORIZATION"]
        ?? "";

    if (!preg_match('/Bearer\s+(.+)/i', $authorization, $matches)) {
        sendResponse(false, "Authentication token is required.", null, 401);
    }

    $token = trim($matches[1]);

    if ($token === "") {
        sendResponse(false, "Invalid authentication token.", null, 401);
    }
    $hashedToken = hash("sha256", $token);

    $stmt = $pdo->prepare(
        "SELECT id, name, email, role, business_id
         FROM users
         WHERE api_token = ?
         AND token_expiry > NOW()
         LIMIT 1"
    );

    $stmt->execute([$hashedToken]);

    $user = $stmt->fetch();

    if (!$user) {
        sendResponse(false, "Invalid or expired authentication token.", null, 401);
    }

    return $user;
}


function requireRole($user, $allowedRoles)
{
    if (!in_array($user["role"], $allowedRoles, true)) {
        sendResponse(false, "You do not have permission to perform this action.", null, 403);
    }
}
?>