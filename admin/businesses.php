<?php

require_once __DIR__ . "/includes/bootstrap.php";

requireAdmin();

// CSRF PROTECTION
if (empty($_SESSION["admin_csrf"])) {
    $_SESSION["admin_csrf"] = bin2hex(random_bytes(32));
}

$flash = $_SESSION["business_flash"] ?? null;
unset($_SESSION["business_flash"]);

$adminName = $_SESSION["admin_name"] ?? "Administrator";

function redirectToBusinesses($status = "all", $search = "")
{
    $url = "businesses.php?status=" . urlencode($status);

    if ($search !== "") {
        $url .= "&search=" . urlencode($search);
    }

    header("Location: " . $url);
    exit;
}

// HANDLE BUSINESS ACTIONS
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["admin_csrf"], $csrf)) {
        $_SESSION["business_flash"] = [
            "type" => "error",
            "message" => "Invalid request. Please try again."
        ];

        redirectToBusinesses();
    }

    $action = $_POST["action"] ?? "";
    $businessId = (int)($_POST["business_id"] ?? 0);

    if ($businessId <= 0) {
        $_SESSION["business_flash"] = [
            "type" => "error",
            "message" => "Invalid business selected."
        ];

        redirectToBusinesses();
    }

    if ($action === "update") {

        $name = trim($_POST["name"] ?? "");
        $businessCode = trim($_POST["business_code"] ?? "");
        $category = trim($_POST["category"] ?? "");
        $address = trim($_POST["address"] ?? "");
        $description = trim($_POST["description"] ?? "");
        $phone = trim($_POST["phone"] ?? "");
        $openingHours = trim($_POST["opening_hours"] ?? "");
        $averageTime = (int)($_POST["average_service_time"] ?? 0);
        $queueStatus = $_POST["queue_status"] ?? "";

        if ($name === "" || $businessCode === "") {
            $_SESSION["business_flash"] = [
                "type" => "error",
                "message" => "Business name and business code are required."
            ];

            redirectToBusinesses();
        }

        if ($averageTime <= 0) {
            $_SESSION["business_flash"] = [
                "type" => "error",
                "message" => "Average service time must be greater than zero."
            ];

            redirectToBusinesses();
        }

        if (!in_array($queueStatus, ["open", "paused", "closed"], true)) {
            $_SESSION["business_flash"] = [
                "type" => "error",
                "message" => "Please select a valid queue status."
            ];

            redirectToBusinesses();
        }

        $payload = [
            "id" => $businessId,
            "business_code" => $businessCode,
            "name" => $name,
            "category" => $category,
            "address" => $address,
            "description" => $description,
            "phone" => $phone,
            "opening_hours" => $openingHours,
            "average_service_time" => $averageTime,
            "queue_status" => $queueStatus
        ];

        $result = callApi(
            "business.php?action=update",
            "POST",
            $payload
        );

        $_SESSION["business_flash"] = [
            "type" => !empty($result["success"]) ? "success" : "error",
            "message" => $result["message"] ?? "Unable to update the business."
        ];

    } elseif ($action === "delete") {

        $result = callApi(
            "business.php?action=delete",
            "POST",
            ["id" => $businessId]
        );

        $_SESSION["business_flash"] = [
            "type" => !empty($result["success"]) ? "success" : "error",
            "message" => $result["message"] ?? "Unable to delete the business."
        ];

    } else {

        $_SESSION["business_flash"] = [
            "type" => "error",
            "message" => "Unknown action."
        ];
    }

    redirectToBusinesses();
}


// FILTERS
$status = $_GET["status"] ?? "all";
$search = trim($_GET["search"] ?? "");

$allowedStatuses = ["all", "pending", "approved", "rejected"];

if (!in_array($status, $allowedStatuses, true)) {
    $status = "all";
}


// BUSINESS COUNTS
$countStmt = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        SUM(approval_status = 'pending') AS pending,
        SUM(approval_status = 'approved') AS approved,
        SUM(approval_status = 'rejected') AS rejected
     FROM businesses"
);

$counts = $countStmt->fetch();

$totalBusinesses = (int)($counts["total"] ?? 0);
$pendingCount = (int)($counts["pending"] ?? 0);
$approvedCount = (int)($counts["approved"] ?? 0);
$rejectedCount = (int)($counts["rejected"] ?? 0);


