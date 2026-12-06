<?php

require_once __DIR__ . "/includes/bootstrap.php";

requireAdmin();


// CSRF PROTECTION
if (empty($_SESSION["admin_csrf"])) {
    $_SESSION["admin_csrf"] = bin2hex(random_bytes(32));
}


// HANDLE APPROVAL AND REJECTION
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["admin_csrf"], $csrf)) {
        $_SESSION["application_message"] = [
            "type" => "error",
            "text" => "Invalid request. Please try again."
        ];

        header("Location: applications.php");
        exit;
    }

    $action = $_POST["action"] ?? "";
    $businessId = (int)($_POST["business_id"] ?? 0);

    if ($businessId <= 0) {
        $_SESSION["application_message"] = [
            "type" => "error",
            "text" => "Invalid business application."
        ];

    } elseif ($action === "approve") {

        // USE EXISTING APPROVAL API
        $result = callApi(
            "business.php?action=approve",
            "POST",
            [
                "business_id" => $businessId
            ]
        );

        $_SESSION["application_message"] = [
            "type" => !empty($result["success"]) ? "success" : "error",
            "text" => $result["message"] ?? "Unable to approve application."
        ];

    } elseif ($action === "reject") {

        $reason = trim($_POST["reason"] ?? "");

        if ($reason === "") {

            $_SESSION["application_message"] = [
                "type" => "error",
                "text" => "A rejection reason is required."
            ];

        } elseif (strlen($reason) > 500) {

            $_SESSION["application_message"] = [
                "type" => "error",
                "text" => "Rejection reason cannot exceed 500 characters."
            ];

        } else {

            // USE EXISTING REJECTION API
            $result = callApi(
                "business.php?action=reject",
                "POST",
                [
                    "business_id" => $businessId,
                    "reason" => $reason
                ]
            );

            $_SESSION["application_message"] = [
                "type" => !empty($result["success"]) ? "success" : "error",
                "text" => $result["message"] ?? "Unable to reject application."
            ];
        }

    } else {

        $_SESSION["application_message"] = [
            "type" => "error",
            "text" => "Invalid application action."
        ];
    }

    header("Location: applications.php");
    exit;
}


// APPLICATION COUNTS
$counts = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        SUM(approval_status = 'pending') AS pending,
        SUM(approval_status = 'approved') AS approved,
        SUM(approval_status = 'rejected') AS rejected
     FROM businesses"
)->fetch();

$totalApplications = (int)($counts["total"] ?? 0);
$pendingCount = (int)($counts["pending"] ?? 0);
$approvedCount = (int)($counts["approved"] ?? 0);
$rejectedCount = (int)($counts["rejected"] ?? 0);


// SELECT APPLICATION STATUS
$allowedStatuses = ["pending", "approved", "rejected", "all"];

$status = $_GET["status"] ?? "pending";

if (!in_array($status, $allowedStatuses, true)) {
    $status = "pending";
}


// GET APPLICATIONS
$applications = [];

if ($status === "pending" || $status === "all") {

    // RETRIEVE PENDING APPLICATIONS USING EXISTING API
    $result = callApi("business.php?action=applications");

    if (!empty($result["success"]) && is_array($result["data"])) {

        $applications = $result["data"];

    } else {

        $apiError = $result["message"] ?? "Unable to retrieve pending applications.";
    }
}


// GET APPROVED OR REJECTED APPLICATION HISTORY
if ($status === "approved" || $status === "rejected" || $status === "all") {

    $sql = "
        SELECT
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
            b.rejection_reason,
            b.reviewed_at,
            u.name AS owner_name,
            u.email AS owner_email,
            u.phone AS owner_phone
        FROM businesses b
        INNER JOIN users u ON u.id = b.owner_id
    ";

    if ($status === "all") {

        $sql .= " WHERE b.approval_status IN ('approved', 'rejected')";

    } else {

        $sql .= " WHERE b.approval_status = ?";
    }

    $sql .= " ORDER BY b.created_at DESC";

    $stmt = $pdo->prepare($sql);

    if ($status === "all") {
        $stmt->execute();
    } else {
        $stmt->execute([$status]);
    }

    $reviewedApplications = $stmt->fetchAll();

    if ($status === "all") {

        $applications = array_merge(
            $applications,
            $reviewedApplications
        );

        usort($applications, function ($a, $b) {
            return strtotime($b["application_date"])
                <=> strtotime($a["application_date"]);
        });

    } else {

        $applications = $reviewedApplications;
    }
}


// FLASH MESSAGE
$message = $_SESSION["application_message"] ?? null;
unset($_SESSION["application_message"]);

$adminName = $_SESSION["admin_name"] ?? "Administrator";


