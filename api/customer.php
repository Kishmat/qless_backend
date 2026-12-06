<?php

require_once "../config/database.php";
require_once "../helpers/response.php";
require_once "../helpers/auth.php";

header("Content-Type: application/json");

$action = $_GET["action"] ?? "";

try {

    // Authenticate customer
    $user = requireAuth($pdo);
    requireRole($user, ["customer"]);

    switch ($action) {

        // GET CUSTOMER PROFILE
        case "profile":

            if ($_SERVER["REQUEST_METHOD"] !== "GET") {
                sendResponse(false, "Only GET requests are allowed.", null, 405);
            }

            $stmt = $pdo->prepare(
                "SELECT id, name, email, phone, role, created_at
                 FROM users
                 WHERE id = ?
                 LIMIT 1"
            );

            $stmt->execute([$user["id"]]);

            $customer = $stmt->fetch();

            sendResponse(
                true,
                "Customer profile retrieved successfully.",
                $customer
            );

            break;


        // UPDATE CUSTOMER PROFILE
        case "update_profile":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $input = json_decode(file_get_contents("php://input"), true);

            if (!is_array($input)) {
                sendResponse(false, "Invalid JSON data.", null, 400);
            }

            $updates = [];
            $values = [];

            if (array_key_exists("name", $input)) {

                $name = trim($input["name"]);

                if ($name === "") {
                    sendResponse(false, "Name cannot be empty.", null, 400);
                }

                $updates[] = "name = ?";
                $values[] = $name;
            }

            if (array_key_exists("phone", $input)) {

                $phone = trim($input["phone"]);

                if ($phone !== "") {

                    $check = $pdo->prepare(
                        "SELECT id FROM users
                         WHERE phone = ? AND id <> ?
                         LIMIT 1"
                    );

                    $check->execute([$phone, $user["id"]]);

                    if ($check->fetch()) {
                        sendResponse(false, "Phone number is already registered.", null, 409);
                    }

                } else {
                    $phone = null;
                }

                $updates[] = "phone = ?";
                $values[] = $phone;
            }

            if (empty($updates)) {
                sendResponse(false, "No profile information provided to update.", null, 400);
            }

            $values[] = $user["id"];

            $stmt = $pdo->prepare(
                "UPDATE users
                 SET " . implode(", ", $updates) . "
                 WHERE id = ?"
            );

            $stmt->execute($values);

            // Get updated profile
            $stmt = $pdo->prepare(
                "SELECT id, name, email, phone, role
                 FROM users
                 WHERE id = ?
                 LIMIT 1"
            );

            $stmt->execute([$user["id"]]);

            $customer = $stmt->fetch();

            sendResponse(
                true,
                "Profile updated successfully.",
                $customer
            );

            break;


        // GET CURRENT ACTIVE TICKET
        case "current_ticket":

            if ($_SERVER["REQUEST_METHOD"] !== "GET") {
                sendResponse(false, "Only GET requests are allowed.", null, 405);
            }

            $stmt = $pdo->prepare(
                "SELECT
                    q.id,
                    q.business_id,
                    q.ticket_number,
                    q.queue_date,
                    q.status,
                    q.queue_order,
                    q.joined_at,
                    q.called_at,
                    q.service_started_at,
                    b.name AS business_name,
                    b.business_code,
                    b.average_service_time,
                    b.queue_status

                 FROM queue_tickets q

                 INNER JOIN businesses b
                    ON q.business_id = b.id

                 WHERE q.customer_id = ?
                 AND q.queue_date = CURDATE()
                 AND q.status IN ('Waiting', 'Called', 'Serving')

                 ORDER BY q.joined_at DESC
                 LIMIT 1"
            );

            $stmt->execute([$user["id"]]);

            $ticket = $stmt->fetch();

            if (!$ticket) {
                sendResponse(
                    true,
                    "You do not have an active ticket.",
                    null
                );
            }

            $ticket["id"] = (int)$ticket["id"];
            $ticket["business_id"] = (int)$ticket["business_id"];
            $ticket["queue_order"] = (int)$ticket["queue_order"];
            $ticket["average_service_time"] =
                (int)$ticket["average_service_time"];

            // Calculate queue position for waiting tickets
            if ($ticket["status"] === "Waiting") {

                $positionStmt = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM queue_tickets
                     WHERE business_id = ?
                     AND queue_date = CURDATE()
                     AND status = 'Waiting'
                     AND (
                         queue_order < ?
                         OR (queue_order = ? AND id <= ?)
                     )"
                );

                $positionStmt->execute([
                    $ticket["business_id"],
                    $ticket["queue_order"],
                    $ticket["queue_order"],
                    $ticket["id"]
                ]);

                $ticket["queue_position"] =
                    (int)$positionStmt->fetchColumn();

            } else {

                $ticket["queue_position"] = null;

            }

            sendResponse(
                true,
                "Current ticket retrieved successfully.",
                $ticket
            );

            break;


        // GET CUSTOMER TICKET HISTORY
        case "history":

            if ($_SERVER["REQUEST_METHOD"] !== "GET") {
                sendResponse(false, "Only GET requests are allowed.", null, 405);
            }

            $stmt = $pdo->prepare(
                "SELECT
                    q.id,
                    q.business_id,
                    q.ticket_number,
                    q.queue_date,
                    q.status,
                    q.joined_at,
                    q.called_at,
                    q.service_started_at,
                    q.completed_at,
                    b.name AS business_name,
                    b.business_code

                 FROM queue_tickets q

                 INNER JOIN businesses b
                    ON q.business_id = b.id

                 WHERE q.customer_id = ?
                 AND q.status NOT IN ('Waiting', 'Called', 'Serving')

                 ORDER BY q.joined_at DESC
                 LIMIT 50"
            );

            $stmt->execute([$user["id"]]);

            $history = $stmt->fetchAll();

            foreach ($history as &$ticket) {
                $ticket["id"] = (int)$ticket["id"];
                $ticket["business_id"] = (int)$ticket["business_id"];
            }

            unset($ticket);

            sendResponse(
                true,
                "Ticket history retrieved successfully.",
                $history
            );

            break;


        default:

            sendResponse(false, "Invalid customer action.", null, 400);

    }

} catch (PDOException $e) {

    sendResponse(false, "Customer operation failed.", null, 500);

}
?>