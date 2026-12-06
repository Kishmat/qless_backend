<?php

require_once __DIR__ . "/includes/bootstrap.php";

if (
    !empty($_SESSION["admin_id"]) &&
    ($_SESSION["admin_role"] ?? "") === "admin"
) {
    header("Location: index.php");
    exit;
}

$error = "";

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrf)) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $email = trim($_POST["email"] ?? "");
        $password = $_POST["password"] ?? "";

        if ($email === "" || $password === "") {
            $error = "Please enter your email and password.";
        } else {

            $result = callApi(
                "auth.php?action=login",
                "POST",
                [
                    "email" => $email,
                    "password" => $password
                ]
            );

            if (
                !empty($result["success"]) &&
                ($result["data"]["user"]["role"] ?? "") === "admin"
            ) {

                $user = $result["data"]["user"];
                $token = $result["data"]["token"] ?? "";

                if ($token === "") {
                    $error = "Authentication token was not returned.";
                } else {

                    session_regenerate_id(true);

                    $_SESSION["admin_id"] = $user["id"];
                    $_SESSION["admin_name"] = $user["name"];
                    $_SESSION["admin_email"] = $user["email"];
                    $_SESSION["admin_role"] = $user["role"];
                    $_SESSION["api_token"] = $token;

                    unset($_SESSION["csrf_token"]);

                    header("Location: index.php");
                    exit;
                }

            } else {
                $error = $result["message"] ?? "Login failed.";

                if (($result["data"]["user"]["role"] ?? "") !== "admin"
                    && !empty($result["success"])) {
                    $error = "You do not have administrator access.";
                }
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login | Q-Less</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body class="login-body">

<div class="login-container">

    <div class="login-brand">
        <div class="brand-icon">Q</div>
        <h1>Q-Less</h1>
        <p>Administration Panel</p>
    </div>

    <div class="login-card">

        <h2>Welcome Back</h2>
        <p class="muted">Sign in to manage your Q-Less system.</p>

        <?php if ($error !== ""): ?>
            <div class="alert alert-error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION["csrf_token"]) ?>"
            >

            <label>Email Address</label>
            <input
                type="email"
                name="email"
                placeholder="Enter administrator email"
                required
                autocomplete="username"
            >

            <label>Password</label>
            <input
                type="password"
                name="password"
                placeholder="Enter your password"
                required
                autocomplete="current-password"
            >

            <button type="submit" class="primary-button">
                Sign In
            </button>

        </form>

    </div>

    <p class="login-footer">
        Q-Less Queue Management System
    </p>

</div>

</body>
</html>