// STATUS LABEL
$statusLabels = [
    "pending" => "Pending Applications",
    "approved" => "Approved Applications",
    "rejected" => "Rejected Applications",
    "all" => "All Applications"
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Business Applications | Q-Less Admin</title>

    <link rel="stylesheet" href="assets/style.css">

</head>

<body>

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

            <a href="applications.php" class="nav-link active">
                <span>▤</span> Applications

                <?php if ($pendingCount > 0): ?>
                    <span class="nav-count">
                        <?= $pendingCount ?>
                    </span>
                <?php endif; ?>

            </a>

            <a href="businesses.php" class="nav-link">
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


        <header class="topbar">

            <div>
                <h1>Business Applications</h1>
                <p>Review and manage business registration requests.</p>
            </div>

            <div class="topbar-right">
                <span class="admin-badge">Administrator</span>
            </div>

        </header>



        <section class="content-area">


            <!-- PAGE INTRODUCTION -->
            <div class="welcome-section">

                <div>
                    <h2>Application Management</h2>
                    <p>Review applications submitted by business owners.</p>
                </div>

                <div class="date-display">
                    <?= date("d M Y") ?>
                </div>

            </div>



            <!-- FLASH MESSAGE -->
            <?php if ($message): ?>

                <div class="alert <?= $message["type"] === "success" ? "alert-success" : "alert-error" ?>">
                    <?= e($message["text"]) ?>
                </div>

            <?php endif; ?>


            <?php if (!empty($apiError)): ?>

                <div class="alert alert-error">
                    <?= e($apiError) ?>
                    <br><br>
                    If your session has expired, please
                    <a href="logout.php"><strong>log in again</strong></a>.
                </div>

            <?php endif; ?>



            <!-- SUMMARY CARDS -->
            <div class="stats-grid application-stats">

                <a href="applications.php?status=all" class="stat-card">

                    <div class="stat-icon blue">▤</div>

                    <div class="stat-label">Total Applications</div>

                    <div class="stat-value">
                        <?= number_format($totalApplications) ?>
                    </div>

                    <div class="stat-description">
                        All registered businesses
                    </div>

                </a>


                <a href="applications.php?status=pending" class="stat-card">

                    <div class="stat-icon orange">◷</div>

                    <div class="stat-label">Pending</div>

                    <div class="stat-value">
                        <?= number_format($pendingCount) ?>
                    </div>

                    <div class="stat-description">
                        Awaiting review
                    </div>

                </a>


                <a href="applications.php?status=approved" class="stat-card">

                    <div class="stat-icon green">✓</div>

                    <div class="stat-label">Approved</div>

                    <div class="stat-value">
                        <?= number_format($approvedCount) ?>
                    </div>

                    <div class="stat-description">
                        Approved businesses
                    </div>

                </a>


                <a href="applications.php?status=rejected" class="stat-card">

                    <div class="stat-icon purple">✕</div>

                    <div class="stat-label">Rejected</div>

                    <div class="stat-value">
                        <?= number_format($rejectedCount) ?>
                    </div>

                    <div class="stat-description">
                        Rejected applications
                    </div>

                </a>

            </div>



            <!-- APPLICATION TABLE -->
            <div class="panel applications-panel">

                <div class="panel-heading">

                    <div>
                        <h2><?= e($statusLabels[$status]) ?></h2>

                        <p>
                            <?= count($applications) ?> application(s) found.
                        </p>
                    </div>

                </div>



                <!-- FILTER TABS -->
                <div class="application-tabs">

                    <a
                        href="applications.php?status=all"
                        class="<?= $status === "all" ? "selected" : "" ?>"
                    >
                        All
                    </a>

                    <a
                        href="applications.php?status=pending"
                        class="<?= $status === "pending" ? "selected" : "" ?>"
                    >
                        Pending
                    </a>

                    <a
                        href="applications.php?status=approved"
                        class="<?= $status === "approved" ? "selected" : "" ?>"
                    >
                        Approved
                    </a>

                    <a
                        href="applications.php?status=rejected"
                        class="<?= $status === "rejected" ? "selected" : "" ?>"
                    >
                        Rejected
                    </a>

                </div>



                <!-- SEARCH -->
                <div class="application-search">

                    <input
                        type="search"
                        id="applicationSearch"
                        placeholder="Search business, owner or email..."
                    >

                </div>



                <div class="table-wrapper">

                    <table id="applicationsTable">

                        <thead>

                            <tr>
                                <th>Business</th>
                                <th>Owner</th>
                                <th>Category</th>
                                <th>Application Date</th>
                                <th>Status</th>
                                <th>Details</th>
                                <th>Actions</th>
                            </tr>

                        </thead>


                        <tbody>

                        <?php if (empty($applications)): ?>

                            <tr>
                                <td colspan="7" class="empty-state">
                                    No applications found.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($applications as $application): ?>

                                <tr class="application-row">

                                    <td>
                                        <strong>
                                            <?= e($application["business_name"]) ?>
                                        </strong>
                                    </td>


                                    <td>
                                        <?= e($application["owner_name"]) ?>
                                        <div class="table-subtext">
                                            <?= e($application["owner_email"]) ?>
                                        </div>
                                    </td>


                                    <td>
                                        <?= e($application["category"] ?: "Not specified") ?>
                                    </td>


                                    <td>
                                        <?= e(date(
                                            "d M Y",
                                            strtotime($application["application_date"])
                                        )) ?>
                                    </td>


                                    <td>

                                        <span class="status-badge status-<?= e($application["approval_status"]) ?>">
                                            <?= e(ucfirst($application["approval_status"])) ?>
                                        </span>

                                    </td>


                                    <td>

                                        <details class="application-details">

                                            <summary>View details</summary>

                                            <div class="details-content">

                                                <div>
                                                    <strong>Business name</strong>
                                                    <span><?= e($application["business_name"]) ?></span>
                                                </div>

                                                <div>
                                                    <strong>Business code</strong>
                                                    <span><?= e($application["business_code"] ?: "Not available") ?></span>
                                                </div>

                                                <div>
                                                    <strong>Owner name</strong>
                                                    <span><?= e($application["owner_name"]) ?></span>
                                                </div>

                                                <div>
                                                    <strong>Owner email</strong>
                                                    <span><?= e($application["owner_email"]) ?></span>
                                                </div>

                                                <div>
                                                    <strong>Owner phone</strong>
                                                    <span><?= e($application["owner_phone"] ?: "Not provided") ?></span>
                                                </div>

                                                <div>
                                                    <strong>Business phone</strong>
                                                    <span><?= e($application["business_phone"] ?: "Not provided") ?></span>
                                                </div>

                                                <div>
                                                    <strong>Address</strong>
                                                    <span><?= e($application["address"] ?: "Not provided") ?></span>
                                                </div>

                                                <div>
                                                    <strong>Opening hours</strong>
                                                    <span><?= e($application["opening_hours"] ?: "Not provided") ?></span>
                                                </div>

                                                <div>
                                                    <strong>Average service time</strong>
                                                    <span><?= e($application["average_service_time"]) ?> minutes</span>
                                                </div>

                                                <div>
                                                    <strong>Description</strong>
                                                    <span><?= e($application["description"] ?: "No description provided") ?></span>
                                                </div>


                                                <?php if (!empty($application["rejection_reason"])): ?>

                                                    <div>
                                                        <strong>Rejection reason</strong>
                                                        <span><?= e($application["rejection_reason"]) ?></span>
                                                    </div>

                                                <?php endif; ?>


                                                <?php if (!empty($application["reviewed_at"])): ?>

                                                    <div>
                                                        <strong>Reviewed at</strong>
                                                        <span><?= e($application["reviewed_at"]) ?></span>
                                                    </div>

                                                <?php endif; ?>

                                            </div>

                                        </details>

                                    </td>


                                    <td>

                                        <?php if ($application["approval_status"] === "pending"): ?>

                                            <div class="application-actions">

                                                <form method="POST">

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= e($_SESSION["admin_csrf"]) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="business_id"
                                                        value="<?= (int)$application["business_id"] ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="approve"
                                                    >

                                                    <button
                                                        type="submit"
                                                        class="action-button approve-button"
                                                        onclick="return confirm('Are you sure you want to approve this business?')"
                                                    >
                                                        Approve
                                                    </button>

                                                </form>


                                                <details class="reject-details">

                                                    <summary class="action-button reject-button">
                                                        Reject
                                                    </summary>

                                                    <form method="POST" class="reject-form">

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?= e($_SESSION["admin_csrf"]) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="business_id"
                                                            value="<?= (int)$application["business_id"] ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="reject"
                                                        >

                                                        <label>
                                                            Rejection reason
                                                        </label>

                                                        <textarea
                                                            name="reason"
                                                            maxlength="500"
                                                            required
                                                            placeholder="Explain why this application is being rejected..."
                                                        ></textarea>

                                                        <button
                                                            type="submit"
                                                            class="action-button reject-button"
                                                        >
                                                            Confirm Rejection
                                                        </button>

                                                    </form>

                                                </details>

                                            </div>

                                        <?php else: ?>

                                            <span class="muted">
                                                Already reviewed
                                            </span>

                                        <?php endif; ?>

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


<script>

// APPLICATION SEARCH
const searchInput = document.getElementById("applicationSearch");

searchInput.addEventListener("input", function () {

    const searchValue = this.value.toLowerCase();

    const rows = document.querySelectorAll(".application-row");

    rows.forEach(function (row) {

        const rowText = row.textContent.toLowerCase();

        row.style.display = rowText.includes(searchValue)
            ? ""
            : "none";

    });

});

</script>

</body>
</html>
