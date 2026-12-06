<?php

require_once "../config/database.php";
require_once "../helpers/response.php";
require_once "../helpers/auth.php";

header("Content-Type: application/json");

$action = $_GET["action"] ?? "";

try {

    /*
    |--------------------------------------------------------------------------
    | BUSINESS APPLICATION STATUS
    |--------------------------------------------------------------------------
    */

    if ($action === "business_status") {

        if ($_SERVER["REQUEST_METHOD"] !== "GET") {
            sendResponse(false, "Only GET requests are allowed.", null, 405);
        }

        $user = requireAuth($pdo);
        requireRole($user, ["business"]);

        $stmt = $pdo->prepare(
            "SELECT
                b.id AS business_id,
                b.name AS business_name,
                b.approval_status,
                b.rejection_reason,
                b.reviewed_at
             FROM businesses b
             WHERE b.id = ?
             AND b.owner_id = ?
             LIMIT 1"
        );

        $stmt->execute([
            $user["business_id"],
            $user["id"]
        ]);

        $business = $stmt->fetch();

        if (!$business) {
            sendResponse(false, "Business application not found.", null, 404);
        }

        sendResponse(true, "Business application status retrieved.", [
            "business_id" => (int)$business["business_id"],
            "business_name" => $business["business_name"],
            "approval_status" => $business["approval_status"],
            "rejection_reason" => $business["rejection_reason"],
            "reviewed_at" => $business["reviewed_at"]
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | ALL OTHER AUTH ACTIONS REQUIRE POST
    |--------------------------------------------------------------------------
    */

    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        sendResponse(false, "Only POST requests are allowed.", null, 405);
    }

    $input = json_decode(file_get_contents("php://input"), true);

    if (!is_array($input)) {
        sendResponse(false, "Invalid JSON data.", null, 400);
    }


    switch ($action) {

        /*
        |--------------------------------------------------------------------------
        | CUSTOMER REGISTRATION
        |--------------------------------------------------------------------------
        */

        case "register":

            $name = trim($input["name"] ?? "");
            $email = trim($input["email"] ?? "");
            $phone = trim($input["phone"] ?? "");
            $password = $input["password"] ?? "";

            if ($name === "" || $email === "" || $password === "") {
                sendResponse(false, "Name, email and password are required.", null, 400);
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                sendResponse(false, "Invalid email address.", null, 400);
            }

            if (strlen($password) < 8) {
                sendResponse(false, "Password must be at least 8 characters.", null, 400);
            }

            $check = $pdo->prepare(
                "SELECT id FROM users
                 WHERE email = ?
                 OR (phone = ? AND ? <> '')
                 LIMIT 1"
            );

            $check->execute([$email, $phone, $phone]);

            if ($check->fetch()) {
                sendResponse(false, "Email or phone number already registered.", null, 409);
            }

            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare(
                "INSERT INTO users (name, email, phone, password, role)
                 VALUES (?, ?, ?, ?, 'customer')"
            );

            $stmt->execute([
                $name,
                $email,
                $phone !== "" ? $phone : null,
                $hashedPassword
            ]);

            sendResponse(true, "Registration successful.", [
                "user_id" => (int)$pdo->lastInsertId(),
                "name" => $name,
                "email" => $email,
                "role" => "customer"
            ], 201);

            break;


        /*
        |--------------------------------------------------------------------------
        | BUSINESS REGISTRATION
        |--------------------------------------------------------------------------
        */

        case "business_register":

            $ownerName = trim($input["name"] ?? "");
            $email = trim($input["email"] ?? "");
            $ownerPhone = trim($input["phone"] ?? "");
            $password = $input["password"] ?? "";

            $businessName = trim($input["business_name"] ?? "");
            $category = trim($input["category"] ?? "");
            $address = trim($input["address"] ?? "");
            $description = trim($input["description"] ?? "");
            $businessPhone = trim($input["business_phone"] ?? "");
            $openingHours = trim($input["opening_hours"] ?? "");
            $averageTime = (int)($input["average_service_time"] ?? 5);

            if (
                $ownerName === "" ||
                $email === "" ||
                $password === "" ||
                $businessName === ""
            ) {
                sendResponse(
                    false,
                    "Owner name, email, password and business name are required.",
                    null,
                    400
                );
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                sendResponse(false, "Invalid email address.", null, 400);
            }

            if (strlen($password) < 8) {
                sendResponse(false, "Password must be at least 8 characters.", null, 400);
            }

            if ($averageTime <= 0) {
                sendResponse(false, "Average service time must be greater than zero.", null, 400);
            }

            // Check email and phone availability.
            $check = $pdo->prepare(
                "SELECT id FROM users
                 WHERE email = ?
                 OR (phone = ? AND ? <> '')
                 LIMIT 1"
            );

            $check->execute([
                $email,
                $ownerPhone,
                $ownerPhone
            ]);

            if ($check->fetch()) {
                sendResponse(false, "Email or phone number already registered.", null, 409);
            }

            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            /*
             * Generate a unique business code.
             * This is the code customers can use to identify the business.
             */
            do {
                $businessCode = "QL-" . strtoupper(bin2hex(random_bytes(5)));

                $codeCheck = $pdo->prepare(
                    "SELECT id FROM businesses WHERE business_code = ? LIMIT 1"
                );

                $codeCheck->execute([$businessCode]);

            } while ($codeCheck->fetch());


            /*
             * Both records must be created together.
             * If either insert fails, the transaction is rolled back.
             */

            $pdo->beginTransaction();

            // 1. Create the business owner's user account.
            $userStmt = $pdo->prepare(
                "INSERT INTO users
                    (name, email, phone, password, role, business_id)
                 VALUES (?, ?, ?, ?, 'business', NULL)"
            );

            $userStmt->execute([
                $ownerName,
                $email,
                $ownerPhone !== "" ? $ownerPhone : null,
                $hashedPassword
            ]);

            $ownerId = (int)$pdo->lastInsertId();


            // 2. Create the business application.
            $businessStmt = $pdo->prepare(
                "INSERT INTO businesses
                (
                    owner_id,
                    business_code,
                    name,
                    category,
                    address,
                    description,
                    phone,
                    opening_hours,
                    average_service_time,
                    approval_status
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')"
            );

            $businessStmt->execute([
                $ownerId,
                $businessCode,
                $businessName,
                $category !== "" ? $category : null,
                $address !== "" ? $address : null,
                $description !== "" ? $description : null,
                $businessPhone !== "" ? $businessPhone : null,
                $openingHours !== "" ? $openingHours : null,
                $averageTime
            ]);

            $businessId = (int)$pdo->lastInsertId();


            // 3. Link the owner's account to the newly created business.
            $linkStmt = $pdo->prepare(
                "UPDATE users
                 SET business_id = ?
                 WHERE id = ?"
            );

            $linkStmt->execute([
                $businessId,
                $ownerId
            ]);

            $pdo->commit();

            sendResponse(true, "Business application submitted successfully. Await admin approval.", [
                "user_id" => $ownerId,
                "business_id" => $businessId,
                "business_code" => $businessCode,
                "business_name" => $businessName,
                "role" => "business",
                "approval_status" => "pending"
            ], 201);

            break;


        /*
        |--------------------------------------------------------------------------
        | USER LOGIN
        |--------------------------------------------------------------------------
        */

        case "login":

            $email = trim($input["email"] ?? "");
            $password = $input["password"] ?? "";

            if ($email === "" || $password === "") {
                sendResponse(false, "Email and password are required.", null, 400);
            }

            $stmt = $pdo->prepare(
                "SELECT
                    u.id,
                    u.name,
                    u.email,
                    u.password,
                    u.role,
                    u.business_id,
                    b.approval_status,
                    b.rejection_reason,
                    b.name AS business_name
                 FROM users u
                 LEFT JOIN businesses b ON b.id = u.business_id
                 WHERE u.email = ?
                 LIMIT 1"
            );

            $stmt->execute([$email]);

            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user["password"])) {
                sendResponse(false, "Invalid email or password.", null, 401);
            }

            $token = bin2hex(random_bytes(32));

            $hashedToken = hash("sha256", $token);

            $expiry = date(
                "Y-m-d H:i:s",
                time() + (30 * 24 * 60 * 60)
            );

            $update = $pdo->prepare(
                "UPDATE users
                 SET api_token = ?, token_expiry = ?
                 WHERE id = ?"
            );

            $update->execute([
                $hashedToken,
                $expiry,
                $user["id"]
            ]);

            sendResponse(true, "Login successful.", [
                "user" => [
                    "id" => (int)$user["id"],
                    "name" => $user["name"],
                    "email" => $user["email"],
                    "role" => $user["role"],
                    "business_id" => $user["business_id"]
                        ? (int)$user["business_id"]
                        : null,
                    "business_name" => $user["business_name"],
                    "approval_status" => $user["approval_status"],
                    "rejection_reason" => $user["rejection_reason"]
                ],
                "token" => $token,
                "token_expiry" => $expiry
            ]);

            break;


        default:

            sendResponse(false, "Invalid authentication action.", null, 400);

    }

} catch (PDOException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Log the actual error on the server, not in the API response.
    error_log("Authentication error: " . $e->getMessage());

    if ($e->getCode() === "23000") {
        sendResponse(false, "Email, phone number or business code already exists.", null, 409);
    }

    sendResponse(false, "Authentication operation failed.", null, 500);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Authentication error: " . $e->getMessage());

    sendResponse(false, "Authentication operation failed.", null, 500);
}
?>