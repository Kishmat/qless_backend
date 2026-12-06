<?php

require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../helpers/response.php";
require_once __DIR__ . "/../helpers/auth.php";
require_once __DIR__ . '/../helpers/firebase.php';

header("Content-Type: application/json");

$action = $_GET["action"] ?? "";


// Read JSON request data
function getRequestData()
{
    $input = json_decode(file_get_contents("php://input"), true);

    if (!is_array($input)) {
        sendResponse(false, "Invalid JSON data.", null, 400);
    }

    return $input;
}


// Get the business assigned to the logged-in staff account

function getStaffBusiness($pdo, $user)
{
    requireRole($user, ["business"]);

    if (empty($user["business_id"])) {
        sendResponse(false, "No business is assigned to this account.", null, 403);
    }

    $stmt = $pdo->prepare(
        "SELECT id, approval_status
         FROM businesses
         WHERE id = ?
         AND owner_id = ?
         LIMIT 1"
    );

    $stmt->execute([
        $user["business_id"],
        $user["id"]
    ]);

    $business = $stmt->fetch();

    if (!$business) {
        sendResponse(false, "Business not found or not linked to this account.", null, 403);
    }

    if ($business["approval_status"] !== "approved") {
        sendResponse(
            false,
            "Your business has not been approved. Queue management is unavailable.",
            [
                "approval_status" => $business["approval_status"]
            ],
            403
        );
    }

    return (int)$business["id"];
}



// Create a notification for one user
function createNotification($pdo, $userId, $title, $message, $type, $ticketId = null, $businessId = null)
{
    $stmt = $pdo->prepare(
        "INSERT INTO notifications
        (user_id, title, message, type, ticket_id, business_id)
        VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $userId,
        $title,
        $message,
        $type,
        $ticketId,
        $businessId
    ]);

        // Send Firebase push notification.
    sendFirebaseNotification(
        $pdo,
        $userId,
        $title,
        $message,
        [
            'type' => $type,
            'ticket_id' => $ticketId ?? '',
            'business_id' => $businessId ?? ''
        ]
    );
}


// Notify the business owner and assigned business staff
function notifyBusinessStaff($pdo, $businessId, $title, $message, $type, $ticketId = null)
{
    $stmt = $pdo->prepare(
        "SELECT DISTINCT id
         FROM users
         WHERE role = 'business'
         AND (
             business_id = ?
             OR id = (
                 SELECT owner_id
                 FROM businesses
                 WHERE id = ?
             )
         )"
    );

    $stmt->execute([$businessId, $businessId]);

    $staffMembers = $stmt->fetchAll();

    // foreach ($staffMembers as $staff) {
    //     createNotification(
    //         $pdo,
    //         $staff["id"],
    //         $title,
    //         $message,
    //         $type,
    //         $ticketId,
    //         $businessId
    //     );
    // }
}


// Notify customers who currently have an active ticket
function notifyQueueCustomers($pdo, $businessId, $title, $message, $type)
{
    $stmt = $pdo->prepare(
        "SELECT DISTINCT customer_id, id
         FROM queue_tickets
         WHERE business_id = ?
         AND queue_date = CURDATE()
         AND status IN ('Waiting', 'Called', 'Serving', 'Skipped')"
    );

    $stmt->execute([$businessId]);

    $customers = $stmt->fetchAll();

    foreach ($customers as $customer) {
        createNotification(
            $pdo,
            $customer["customer_id"],
            $title,
            $message,
            $type,
            $customer["id"],
            $businessId
        );
    }
}