// FETCH BUSINESSES
$sql = "
    SELECT
        b.id,
        b.owner_id,
        b.business_code,
        b.name,
        b.category,
        b.address,
        b.description,
        b.phone,
        b.average_service_time,
        b.queue_status,
        b.opening_hours,
        b.approval_status,
        b.rejection_reason,
        b.created_at,
        u.name AS owner_name,
        u.email AS owner_email,
        u.phone AS owner_phone
    FROM businesses b
    INNER JOIN users u ON u.id = b.owner_id
    WHERE 1 = 1
";

$params = [];

if ($status !== "all") {
    $sql .= " AND b.approval_status = ?";
    $params[] = $status;
}

if ($search !== "") {

    $sql .= "
        AND (
            b.name LIKE ?
            OR b.business_code LIKE ?
            OR b.category LIKE ?
            OR u.name LIKE ?
            OR u.email LIKE ?
        )
    ";

    $searchTerm = "%" . $search . "%";

    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$sql .= " ORDER BY b.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$businesses = $stmt->fetchAll();


// STATUS CLASSES
function businessStatusClass($status)
{
    return match ($status) {
        "approved" => "status-approved",
        "pending" => "status-pending",
        "rejected" => "status-rejected",
        default => ""
    };
}

function queueStatusClass($status)
{
    return match ($status) {
        "open" => "queue-open",
        "paused" => "queue-paused",
        "closed" => "queue-closed",
        default => ""
    };
}


// STATUS LABELS
$statusLabels = [
    "all" => "All Businesses",
    "pending" => "Pending Businesses",
    "approved" => "Approved Businesses",
    "rejected" => "Rejected Businesses"
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Business Management | Q-Less Admin</title>

    <link rel="stylesheet" href="assets/style.css">

    <style>
        /* BUSINESS PAGE ADDITIONAL STYLES */

        .business-search-form {
            display: flex;
            gap: 8px;
            width: 100%;
            max-width: 420px;
        }

        .business-search-form input {
            flex: 1;
            min-width: 0;
            padding: 11px 13px;
            border: 1px solid #dbe2ea;
            border-radius: 7px;
            outline: none;
            font-size: 13px;
        }

        .business-search-form input:focus {
            border-color: #2563eb;
        }

        .business-search-form button {
            padding: 10px 16px;
            background: #2563eb;
            color: white;
            border: none;
            border-radius: 7px;
            font-size: 13px;
            font-weight: bold;
            cursor: pointer;
        }

        .business-search-form button:hover {
            background: #1d4ed8;
        }

        .business-details-row {
            display: none;
        }

        .business-details-row:target {
            display: table-row;
        }

        .business-manage-panel {
            display: grid;
            grid-template-columns: minmax(220px, 0.8fr) minmax(0, 1.7fr);
            gap: 25px;
            padding: 22px;
            background: #f8fafc;
            border-radius: 9px;
            white-space: normal;
        }

        .business-manage-panel h3 {
            margin-bottom: 16px;
            font-size: 16px;
            color: #1e293b;
        }

        .business-owner-info p {
            font-size: 13px;
            color: #475569;
            line-height: 1.7;
            overflow-wrap: anywhere;
            margin-bottom: 7px;
        }

        .business-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .business-edit-form label {
            display: block;
            color: #475569;
            font-size: 12px;
            font-weight: 600;
        }

        .business-edit-form input,
        .business-edit-form select,
        .business-edit-form textarea {
            display: block;
            width: 100%;
            margin-top: 7px;
            padding: 10px 11px;
            border: 1px solid #dbe2ea;
            border-radius: 6px;
            background: white;
            font-family: Arial, sans-serif;
            font-size: 13px;
            outline: none;
        }

        .business-edit-form input:focus,
        .business-edit-form select:focus,
        .business-edit-form textarea:focus {
            border-color: #2563eb;
        }

        .business-description-label {
            display: block;
            margin-top: 15px;
        }

        .business-form-actions {
            margin-top: 16px;
        }

        .business-save-button {
            padding: 10px 17px;
            background: #2563eb;
            color: white;
            border: none;
            border-radius: 7px;
            font-weight: bold;
            cursor: pointer;
        }

        .business-save-button:hover {
            background: #1d4ed8;
        }

        .business-row-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .business-edit-link {
            color: #2563eb;
            font-size: 12px;
            font-weight: bold;
        }

        .business-delete-button {
            border: none;
            background: transparent;
            color: #dc2626;
            cursor: pointer;
            font-size: 12px;
            font-weight: bold;
        }

        .business-subtext {
            display: block;
            margin-top: 5px;
            color: #94a3b8;
            font-size: 11px;
        }

        .business-status,
        .queue-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-approved,
        .queue-open {
            background: #dcfce7;
            color: #15803d;
        }

        .status-pending,
        .queue-paused {
            background: #fff7ed;
            color: #c2410c;
        }

        .status-rejected,
        .queue-closed {
            background: #fee2e2;
            color: #b91c1c;
        }

        .business-table {
            min-width: 850px;
        }

        .business-empty-state {
            text-align: center;
            padding: 30px;
            color: #94a3b8;
        }

        @media (max-width: 900px) {
            .business-manage-panel {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 600px) {
            .business-form-grid {
                grid-template-columns: 1fr;
            }

            .business-search-form {
                max-width: 100%;
            }

            .business-search-form button {
                padding: 10px 12px;
            }
        }
    </style>

</head>

<body>
    <script>
        window.history.replaceState(null, null, window.location.pathname + window.location.search);
</script>
    <div class="dashboard-layout">


    <!-- SIDEBAR -->
    <aside class="sidebar">

        <div class="sidebar-brand">

            <div class="brand-icon">Q</div>

            <div>
                <h2>Q-Less</h2>
                <span>Administration</span>
            </div>

        </div>


        <div class="sidebar-section">
            MAIN MENU
        </div>


        <nav class="sidebar-nav">

            <a href="index.php" class="nav-link">
                <span>▦</span> Dashboard
            </a>

            <a href="applications.php" class="nav-link">
                <span>▤</span> Applications

                <?php if ($pendingCount > 0): ?>
                    <span class="nav-count">
                        <?= $pendingCount ?>
                    </span>
                <?php endif; ?>

            </a>

            <a href="businesses.php" class="nav-link active">
                <span>▣</span> Businesses
            </a>

            <a href="customers.php" class="nav-link">
                <span>♙</span> Customers
            </a>

            <a href="queues.php" class="nav-link">
                <span>▤</span> Queue Monitoring
            </a>

        </nav>


        <div class="sidebar-bottom">

            <div class="admin-profile">

                <div class="admin-avatar">
                    <?= e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div class="admin-info">
                    <strong><?= e($adminName) ?></strong>
                    <span>Administrator</span>
                </div>

            </div>

            <a href="logout.php" class="logout-link">
                ↪ Logout
            </a>

        </div>

    </aside>



    <!-- MAIN CONTENT -->
    <main class="main-content">


        <!-- TOPBAR -->
        <header class="topbar">

            <div>
                <h1>Business Management</h1>
                <p>View and manage registered businesses.</p>
            </div>

            <div class="topbar-right">
                <span class="admin-badge">Administrator</span>
            </div>

        </header>



        <section class="content-area">


            <!-- PAGE INTRODUCTION -->
            <div class="welcome-section">

                <div>
                    <h2>Business Management</h2>
                    <p>Manage registered businesses and their queue settings.</p>
                </div>

                <div class="date-display">
                    <?= date("d M Y") ?>
                </div>

            </div>



            <!-- FLASH MESSAGE -->
            <?php if ($flash): ?>

                <div class="alert <?= $flash["type"] === "success" ? "alert-success" : "alert-error" ?>">
                    <?= e($flash["message"]) ?>
                </div>

            <?php endif; ?>



            <!-- SUMMARY CARDS -->
            <div class="stats-grid application-stats">


                <a href="businesses.php?status=all" class="stat-card">

                    <div class="stat-icon blue">▣</div>

                    <div class="stat-label">Total Businesses</div>

                    <div class="stat-value">
                        <?= number_format($totalBusinesses) ?>
                    </div>

                    <div class="stat-description">
                        All registered businesses
                    </div>

                </a>


                <a href="businesses.php?status=pending" class="stat-card">

                    <div class="stat-icon orange">◷</div>

                    <div class="stat-label">Pending</div>

                    <div class="stat-value">
                        <?= number_format($pendingCount) ?>
                    </div>

                    <div class="stat-description">
                        Awaiting approval
                    </div>

                </a>


                <a href="businesses.php?status=approved" class="stat-card">

                    <div class="stat-icon green">✓</div>

                    <div class="stat-label">Approved</div>

                    <div class="stat-value">
                        <?= number_format($approvedCount) ?>
                    </div>

                    <div class="stat-description">
                        Active registered businesses
                    </div>

                </a>


                <a href="businesses.php?status=rejected" class="stat-card">

                    <div class="stat-icon purple">✕</div>

                    <div class="stat-label">Rejected</div>

                    <div class="stat-value">
                        <?= number_format($rejectedCount) ?>
                    </div>

                    <div class="stat-description">
                        Rejected businesses
                    </div>

                </a>

            </div>



            <!-- BUSINESS TABLE PANEL -->
            <div class="panel applications-panel">


                <!-- PANEL HEADING -->
                <div class="panel-heading">

                    <div>
                        <h2><?= e($statusLabels[$status]) ?></h2>

                        <p>
                            <?= count($businesses) ?> business(es) found.
                        </p>
                    </div>

                </div>



                <!-- FILTER TABS -->
                <div class="application-tabs">

                    <?php foreach ($allowedStatuses as $tab): ?>

                        <a
                            href="businesses.php?status=<?= e($tab) ?>&search=<?= urlencode($search) ?>"
                            class="<?= $status === $tab ? "selected" : "" ?>"
                        >
                            <?= e(ucfirst($tab)) ?>
                        </a>

                    <?php endforeach; ?>

                </div>



                <!-- SEARCH -->
                <div class="application-search">

                    <form method="GET" class="business-search-form">

                        <input
                            type="hidden"
                            name="status"
                            value="<?= e($status) ?>"
                        >

                        <input
                            type="search"
                            name="search"
                            placeholder="Search business, owner or email..."
                            value="<?= e($search) ?>"
                        >

                        <button type="submit">
                            Search
                        </button>

                    </form>

                </div>



                <!-- BUSINESS TABLE -->
                <div class="table-wrapper">

                    <table class="business-table">

                        <thead>

                            <tr>
                                <th>Business</th>
                                <th>Owner</th>
                                <th>Approval</th>
                                <th>Queue Status</th>
                                <th>Service Time</th>
                                <th>Actions</th>
                            </tr>

                        </thead>


                        <tbody>

                        <?php if (empty($businesses)): ?>

                            <tr>
                                <td colspan="6" class="business-empty-state">
                                    No businesses found.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($businesses as $business): ?>

                                <tr>

                                    <td>

                                        <strong>
                                            <?= e($business["name"]) ?>
                                        </strong>

                                        <div class="table-subtext">
                                            <?= e($business["business_code"]) ?>
                                        </div>

                                        <div class="table-subtext">
                                            <?= e($business["category"] ?? "Uncategorised") ?>
                                        </div>

                                    </td>


                                    <td>

                                        <?= e($business["owner_name"]) ?>

                                        <div class="table-subtext">
                                            <?= e($business["owner_email"]) ?>
                                        </div>

                                    </td>


                                    <td>

                                        <span class="business-status <?= e(businessStatusClass($business["approval_status"])) ?>">
                                            <?= e(ucfirst($business["approval_status"])) ?>
                                        </span>

                                    </td>


                                    <td>

                                        <span class="queue-status <?= e(queueStatusClass($business["queue_status"])) ?>">
                                            <?= e(ucfirst($business["queue_status"])) ?>
                                        </span>

                                    </td>


                                    <td>
                                        <?= (int)$business["average_service_time"] ?> min
                                    </td>


                                    <td>

                                        <div class="business-row-actions">

                                            <a
                                                class="business-edit-link"
                                                href="#business-<?= (int)$business["id"] ?>"
                                            >
                                                Manage
                                            </a>


                                            <form
                                                method="POST"
                                                onsubmit="return confirm('Are you sure you want to delete this business? The API will prevent deletion if ticket or notification records exist.');"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($_SESSION["admin_csrf"]) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="delete"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="business_id"
                                                    value="<?= (int)$business["id"] ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="business-delete-button"
                                                >
                                                    Delete
                                                </button>

                                            </form>

                                        </div>

                                    </td>

                                </tr>



                                <!-- BUSINESS DETAILS / EDIT FORM -->
                                <tr
                                    class="business-details-row"
                                    id="business-<?= (int)$business["id"] ?>"
                                >

                                    <td colspan="6">

                                        <div class="business-manage-panel">


                                            <!-- OWNER INFORMATION -->
                                            <div class="business-owner-info">

                                                <h3>Business and Owner Details</h3>

                                                <p>
                                                    <strong>Owner:</strong>
                                                    <?= e($business["owner_name"]) ?>
                                                </p>

                                                <p>
                                                    <strong>Email:</strong>
                                                    <?= e($business["owner_email"]) ?>
                                                </p>

                                                <p>
                                                    <strong>Phone:</strong>
                                                    <?= e($business["owner_phone"] ?? "Not provided") ?>
                                                </p>

                                                <p>
                                                    <strong>Address:</strong>
                                                    <?= e($business["address"] ?? "Not provided") ?>
                                                </p>

                                                <?php if (!empty($business["rejection_reason"])): ?>

                                                    <p>
                                                        <strong>Rejection reason:</strong>
                                                        <?= e($business["rejection_reason"]) ?>
                                                    </p>

                                                <?php endif; ?>

                                            </div>



                                            <!-- EDIT BUSINESS FORM -->
                                            <form method="POST" class="business-edit-form">

                                                <h3>Edit Business Information</h3>


                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($_SESSION["admin_csrf"]) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="update"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="business_id"
                                                    value="<?= (int)$business["id"] ?>"
                                                >


                                                <div class="business-form-grid">


                                                    <label>
                                                        Business Name

                                                        <input
                                                            type="text"
                                                            name="name"
                                                            required
                                                            value="<?= e($business["name"]) ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Business Code

                                                        <input
                                                            type="text"
                                                            name="business_code"
                                                            required
                                                            value="<?= e($business["business_code"]) ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Category

                                                        <input
                                                            type="text"
                                                            name="category"
                                                            value="<?= e($business["category"] ?? "") ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Phone

                                                        <input
                                                            type="text"
                                                            name="phone"
                                                            value="<?= e($business["phone"] ?? "") ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Address

                                                        <input
                                                            type="text"
                                                            name="address"
                                                            value="<?= e($business["address"] ?? "") ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Opening Hours

                                                        <input
                                                            type="text"
                                                            name="opening_hours"
                                                            value="<?= e($business["opening_hours"] ?? "") ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Average Service Time (minutes)

                                                        <input
                                                            type="number"
                                                            name="average_service_time"
                                                            min="1"
                                                            required
                                                            value="<?= (int)$business["average_service_time"] ?>"
                                                        >
                                                    </label>


                                                    <label>
                                                        Queue Status

                                                        <select name="queue_status" required>

                                                            <option
                                                                value="open"
                                                                <?= $business["queue_status"] === "open" ? "selected" : "" ?>
                                                            >
                                                                Open
                                                            </option>

                                                            <option
                                                                value="paused"
                                                                <?= $business["queue_status"] === "paused" ? "selected" : "" ?>
                                                            >
                                                                Paused
                                                            </option>

                                                            <option
                                                                value="closed"
                                                                <?= $business["queue_status"] === "closed" ? "selected" : "" ?>
                                                            >
                                                                Closed
                                                            </option>

                                                        </select>

                                                    </label>


                                                </div>


                                                <label class="business-description-label">
                                                    Description

                                                    <textarea
                                                        name="description"
                                                        rows="3"
                                                    ><?= e($business["description"] ?? "") ?></textarea>

                                                </label>


                                                <div class="business-form-actions">

                                                    <button
                                                        type="submit"
                                                        class="business-save-button"
                                                    >
                                                        Save Changes
                                                    </button>

                                                </div>

                                            </form>


                                        </div>

                                    </td>

                                </tr>


                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>


            </div>


        </section>

    </main>

</div>

</body>
</html>
