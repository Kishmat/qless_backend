<?php

require_once "../config/database.php";
require_once "../helpers/response.php";
require_once "../helpers/auth.php";

header("Content-Type: application/json");

$action = $_GET["action"] ?? "";

try {

    switch ($action) {

        // GET ALL BUSINESSES
        case "list":

            if ($_SERVER["REQUEST_METHOD"] !== "GET") {
                sendResponse(false, "Only GET requests are allowed.", null, 405);
            }

            $stmt = $pdo->query(
                "SELECT
                    b.id,
                    b.business_code,
                    b.name,
                    b.category,
                    b.address,
                    b.description,
                    b.phone,
                    b.average_service_time,
                    b.queue_status,
                    b.opening_hours,

                    (
                        SELECT COUNT(*)
                        FROM queue_tickets q
                        WHERE q.business_id = b.id
                        AND q.queue_date = CURDATE()
                        AND q.status = 'Waiting'
                    ) AS waiting_customers,

                    (
                        SELECT ticket_number
                        FROM queue_tickets q
                        WHERE q.business_id = b.id
                        AND q.queue_date = CURDATE()
                        AND q.status = 'Serving'
                        LIMIT 1
                    ) AS currently_serving

                FROM businesses b
                WHERE b.approval_status = 'approved'
                ORDER BY b.name ASC"
            );

            $businesses = $stmt->fetchAll();

            foreach ($businesses as &$business) {
                $business["id"] = (int)$business["id"];
                $business["average_service_time"] =
                    (int)$business["average_service_time"];
                $business["waiting_customers"] =
                    (int)$business["waiting_customers"];
                $business["is_open"] =
                    $business["queue_status"] === "open";
            }

            unset($business);

            sendResponse(
                true,
                "Businesses retrieved successfully.",
                $businesses
            );

            break;


        // GET BUSINESS DETAILS
        case "details":

            if ($_SERVER["REQUEST_METHOD"] !== "GET") {
                sendResponse(false, "Only GET requests are allowed.", null, 405);
            }

            $id = $_GET["id"] ?? null;
            $code = $_GET["business_code"] ?? null;

            if (!$id && !$code) {
                sendResponse(false, "Business ID or business code is required.", null, 400);
            }

            if ($id) {
                $stmt = $pdo->prepare(
                    "SELECT * FROM businesses WHERE id = ? AND approval_status = 'approved' LIMIT 1"
                );

                $stmt->execute([$id]);

            } else {
                $stmt = $pdo->prepare(
                    "SELECT * FROM businesses WHERE business_code = ? AND approval_status = 'approved' LIMIT 1"
                );

                $stmt->execute([$code]);
            }

            $business = $stmt->fetch();

            if (!$business) {
                sendResponse(false, "Business not found.", null, 404);
            }

            $businessId = $business["id"];

            $countStmt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()
                 AND status = 'Waiting'"
            );

            $countStmt->execute([$businessId]);

            $business["waiting_customers"] = (int)$countStmt->fetchColumn();

            $servingStmt = $pdo->prepare(
                "SELECT ticket_number
                 FROM queue_tickets
                 WHERE business_id = ?
                 AND queue_date = CURDATE()
                 AND status = 'Serving'
                 LIMIT 1"
            );

            $servingStmt->execute([$businessId]);

            $business["currently_serving"] = $servingStmt->fetchColumn() ?: null;

            $business["id"] = (int)$business["id"];
            $business["average_service_time"] =
                (int)$business["average_service_time"];
            $business["is_open"] = $business["queue_status"] === "open";

            sendResponse(
                true,
                "Business details retrieved successfully.",
                $business
            );

            break;
        
        // GET LOGGED-IN BUSINESS PROFILE
case "my_profile":

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        sendResponse(false, "Only GET requests are allowed.", null, 405);
    }

    $user = requireAuth($pdo);
    requireRole($user, ["business"]);

    $businessId = (int)($user["business_id"] ?? 0);

    if ($businessId <= 0) {
        sendResponse(false, "No business is linked to this account.", null, 404);
    }

    $stmt = $pdo->prepare(
        "SELECT
            id,
            business_code,
            name,
            category,
            address,
            description,
            phone,
            average_service_time,
            opening_hours,
            queue_status,
            approval_status
         FROM businesses
         WHERE id = ?
         AND owner_id = ?
         LIMIT 1"
    );

    $stmt->execute([
        $businessId,
        $user["id"]
    ]);

    $business = $stmt->fetch();

    if (!$business) {
        sendResponse(false, "Business not found.", null, 404);
    }

    $business["id"] = (int)$business["id"];
    $business["average_service_time"] =
        (int)$business["average_service_time"];

    sendResponse(
        true,
        "Business profile retrieved successfully.",
        $business
    );

    break;


    // UPDATE LOGGED-IN BUSINESS PROFILE
    case "update_my_profile":

        if ($_SERVER["REQUEST_METHOD"] !== "POST") {
            sendResponse(false, "Only POST requests are allowed.", null, 405);
        }

        $user = requireAuth($pdo);
        requireRole($user, ["business"]);

        $businessId = (int)($user["business_id"] ?? 0);

        if ($businessId <= 0) {
            sendResponse(false, "No business is linked to this account.", null, 404);
        }

        $input = json_decode(file_get_contents("php://input"), true);

        if (!is_array($input)) {
            sendResponse(false, "Invalid JSON data.", null, 400);
        }

        // Owners can only modify these profile fields.
        $allowedFields = [
            "name",
            "category",
            "address",
            "description",
            "phone",
            "opening_hours",
            "average_service_time"
        ];

        $updates = [];
        $values = [];

        foreach ($allowedFields as $field) {

            if (array_key_exists($field, $input)) {

                $value = $input[$field];

                if (is_string($value)) {
                    $value = trim($value);
                }

                if ($field === "name" && $value === "") {
                    sendResponse(false, "Business name cannot be empty.", null, 400);
                }

                if ($field === "average_service_time") {
                    $value = filter_var($value, FILTER_VALIDATE_INT);

                    if ($value === false || $value <= 0) {
                        sendResponse(
                            false,
                            "Average service time must be greater than zero.",
                            null,
                            400
                        );
                    }
                }

                $updates[] = "$field = ?";
                $values[] = $value;
            }
        }

        if (empty($updates)) {
            sendResponse(
                false,
                "No business information provided to update.",
                null,
                400
            );
        }

        $values[] = $businessId;
        $values[] = $user["id"];

        $stmt = $pdo->prepare(
            "UPDATE businesses
            SET " . implode(", ", $updates) . "
            WHERE id = ?
            AND owner_id = ?"
        );

        $stmt->execute($values);

        sendResponse(
            true,
            "Business profile updated successfully.",
            [
                "business_id" => $businessId
            ]
        );

        break;
        

        // GET PENDING BUSINESS APPLICATIONS
        case "applications":

            if ($_SERVER["REQUEST_METHOD"] !== "GET") {
                sendResponse(false, "Only GET requests are allowed.", null, 405);
            }

            $user = requireAuth($pdo);
            requireRole($user, ["admin"]);

            $stmt = $pdo->query(
                "SELECT
                    b.id AS business_id,
                    b.owner_id,
                    b.business_code,
                    b.name AS business_name,
                    b.category,
                    b.address,
                    b.description,
                    b.phone AS business_phone,
                    b.opening_hours,
                    b.average_service_time,
                    b.approval_status,
                    b.created_at AS application_date,
                    u.name AS owner_name,
                    u.email AS owner_email,
                    u.phone AS owner_phone
                 FROM businesses b
                 INNER JOIN users u ON u.id = b.owner_id
                 WHERE b.approval_status = 'pending'
                 ORDER BY b.created_at ASC"
            );

            $applications = $stmt->fetchAll();

            foreach ($applications as &$application) {
                $application["business_id"] = (int)$application["business_id"];
                $application["owner_id"] = (int)$application["owner_id"];
                $application["average_service_time"] =
                    (int)$application["average_service_time"];
            }

            unset($application);

            sendResponse(
                true,
                "Pending business applications retrieved successfully.",
                $applications
            );

            break;


        // APPROVE BUSINESS APPLICATION
        case "approve":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $user = requireAuth($pdo);
            requireRole($user, ["admin"]);

            $input = json_decode(file_get_contents("php://input"), true);

            if (!is_array($input)) {
                sendResponse(false, "Invalid JSON data.", null, 400);
            }

            $businessId = (int)($input["business_id"] ?? 0);

            if ($businessId <= 0) {
                sendResponse(false, "Business ID is required.", null, 400);
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT id, owner_id, approval_status
                 FROM businesses
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$businessId]);

            $business = $stmt->fetch();

            if (!$business) {
                $pdo->rollBack();
                sendResponse(false, "Business application not found.", null, 404);
            }

            if ($business["approval_status"] !== "pending") {
                $pdo->rollBack();
                sendResponse(false, "This application has already been reviewed.", null, 409);
            }

            $update = $pdo->prepare(
                "UPDATE businesses
                 SET approval_status = 'approved',
                     rejection_reason = NULL,
                     reviewed_at = NOW(),
                     reviewed_by = ?
                 WHERE id = ?"
            );

            $update->execute([
                $user["id"],
                $businessId
            ]);

            $pdo->commit();

            sendResponse(true, "Business application approved successfully.", [
                "business_id" => $businessId,
                "owner_id" => (int)$business["owner_id"],
                "approval_status" => "approved"
            ]);

            break;


        // REJECT BUSINESS APPLICATION
        case "reject":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $user = requireAuth($pdo);
            requireRole($user, ["admin"]);

            $input = json_decode(file_get_contents("php://input"), true);

            if (!is_array($input)) {
                sendResponse(false, "Invalid JSON data.", null, 400);
            }

            $businessId = (int)($input["business_id"] ?? 0);
            $reason = trim($input["reason"] ?? "");

            if ($businessId <= 0) {
                sendResponse(false, "Business ID is required.", null, 400);
            }

            if ($reason === "") {
                sendResponse(false, "A rejection reason is required.", null, 400);
            }

            if (strlen($reason) > 500) {
                sendResponse(false, "Rejection reason cannot exceed 500 characters.", null, 400);
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT id, owner_id, approval_status
                 FROM businesses
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$businessId]);

            $business = $stmt->fetch();

            if (!$business) {
                $pdo->rollBack();
                sendResponse(false, "Business application not found.", null, 404);
            }

            if ($business["approval_status"] !== "pending") {
                $pdo->rollBack();
                sendResponse(false, "This application has already been reviewed.", null, 409);
            }

            $update = $pdo->prepare(
                "UPDATE businesses
                 SET approval_status = 'rejected',
                     rejection_reason = ?,
                     reviewed_at = NOW(),
                     reviewed_by = ?
                 WHERE id = ?"
            );

            $update->execute([
                $reason,
                $user["id"],
                $businessId
            ]);

            $pdo->commit();

            sendResponse(true, "Business application rejected.", [
                "business_id" => $businessId,
                "owner_id" => (int)$business["owner_id"],
                "approval_status" => "rejected",
                "rejection_reason" => $reason
            ]);

            break;


        // CREATE BUSINESS
        case "create":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $user = requireAuth($pdo);
            requireRole($user, ["admin"]);

            $input = json_decode(file_get_contents("php://input"), true);

            if (!is_array($input)) {
                sendResponse(false, "Invalid JSON data.", null, 400);
            }

            $ownerId = (int)($input["owner_id"] ?? 0);
            $businessCode = trim($input["business_code"] ?? "");
            $name = trim($input["name"] ?? "");
            $category = trim($input["category"] ?? "");
            $address = trim($input["address"] ?? "");
            $description = trim($input["description"] ?? "");
            $phone = trim($input["phone"] ?? "");
            $openingHours = trim($input["opening_hours"] ?? "");
            $averageTime = (int)($input["average_service_time"] ?? 5);

            if (
                $ownerId <= 0 ||
                $businessCode === "" ||
                $name === ""
            ) {
                sendResponse(
                    false,
                    "Owner ID, business code and business name are required.",
                    null,
                    400
                );
            }

            if ($averageTime <= 0) {
                sendResponse(false, "Average service time must be greater than zero.", null, 400);
            }

            // Check business owner account
            $ownerStmt = $pdo->prepare(
                "SELECT id FROM users
                 WHERE id = ?
                 AND role = 'business'
                 AND business_id IS NULL
                 LIMIT 1"
            );

            $ownerStmt->execute([$ownerId]);

            if (!$ownerStmt->fetch()) {
                sendResponse(
                    false,
                    "Invalid owner account or owner is already assigned to a business.",
                    null,
                    400
                );
            }

            $pdo->beginTransaction();

            // Insert business
            $stmt = $pdo->prepare(
                "INSERT INTO businesses
                (
                    owner_id,
                    business_code,
                    name,
                    category,
                    address,
                    description,
                    phone,
                    average_service_time,
                    opening_hours
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $ownerId,
                $businessCode,
                $name,
                $category,
                $address,
                $description,
                $phone,
                $averageTime,
                $openingHours
            ]);

            $businessId = (int)$pdo->lastInsertId();

            // Link owner account to the new business
            $updateOwner = $pdo->prepare(
                "UPDATE users SET business_id = ? WHERE id = ?"
            );

            $updateOwner->execute([$businessId, $ownerId]);

            $pdo->commit();

            sendResponse(
                true,
                "Business created successfully.",
                [
                    "business_id" => $businessId,
                    "business_code" => $businessCode,
                    "name" => $name,
                    "owner_id" => $ownerId
                ],
                201
            );

            break;


        // UPDATE BUSINESS
        case "update":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $user = requireAuth($pdo);
            requireRole($user, ["admin"]);

            $input = json_decode(file_get_contents("php://input"), true);

            if (!is_array($input)) {
                sendResponse(false, "Invalid JSON data.", null, 400);
            }

            $id = (int)($input["id"] ?? 0);

            if ($id <= 0) {
                sendResponse(false, "Business ID is required.", null, 400);
            }

            $allowedFields = [
                "business_code",
                "name",
                "category",
                "address",
                "description",
                "phone",
                "average_service_time",
                "opening_hours",
                "queue_status"
            ];

            $updates = [];
            $values = [];

            foreach ($allowedFields as $field) {

                if (array_key_exists($field, $input)) {

                    $value = $input[$field];

                    if ($field === "name" || $field === "business_code") {
                        $value = trim((string)$value);

                        if ($value === "") {
                            sendResponse(false, "$field cannot be empty.", null, 400);
                        }
                    }

                    if ($field === "average_service_time") {
                        $value = (int)$value;

                        if ($value <= 0) {
                            sendResponse(false, "Average service time must be greater than zero.", null, 400);
                        }
                    }

                    if ($field === "queue_status") {
                        if (!in_array($value, ["open", "paused", "closed"], true)) {
                            sendResponse(false, "Invalid queue status.", null, 400);
                        }
                    }

                    $updates[] = "$field = ?";
                    $values[] = $value;
                }
            }

            if (empty($updates)) {
                sendResponse(false, "No business information provided to update.", null, 400);
            }

            $values[] = $id;

            $stmt = $pdo->prepare(
                "UPDATE businesses
                 SET " . implode(", ", $updates) . "
                 WHERE id = ?"
            );

            $stmt->execute($values);

            if ($stmt->rowCount() === 0) {

                $check = $pdo->prepare(
                    "SELECT id FROM businesses WHERE id = ?"
                );

                $check->execute([$id]);

                if (!$check->fetch()) {
                    sendResponse(false, "Business not found.", null, 404);
                }
            }

            sendResponse(true, "Business updated successfully.", [
                "business_id" => $id
            ]);

            break;


        // DELETE BUSINESS
        case "delete":

            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                sendResponse(false, "Only POST requests are allowed.", null, 405);
            }

            $user = requireAuth($pdo);
            requireRole($user, ["admin"]);

            $input = json_decode(file_get_contents("php://input"), true);

            if (!is_array($input)) {
                sendResponse(false, "Invalid JSON data.", null, 400);
            }

            $id = (int)($input["id"] ?? 0);

            if ($id <= 0) {
                sendResponse(false, "Business ID is required.", null, 400);
            }

            $check = $pdo->prepare(
                "SELECT id, owner_id FROM businesses WHERE id = ?"
            );

            $check->execute([$id]);

            $business = $check->fetch();

            if (!$business) {
                sendResponse(false, "Business not found.", null, 404);
            }

            // Do not delete businesses with existing ticket history
            $ticketCheck = $pdo->prepare(
                "SELECT COUNT(*) FROM queue_tickets WHERE business_id = ?"
            );

            $ticketCheck->execute([$id]);

            if ($ticketCheck->fetchColumn() > 0) {
                sendResponse(
                    false,
                    "Business cannot be deleted because it has ticket records.",
                    null,
                    409
                );
            }

            // Check notification references
            $notificationCheck = $pdo->prepare(
                "SELECT COUNT(*) FROM notifications WHERE business_id = ?"
            );

            $notificationCheck->execute([$id]);

            if ($notificationCheck->fetchColumn() > 0) {
                sendResponse(
                    false,
                    "Business cannot be deleted because it has notification records.",
                    null,
                    409
                );
            }

            $pdo->beginTransaction();

            // Unlink business owner
            $updateOwner = $pdo->prepare(
                "UPDATE users SET business_id = NULL WHERE business_id = ?"
            );

            $updateOwner->execute([$id]);

            // Delete business
            $delete = $pdo->prepare(
                "DELETE FROM businesses WHERE id = ?"
            );

            $delete->execute([$id]);

            $pdo->commit();

            sendResponse(true, "Business deleted successfully.", [
                "business_id" => $id
            ]);

            break;


        default:

            sendResponse(false, "Invalid business action.", null, 400);

    }

} catch (PDOException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse(false, "Business operation failed.", null, 500);

}
?>