<?php

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../helpers/auth.php";
require_once __DIR__ . "/../helpers/response.php";

$user = requireAuth($pdo);

$action = $_GET["action"] ?? "";

$method = $_SERVER["REQUEST_METHOD"];

$input = $_POST;

if (empty($input)) {
    $jsonInput = json_decode(file_get_contents("php://input"), true);

    if (is_array($jsonInput)) {
        $input = $jsonInput;
    }
}

try {

    // Retrieve notifications
    if ($action === "list") {

        if ($method !== "GET") {
            sendResponse(false, "GET method is required.", null, 405);
        }

        $stmt = $pdo->prepare(
            "SELECT
                n.id,
                n.title,
                n.message,
                n.type,
                n.is_read,
                n.ticket_id,
                n.business_id,
                n.created_at,
                b.name AS business_name
             FROM notifications n
             LEFT JOIN businesses b ON n.business_id = b.id
             WHERE n.user_id = ?
             ORDER BY n.created_at DESC
             LIMIT 50"
        );

        $stmt->execute([$user["id"]]);

        $notifications = $stmt->fetchAll();

        sendResponse(
            true,
            "Notifications retrieved successfully.",
            $notifications
        );
    }


    // Get unread notification count
    elseif ($action === "unread_count") {

        if ($method !== "GET") {
            sendResponse(false, "GET method is required.", null, 405);
        }

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS unread_count
             FROM notifications
             WHERE user_id = ?
             AND is_read = 0"
        );

        $stmt->execute([$user["id"]]);

        $result = $stmt->fetch();

        sendResponse(
            true,
            "Unread notification count retrieved.",
            [
                "unread_count" => (int) $result["unread_count"]
            ]
        );
    }


    // Mark one notification as read
    elseif ($action === "mark_read") {

        if ($method !== "POST") {
            sendResponse(false, "POST method is required.", null, 405);
        }

        $notificationId = $input["notification_id"] ?? null;

        if (!$notificationId || !filter_var($notificationId, FILTER_VALIDATE_INT)) {
            sendResponse(false, "A valid notification ID is required.", null, 400);
        }

        // Check whether the notification belongs to this user
        $stmt = $pdo->prepare(
            "SELECT id
             FROM notifications
             WHERE id = ?
             AND user_id = ?
             LIMIT 1"
        );

        $stmt->execute([
            $notificationId,
            $user["id"]
        ]);

        if (!$stmt->fetch()) {
            sendResponse(false, "Notification not found.", null, 404);
        }

        $stmt = $pdo->prepare(
            "UPDATE notifications
             SET is_read = 1
             WHERE id = ?
             AND user_id = ?"
        );

        $stmt->execute([
            $notificationId,
            $user["id"]
        ]);

        sendResponse(
            true,
            "Notification marked as read."
        );
    }


    // Mark all notifications as read
    elseif ($action === "mark_all_read") {

        if ($method !== "POST") {
            sendResponse(false, "POST method is required.", null, 405);
        }

        $stmt = $pdo->prepare(
            "UPDATE notifications
             SET is_read = 1
             WHERE user_id = ?
             AND is_read = 0"
        );

        $stmt->execute([$user["id"]]);

        sendResponse(
            true,
            "All notifications marked as read.",
            [
                "updated_count" => $stmt->rowCount()
            ]
        );
    }


    else {
        sendResponse(false, "Invalid notification action.", null, 400);
    }

} catch (PDOException $e) {

    sendResponse(
        false,
        "A database error occurred while processing notifications.",
        null,
        500
    );
}
?>