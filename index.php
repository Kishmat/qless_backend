<?php
// Q-Less API landing page.
// This page confirms that the PHP API entry point is reachable.
// For a database connectivity check, use api/test_connection.php.

$protocol = (
    !empty($_SERVER["HTTPS"]) &&
    $_SERVER["HTTPS"] !== "off"
) ? "https" : "http";

$host = $_SERVER["HTTP_HOST"] ?? "localhost";
$projectPath = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"] ?? "/")), "/");

if ($projectPath === "/" || $projectPath === ".") {
    $projectPath = "";
}

$baseUrl = $protocol . "://" . $host . $projectPath;
$healthUrl = $baseUrl . "/api/test_connection.php";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Q-Less API</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 24px;
            background: #f5f6fb;
            color: #202338;
            font-family: Arial, Helvetica, sans-serif;
        }
        main {
            width: 100%;
            max-width: 560px;
            padding: 42px 32px;
            text-align: center;
            background: #fff;
            border: 1px solid #e8e9f1;
            border-radius: 18px;
            box-shadow: 0 12px 40px rgba(30, 35, 70, .07);
        }
        .status {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            padding: 8px 13px;
            border-radius: 999px;
            background: #eaf8ef;
            color: #197642;
            font-size: 13px;
            font-weight: 700;
        }
        .dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #20a45a;
        }
        h1 { margin: 22px 0 10px; font-size: 30px; }
        p { color: #666b80; line-height: 1.6; margin: 0; }
        .url {
            margin-top: 25px;
            padding: 13px;
            overflow-wrap: anywhere;
            border-radius: 10px;
            background: #f5f6fb;
            color: #555b75;
            font-family: monospace;
            font-size: 13px;
        }
        a {
            display: inline-block;
            margin-top: 22px;
            padding: 12px 18px;
            border-radius: 9px;
            background: #8064d8;
            color: #fff;
            text-decoration: none;
            font-weight: 700;
        }
        a:hover { background: #694bc3; }
        footer { margin-top: 28px; color: #9699a8; font-size: 12px; }
    </style>
</head>
<body>
    <main>
        <div class="status"><span class="dot"></span> API SERVER ONLINE</div>
        <h1>Q-Less API</h1>
        <p>The Q-Less backend API is up and running.</p>
        <div class="url"><?php echo htmlspecialchars($baseUrl, ENT_QUOTES, "UTF-8"); ?></div>
        <a href="<?php echo htmlspecialchars($healthUrl, ENT_QUOTES, "UTF-8"); ?>">
            Test Database Connection
        </a>
        <footer>Q-Less Queue Management System</footer>
    </main>
</body>
</html>