try {

    // Authenticate the user
    $user = requireAuth($pdo);

    switch ($action) {


        // CUSTOMER JOINS A QUEUE
        case "join":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            requireRole($user, ["customer"]);

            $input = getRequestData();

            $businessCode = trim($input["business_code"] ?? "");

            if ($businessCode === "") {
                sendResponse(false, "Business code is required.", null, 400);
            }

            $pdo->beginTransaction();

            // Lock customer account
            $customerLock = $pdo->prepare(
                "SELECT id FROM users WHERE id = ? FOR UPDATE"
            );

            $customerLock->execute([$user["id"]]);

            // Check for an existing active ticket
            $existingStmt = $pdo->prepare(
                "SELECT
                    q.*,
                    b.name AS business_name
                 FROM queue_tickets q
                 INNER JOIN businesses b ON q.business_id = b.id
                 WHERE q.customer_id = ?
                 AND q.status IN ('Waiting', 'Called', 'Serving', 'Skipped')
                 ORDER BY q.created_at DESC
                 LIMIT 1"
            );

            $existingStmt->execute([$user["id"]]);

            $existingTicket = $existingStmt->fetch();

            if ($existingTicket) {

                $businessCheck = $pdo->prepare(
                    "SELECT id
                     FROM businesses
                     WHERE business_code = ? AND approval_status = 'approved'
                     LIMIT 1"
                );

                $businessCheck->execute([$businessCode]);

                $requestedBusiness = $businessCheck->fetch();

                if (
                    $requestedBusiness &&
                    (int)$requestedBusiness["id"] ===
                    (int)$existingTicket["business_id"]
                ) {

                    $pdo->commit();

                    sendResponse(
                        true,
                        "You already have an active ticket for this business.",
                        $existingTicket
                    );
                }

                $pdo->rollBack();

                sendResponse(
                    false,
                    "You already have an active ticket in another business.",
                    $existingTicket,
                    409
                );
            }

            // Find and lock the requested business
            $businessStmt = $pdo->prepare(
                "SELECT id, name, queue_status, next_ticket_number
                 FROM businesses
                 WHERE business_code = ? AND approval_status = 'approved'
                 LIMIT 1
                 FOR UPDATE"
            );

            $businessStmt->execute([$businessCode]);

            $business = $businessStmt->fetch();

            if (!$business) {
                $pdo->rollBack();

                sendResponse(false, "Business not found.", null, 404);
            }

            if ($business["queue_status"] !== "open") {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "This business queue is not currently accepting customers.",
                    null,
                    409
                );
            }

            $businessId = (int)$business["id"];

            // Check whether this is the first ticket of the day
            $todayCount = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()"
            );

            $todayCount->execute([$businessId]);

            $ticketsToday = (int)$todayCount->fetchColumn();

            if ($ticketsToday === 0) {
                $ticketNumber = 1;
            } else {
                $ticketNumber = max(1, (int)$business["next_ticket_number"]);
            }

            // Ticket number format: A001, A002, A003...
            $formattedTicket = "A" . str_pad(
                $ticketNumber,
                3,
                "0",
                STR_PAD_LEFT
            );

            // Find the next queue position
            $orderStmt = $pdo->prepare(
                "SELECT COALESCE(MAX(queue_order), 0) + 1
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()
                 AND status IN ('Waiting', 'Skipped')"
            );

            $orderStmt->execute([$businessId]);

            $queueOrder = (int)$orderStmt->fetchColumn();

            // Create ticket
            $insert = $pdo->prepare(
                "INSERT INTO queue_tickets
                (
                    business_id,
                    customer_id,
                    ticket_number,
                    queue_date,
                    status,
                    queue_order
                )
                VALUES (?, ?, ?, CURDATE(), 'Waiting', ?)"
            );

            $insert->execute([
                $businessId,
                $user["id"],
                $formattedTicket,
                $queueOrder
            ]);

            $ticketId = (int)$pdo->lastInsertId();

            // Update next ticket number
            $updateNumber = $pdo->prepare(
                "UPDATE businesses
                 SET next_ticket_number = ?
                 WHERE id = ?"
            );

            $updateNumber->execute([
                $ticketNumber + 1,
                $businessId
            ]);

            // Notify business staff
            notifyBusinessStaff(
                $pdo,
                $businessId,
                "New Customer Joined",
                "Customer " . $user["name"] . " joined the queue with ticket " . $formattedTicket . ".",
                "queue_joined",
                $ticketId
            );

            $pdo->commit();

            sendResponse(
                true,
                "Successfully joined the queue.",
                [
                    "ticket_id" => $ticketId,
                    "business_id" => $businessId,
                    "business_name" => $business["name"],
                    "ticket_number" => $formattedTicket,
                    "queue_order" => $queueOrder,
                    "status" => "Waiting"
                ],
                201
            );

            break;


        // CUSTOMER LEAVES QUEUE
        case "leave":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            requireRole($user, ["customer"]);

            $input = getRequestData();

            $ticketId = (int)($input["ticket_id"] ?? 0);

            if ($ticketId <= 0) {
                sendResponse(false, "Ticket ID is required.", null, 400);
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT
                    id,
                    status,
                    ticket_number,
                    business_id
                 FROM queue_tickets
                 WHERE id = ?
                 AND customer_id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$ticketId, $user["id"]]);

            $ticket = $stmt->fetch();

            if (!$ticket) {
                $pdo->rollBack();

                sendResponse(false, "Ticket not found.", null, 404);
            }

            if (!in_array($ticket["status"], ["Waiting", "Called", "Skipped"], true)) {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "You cannot leave after service has started.",
                    null,
                    409
                );
            }

            $update = $pdo->prepare(
                "UPDATE queue_tickets
                 SET status = 'Cancelled'
                 WHERE id = ?"
            );

            $update->execute([$ticketId]);

            // Notify business staff
            notifyBusinessStaff(
                $pdo,
                $ticket["business_id"],
                "Customer Left Queue",
                "Customer " . $user["name"] . " left the queue. Ticket " . $ticket["ticket_number"] . " was cancelled.",
                "queue_left",
                $ticketId
            );

            $pdo->commit();

            sendResponse(true, "You have left the queue successfully.", [
                "ticket_id" => $ticketId,
                "status" => "Cancelled"
            ]);

            break;


        // BUSINESS STAFF VIEW QUEUE
        case "list":

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        sendResponse(false, "Only GET requests are allowed.", null, 405);
    }

    $businessId = getStaffBusiness($pdo, $user);

    // Get active queue tickets
    $stmt = $pdo->prepare(
        "SELECT
            q.id AS ticket_id,
            q.ticket_number,
            q.customer_id,
            u.name AS customer_name,
            u.phone AS customer_phone,
            q.status,
            q.queue_order,
            q.joined_at,
            q.called_at,
            q.service_started_at
         FROM queue_tickets q
         INNER JOIN users u ON q.customer_id = u.id
         WHERE q.business_id = ?
         AND q.queue_date = CURDATE()
         AND q.status IN ('Waiting', 'Called', 'Serving', 'Skipped')
         ORDER BY
            FIELD(q.status, 'Serving', 'Called', 'Waiting', 'Skipped'),
            q.queue_order ASC,
            q.joined_at ASC"
    );

    $stmt->execute([$businessId]);

    $tickets = $stmt->fetchAll();

    foreach ($tickets as &$ticket) {
        $ticket["ticket_id"] = (int)$ticket["ticket_id"];
        $ticket["customer_id"] = (int)$ticket["customer_id"];
        $ticket["queue_order"] = (int)$ticket["queue_order"];
    }

    unset($ticket);

    // Get queue status
    $statusStmt = $pdo->prepare(
        "SELECT queue_status
         FROM businesses
         WHERE id = ?"
    );

    $statusStmt->execute([$businessId]);

    $queueStatus = $statusStmt->fetchColumn();

    // Get today's queue statistics
    $statsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_customers,

            SUM(
                CASE WHEN status = 'Completed'
                THEN 1 ELSE 0 END
            ) AS served_today,

            SUM(
                CASE WHEN status = 'Waiting'
                THEN 1 ELSE 0 END
            ) AS waiting_count,

            SUM(
                CASE WHEN status = 'Skipped'
                THEN 1 ELSE 0 END
            ) AS skipped_count,

            ROUND(
                AVG(
                    CASE
                        WHEN status = 'Completed'
                        AND service_started_at IS NOT NULL
                        THEN TIMESTAMPDIFF(
                            MINUTE,
                            joined_at,
                            service_started_at
                        )
                    END
                )
            ) AS average_wait_minutes

         FROM queue_tickets
         WHERE business_id = ?
         AND queue_date = CURDATE()"
    );

    $statsStmt->execute([$businessId]);

    $stats = $statsStmt->fetch();

    // Get today's completed customers
    $completedStmt = $pdo->prepare(
        "SELECT
            q.id AS ticket_id,
            q.ticket_number,
            u.name AS customer_name,
            q.joined_at,
            q.service_started_at,
            TIMESTAMPDIFF(
                MINUTE,
                q.joined_at,
                q.service_started_at
            ) AS waiting_minutes
         FROM queue_tickets q
         INNER JOIN users u ON q.customer_id = u.id
         WHERE q.business_id = ?
         AND q.queue_date = CURDATE()
         AND q.status = 'Completed'
         ORDER BY q.completed_at DESC"
    );

    $completedStmt->execute([$businessId]);

    $completedTickets = $completedStmt->fetchAll();

    // Convert statistics to integers
    $stats = [
        "total_customers" => (int)($stats["total_customers"] ?? 0),
        "served_today" => (int)($stats["served_today"] ?? 0),
        "waiting_count" => (int)($stats["waiting_count"] ?? 0),
        "skipped_count" => (int)($stats["skipped_count"] ?? 0),
        "average_wait_minutes" => (int)($stats["average_wait_minutes"] ?? 0)
    ];

    foreach ($completedTickets as &$completedTicket) {
        $completedTicket["ticket_id"] = (int)$completedTicket["ticket_id"];
        $completedTicket["waiting_minutes"] =
            (int)($completedTicket["waiting_minutes"] ?? 0);
    }

    unset($completedTicket);

    // Find the current customer
    $currentlyServing = null;

    foreach ($tickets as $ticket) {
        if ($ticket["status"] === "Serving" ||
            $ticket["status"] === "Called") {
            $currentlyServing = $ticket;
            break;
        }
    }

    sendResponse(
        true,
        "Queue retrieved successfully.",
        [
            "queue_status" => $queueStatus,
            "tickets" => $tickets,
            "stats" => $stats,
            "currently_serving" => $currentlyServing,
            "completed_tickets" => $completedTickets
        ]
    );

    break;


        // CALL NEXT CUSTOMER
        case "call_next":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $pdo->beginTransaction();

            // Lock business queue
            $businessStmt = $pdo->prepare(
                "SELECT queue_status
                 FROM businesses
                 WHERE id = ?
                 FOR UPDATE"
            );

            $businessStmt->execute([$businessId]);

            $business = $businessStmt->fetch();

            if (!$business) {
                $pdo->rollBack();

                sendResponse(false, "Business not found.", null, 404);
            }

            if ($business["queue_status"] !== "open") {
                $pdo->rollBack();

                sendResponse(false, "Queue is not open.", null, 409);
            }

            // Check for an existing Called or Serving customer
            $activeStmt = $pdo->prepare(
                "SELECT id
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()
                 AND status IN ('Called', 'Serving')
                 LIMIT 1
                 FOR UPDATE"
            );

            $activeStmt->execute([$businessId]);

            if ($activeStmt->fetch()) {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "A customer is already called or being served.",
                    null,
                    409
                );
            }

            // Get next waiting customer
            $nextStmt = $pdo->prepare(
                "SELECT id, ticket_number, customer_id, queue_order
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()
                 AND status = 'Waiting'
                 ORDER BY queue_order ASC, joined_at ASC
                 LIMIT 1
                 FOR UPDATE"
            );

            $nextStmt->execute([$businessId]);

            $nextCustomer = $nextStmt->fetch();

            if (!$nextCustomer) {
                $pdo->rollBack();

                sendResponse(false, "There are no waiting customers.", null, 404);
            }

            $update = $pdo->prepare(
                "UPDATE queue_tickets
                 SET status = 'Called',
                     called_at = NOW()
                 WHERE id = ?"
            );

            $update->execute([$nextCustomer["id"]]);

            // Notify customer
            createNotification(
                $pdo,
                $nextCustomer["customer_id"],
                "Your Ticket Has Been Called",
                "Your ticket " . $nextCustomer["ticket_number"] . " has been called. Please proceed to the counter.",
                "ticket_called",
                $nextCustomer["id"],
                $businessId
            );

            $calledTimeStmt = $pdo->prepare(
                "SELECT called_at FROM queue_tickets WHERE id = ?"
            );

            $calledTimeStmt->execute([$nextCustomer["id"]]);

            $calledAt = $calledTimeStmt->fetchColumn();

            $pdo->commit();

            sendResponse(true, "Next customer called successfully.", [
                "ticket_id" => (int)$nextCustomer["id"],
                "customer_id" => (int)$nextCustomer["customer_id"],
                "ticket_number" => $nextCustomer["ticket_number"],
                "status" => "Called",
                "called_at" => $calledAt
            ]);

            break;


        // START SERVICE
        case "start_service":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $input = getRequestData();

            $ticketId = (int)($input["ticket_id"] ?? 0);

            if ($ticketId <= 0) {
                sendResponse(false, "Ticket ID is required.", null, 400);
            }

            $pdo->beginTransaction();

            $businessLock = $pdo->prepare(
                "SELECT id FROM businesses WHERE id = ? FOR UPDATE"
            );

            $businessLock->execute([$businessId]);

            $ticketStmt = $pdo->prepare(
                "SELECT id, status, ticket_number
                 FROM queue_tickets
                 WHERE id = ?
                 AND business_id = ?
                 AND queue_date = CURDATE()
                 FOR UPDATE"
            );

            $ticketStmt->execute([$ticketId, $businessId]);

            $ticket = $ticketStmt->fetch();

            if (!$ticket || $ticket["status"] !== "Called") {
                $pdo->rollBack();

                sendResponse(false, "Ticket is not currently called.", null, 409);
            }

            $servingCheck = $pdo->prepare(
                "SELECT id
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()
                 AND status = 'Serving'
                 LIMIT 1
                 FOR UPDATE"
            );

            $servingCheck->execute([$businessId]);

            if ($servingCheck->fetch()) {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "Another customer is already being served.",
                    null,
                    409
                );
            }

            $update = $pdo->prepare(
                "UPDATE queue_tickets
                 SET status = 'Serving',
                     service_started_at = NOW()
                 WHERE id = ?"
            );

            $update->execute([$ticketId]);

            $pdo->commit();

            sendResponse(true, "Service started successfully.", [
                "ticket_id" => $ticketId,
                "ticket_number" => $ticket["ticket_number"],
                "status" => "Serving"
            ]);

            break;


        // COMPLETE SERVICE
        case "complete":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $input = getRequestData();

            $ticketId = (int)($input["ticket_id"] ?? 0);

            if ($ticketId <= 0) {
                sendResponse(false, "Ticket ID is required.", null, 400);
            }

            $pdo->beginTransaction();

            $businessLock = $pdo->prepare(
                "SELECT id FROM businesses WHERE id = ? FOR UPDATE"
            );

            $businessLock->execute([$businessId]);

            $stmt = $pdo->prepare(
                "SELECT id, status, ticket_number, customer_id
                 FROM queue_tickets
                 WHERE id = ?
                 AND business_id = ?
                 AND queue_date = CURDATE()
                 FOR UPDATE"
            );

            $stmt->execute([$ticketId, $businessId]);

            $ticket = $stmt->fetch();

            if (!$ticket || $ticket["status"] !== "Serving") {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "Ticket is not currently being served.",
                    null,
                    409
                );
            }

            $update = $pdo->prepare(
                "UPDATE queue_tickets
                 SET status = 'Completed',
                     completed_at = NOW()
                 WHERE id = ?"
            );

            $update->execute([$ticketId]);

            // Notify customer
            createNotification(
                $pdo,
                $ticket["customer_id"],
                "Service Completed",
                "Your service for ticket " . $ticket["ticket_number"] . " has been completed. Thank you for using Q-Less.",
                "ticket_completed",
                $ticketId,
                $businessId
            );

            $pdo->commit();

            sendResponse(true, "Service completed successfully.", [
                "ticket_id" => $ticketId,
                "ticket_number" => $ticket["ticket_number"],
                "status" => "Completed"
            ]);

            break;


        // SKIP CUSTOMER
        case "skip":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $input = getRequestData();

            $ticketId = (int)($input["ticket_id"] ?? 0);

            if ($ticketId <= 0) {
                sendResponse(false, "Ticket ID is required.", null, 400);
            }

            $pdo->beginTransaction();

            $businessLock = $pdo->prepare(
                "SELECT id FROM businesses WHERE id = ? FOR UPDATE"
            );

            $businessLock->execute([$businessId]);

            $stmt = $pdo->prepare(
                "SELECT id, status, ticket_number, customer_id
                 FROM queue_tickets
                 WHERE id = ?
                 AND business_id = ?
                 AND queue_date = CURDATE()
                 FOR UPDATE"
            );

            $stmt->execute([$ticketId, $businessId]);

            $ticket = $stmt->fetch();

            if (
                !$ticket ||
                !in_array($ticket["status"], ["Called", "Serving"], true)
            ) {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "Only a called or serving customer can be skipped.",
                    null,
                    409
                );
            }

            $update = $pdo->prepare(
                "UPDATE queue_tickets
                 SET status = 'Skipped'
                 WHERE id = ?"
            );

            $update->execute([$ticketId]);

            // Notify customer
            createNotification(
                $pdo,
                $ticket["customer_id"],
                "Your Ticket Has Been Skipped",
                "Your ticket " . $ticket["ticket_number"] . " has been skipped by the business staff.",
                "ticket_skipped",
                $ticketId,
                $businessId
            );

            $pdo->commit();

            sendResponse(true, "Customer skipped successfully.", [
                "ticket_id" => $ticketId,
                "ticket_number" => $ticket["ticket_number"],
                "status" => "Skipped"
            ]);

            break;


        // RETURN SKIPPED CUSTOMER TO QUEUE
        case "return_to_queue":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $input = getRequestData();

            $ticketId = (int)($input["ticket_id"] ?? 0);
            $originalPosition = $input["original_position"] ?? true;

            if ($ticketId <= 0) {
                sendResponse(false, "Ticket ID is required.", null, 400);
            }

            if (!is_bool($originalPosition)) {
                sendResponse(false, "original_position must be true or false.", null, 400);
            }

            $pdo->beginTransaction();

            $businessLock = $pdo->prepare(
                "SELECT id FROM businesses WHERE id = ? FOR UPDATE"
            );

            $businessLock->execute([$businessId]);

            $stmt = $pdo->prepare(
                "SELECT id, status, queue_order, ticket_number, customer_id
                 FROM queue_tickets
                 WHERE id = ?
                 AND business_id = ?
                 AND queue_date = CURDATE()
                 FOR UPDATE"
            );

            $stmt->execute([$ticketId, $businessId]);

            $ticket = $stmt->fetch();

            if (!$ticket || $ticket["status"] !== "Skipped") {
                $pdo->rollBack();

                sendResponse(false, "Ticket is not in skipped status.", null, 409);
            }

            if ($originalPosition) {

                $update = $pdo->prepare(
                    "UPDATE queue_tickets
                     SET status = 'Waiting',
                         called_at = NULL,
                         service_started_at = NULL
                     WHERE id = ?"
                );

                $update->execute([$ticketId]);

                $queueOrder = (int)$ticket["queue_order"];

            } else {

                $orderStmt = $pdo->prepare(
                    "SELECT COALESCE(MAX(queue_order), 0) + 1
                     FROM queue_tickets
                     WHERE business_id = ?
                     AND queue_date = CURDATE()
                     AND status IN ('Waiting', 'Skipped')"
                );

                $orderStmt->execute([$businessId]);

                $queueOrder = (int)$orderStmt->fetchColumn();

                $update = $pdo->prepare(
                    "UPDATE queue_tickets
                     SET status = 'Waiting',
                         queue_order = ?,
                         joined_at = NOW(),
                         called_at = NULL,
                         service_started_at = NULL
                     WHERE id = ?"
                );

                $update->execute([$queueOrder, $ticketId]);
            }

            // Notify customer
            createNotification(
                $pdo,
                $ticket["customer_id"],
                "Ticket Returned to Queue",
                "Your ticket " . $ticket["ticket_number"] . " has been returned to the waiting queue.",
                "ticket_returned",
                $ticketId,
                $businessId
            );

            $pdo->commit();

            sendResponse(true, "Customer returned to the queue.", [
                "ticket_id" => $ticketId,
                "ticket_number" => $ticket["ticket_number"],
                "queue_order" => $queueOrder,
                "status" => "Waiting"
            ]);

            break;


        // STAFF CANCELS A CALLED CUSTOMER
        case "cancel":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $input = getRequestData();

            $ticketId = (int)($input["ticket_id"] ?? 0);

            if ($ticketId <= 0) {
                sendResponse(false, "Ticket ID is required.", null, 400);
            }

            $pdo->beginTransaction();

            $businessLock = $pdo->prepare(
                "SELECT id FROM businesses WHERE id = ? FOR UPDATE"
            );

            $businessLock->execute([$businessId]);

            $stmt = $pdo->prepare(
                "SELECT id, status, ticket_number, customer_id
                 FROM queue_tickets
                 WHERE id = ?
                 AND business_id = ?
                 AND queue_date = CURDATE()
                 FOR UPDATE"
            );

            $stmt->execute([$ticketId, $businessId]);

            $ticket = $stmt->fetch();

            if (!$ticket || $ticket["status"] !== "Called") {
                $pdo->rollBack();

                sendResponse(
                    false,
                    "Only a called customer can be cancelled by staff.",
                    null,
                    409
                );
            }

            $update = $pdo->prepare(
                "UPDATE queue_tickets
                 SET status = 'Cancelled'
                 WHERE id = ?"
            );

            $update->execute([$ticketId]);

            // Notify customer
            createNotification(
                $pdo,
                $ticket["customer_id"],
                "Your Ticket Has Been Cancelled",
                "Your ticket " . $ticket["ticket_number"] . " has been cancelled by the business staff.",
                "ticket_cancelled",
                $ticketId,
                $businessId
            );

            $pdo->commit();

            sendResponse(true, "Called ticket cancelled successfully.", [
                "ticket_id" => $ticketId,
                "status" => "Cancelled"
            ]);

            break;


        // PAUSE, RESUME, CLOSE OR REOPEN QUEUE
        case "pause":
        case "resume":
        case "close":
        case "reopen":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $businessId = getStaffBusiness($pdo, $user);

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT queue_status
                 FROM businesses
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$businessId]);

            $business = $stmt->fetch();

            if (!$business) {
                $pdo->rollBack();

                sendResponse(false, "Business not found.", null, 404);
            }

            $currentStatus = $business["queue_status"];

            if ($action === "pause") {

                if ($currentStatus !== "open") {
                    $pdo->rollBack();

                    sendResponse(false, "Only an open queue can be paused.", null, 409);
                }

                $newStatus = "paused";

                $notificationTitle = "Queue Paused";
                $notificationMessage = "The business has temporarily paused its queue.";
                $notificationType = "queue_paused";

            } elseif ($action === "resume") {

                if ($currentStatus !== "paused") {
                    $pdo->rollBack();

                    sendResponse(false, "Only a paused queue can be resumed.", null, 409);
                }

                $newStatus = "open";

                $notificationTitle = "Queue Resumed";
                $notificationMessage = "The business queue is now open again.";
                $notificationType = "queue_resumed";

            } elseif ($action === "close") {

                if ($currentStatus !== "open") {
                    $pdo->rollBack();

                    sendResponse(false, "Only an open queue can be closed.", null, 409);
                }

                $newStatus = "closed";

                $notificationTitle = "Queue Closed";
                $notificationMessage = "The business has closed its queue.";
                $notificationType = "queue_closed";

            } else {

                if ($currentStatus !== "closed") {
                    $pdo->rollBack();

                    sendResponse(false, "Only a closed queue can be reopened.", null, 409);
                }

                $newStatus = "open";

                $notificationTitle = "Queue Reopened";
                $notificationMessage = "The business queue has reopened and is accepting customers.";
                $notificationType = "queue_reopened";
            }

            $update = $pdo->prepare(
                "UPDATE businesses
                 SET queue_status = ?
                 WHERE id = ?"
            );

            $update->execute([$newStatus, $businessId]);

            // Notify customers who have active tickets
            notifyQueueCustomers(
                $pdo,
                $businessId,
                $notificationTitle,
                $notificationMessage,
                $notificationType
            );

            $pdo->commit();

            sendResponse(true, "Queue status updated successfully.", [
                "business_id" => $businessId,
                "previous_status" => $currentStatus,
                "queue_status" => $newStatus
            ]);

            break;


        default:

            sendResponse(false, "Invalid queue action.", null, 400);

    }

} catch (PDOException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse(false, "Queue operation failed.", null, 500);

}
?>