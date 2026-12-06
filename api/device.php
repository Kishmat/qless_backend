<?php

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../helpers/auth.php";
require_once __DIR__ . "/../helpers/response.php";

header("Content-Type: application/json");

$user = requireAuth($pdo);

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    sendResponse(false, "POST method is required.", null, 405);
}

$input = json_decode(file_get_contents("php://input"), true);

if (!is_array($input)) {
    sendResponse(false, "Invalid JSON data.", null, 400);
}

$action = $_GET["action"] ?? "";

try {
    if ($action === "register_token") {
        $fcmToken = trim($input["fcm_token"] ?? "");
        $deviceType = strtolower(trim($input["device_type"] ?? "android"));

        if ($fcmToken === "") {
            sendResponse(false, "FCM token is required.", null, 400);
        }

        if (strlen($fcmToken) > 500) {
            sendResponse(false, "FCM token is too long.", null, 400);
        }

        if (!in_array($deviceType, ["android", "ios"], true)) {
            sendResponse(false, "Device type must be android or ios.", null, 400);
        }

        // A token may already exist, for example after the user logs in again
        // or switches accounts on the same device.
        $stmt = $pdo->prepare(
            "SELECT id
             FROM device_tokens
             WHERE fcm_token = ?
             LIMIT 1"
        );
        $stmt->execute([$fcmToken]);
        $existing = $stmt->fetch();

        if ($existing) {
            $stmt = $pdo->prepare(
                "UPDATE device_tokens
                 SET user_id = ?, device_type = ?
                 WHERE id = ?"
            );
            $stmt->execute([
                $user["id"],
                $deviceType,
                $existing["id"]
            ]);
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO device_tokens (user_id, fcm_token, device_type)
                 VALUES (?, ?, ?)"
            );
            $stmt->execute([
                $user["id"],
                $fcmToken,
                $deviceType
            ]);
        }

        sendResponse(true, "Device token registered successfully.", [
            "device_type" => $deviceType
        ]);
    }

    elseif ($action === "unregister_token") {
        $fcmToken = trim($input["fcm_token"] ?? "");

        if ($fcmToken === "") {
            sendResponse(false, "FCM token is required.", null, 400);
        }

        // Only remove a token belonging to the authenticated user.
        $stmt = $pdo->prepare(
            "DELETE FROM device_tokens
             WHERE user_id = ?
             AND fcm_token = ?"
        );
        $stmt->execute([
            $user["id"],
            $fcmToken
        ]);

        sendResponse(true, "Device token unregistered successfully.", [
            "deleted_count" => $stmt->rowCount()
        ]);
    }

    else {
        sendResponse(false, "Invalid device action.", null, 400);
    }

} catch (PDOException $e) {
    error_log("Device token API error: " . $e->getMessage());

    sendResponse(
        false,
        "A database error occurred while processing the device token.",
        null,
        500
    );
}
?>
