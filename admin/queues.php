<?php
require_once __DIR__ . "/includes/bootstrap.php";
requireAdmin();

$adminName = $_SESSION["admin_name"] ?? "Administrator";

$statusOptions = [
    "Waiting",
    "Called",
    "Serving",
    "Skipped",
    "Completed",
    "Cancelled"
];

$status = $_GET["status"] ?? "all";
$businessId = (int)($_GET["business_id"] ?? 0);

if ($status !== "all" && !in_array($status, $statusOptions, true)) {
    $status = "all";
}

// Today's overall queue statistics
$statsStmt = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'Waiting') AS waiting,
        SUM(status = 'Called') AS called,
        SUM(status = 'Serving') AS serving,
        SUM(status = 'Skipped') AS skipped,
        SUM(status = 'Completed') AS completed,
        SUM(status = 'Cancelled') AS cancelled
     FROM queue_tickets
     WHERE queue_date = CURDATE()"
);

$stats = $statsStmt->fetch();

foreach ($stats as $key => $value) {
    $stats[$key] = (int)($value ?? 0);
}

// Business list for filter
$businesses = $pdo->query(
    "SELECT id, name, business_code, queue_status
     FROM businesses
     ORDER BY name ASC"
)->fetchAll();

// Today's queue summary for each business
$summaryStmt = $pdo->query(
    "SELECT
        b.id,
        b.name,
        b.business_code,
        b.queue_status,
        COUNT(q.id) AS total_today,
        SUM(q.status = 'Waiting') AS waiting,
        SUM(q.status = 'Called') AS called,
        SUM(q.status = 'Serving') AS serving,
        SUM(q.status = 'Skipped') AS skipped,
        SUM(q.status = 'Completed') AS completed
     FROM businesses b
     LEFT JOIN queue_tickets q
        ON q.business_id = b.id
        AND q.queue_date = CURDATE()
     GROUP BY b.id, b.name, b.business_code, b.queue_status
     ORDER BY b.name ASC"
);

$businessSummary = $summaryStmt->fetchAll();

// Get current ticket for each business
foreach ($businessSummary as &$business) {
    $currentStmt = $pdo->prepare(
        "SELECT ticket_number
         FROM queue_tickets
         WHERE business_id = ?
         AND queue_date = CURDATE()
         AND status IN ('Serving', 'Called')
         ORDER BY FIELD(status, 'Serving', 'Called')
         LIMIT 1"
    );

    $currentStmt->execute([$business["id"]]);
    $business["current_ticket"] = $currentStmt->fetchColumn() ?: null;

    foreach (
        ["total_today", "waiting", "called", "serving", "skipped", "completed"]
        as $field
    ) {
        $business[$field] = (int)($business[$field] ?? 0);
    }
}
unset($business);

// Get today's tickets
$sql = "
    SELECT
        q.id,
        q.ticket_number,
        q.queue_date,
        q.status,
        q.queue_order,
        q.joined_at,
        q.called_at,
        q.service_started_at,
        q.completed_at,
        b.name AS business_name,
        b.business_code,
        b.queue_status,
        u.name AS customer_name,
        u.email AS customer_email,
        u.phone AS customer_phone
    FROM queue_tickets q
    INNER JOIN businesses b ON b.id = q.business_id
    INNER JOIN users u ON u.id = q.customer_id
    WHERE q.queue_date = CURDATE()
";

$params = [];

if ($businessId > 0) {
    $sql .= " AND b.id = ?";
    $params[] = $businessId;
}

if ($status !== "all") {
    $sql .= " AND q.status = ?";
    $params[] = $status;
}

$sql .= "
    ORDER BY
        FIELD(q.status, 'Serving', 'Called', 'Waiting', 'Skipped', 'Completed', 'Cancelled'),
        b.name ASC,
        q.queue_order ASC,
        q.joined_at ASC
";

$ticketsStmt = $pdo->prepare($sql);
$ticketsStmt->execute($params);
$tickets = $ticketsStmt->fetchAll();

// Status styling
function ticketStatusClass($status)
{
    return match ($status) {
        "Waiting" => "status-waiting",
        "Called" => "status-called",
        "Serving" => "status-serving",
        "Skipped" => "status-skipped",
        "Completed" => "status-completed",
        "Cancelled" => "status-cancelled",
        default => ""
    };
}

function businessQueueClass($status)
{
    return match ($status) {
        "open" => "queue-open",
        "paused" => "queue-paused",
        "closed" => "queue-closed",
        default => ""
    };
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Queue Monitoring | Q-Less Admin</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #f5f7fb;
            color: #1e293b;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        .dashboard-layout {
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 250px;
            background: #17243b;
            color: white;
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
            padding: 24px 16px;
        }

        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0 8px 32px;
        }

        .brand-icon {
            width: 42px;
            height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #2563eb;
            color: white;
            font-size: 23px;
            font-weight: bold;
            border-radius: 10px;
        }

        .sidebar-brand h2 {
            font-size: 20px;
        }

        .sidebar-brand span {
            display: block;
            color: #9eacc1;
            font-size: 12px;
            margin-top: 4px;
        }

        .sidebar-section {
            color: #8292aa;
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 1px;
            padding: 0 12px 12px;
        }

        .sidebar-nav {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .nav-link {
            padding: 12px;
            border-radius: 7px;
            color: #cbd5e1;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .nav-link span:first-child {
            font-size: 18px;
        }

        .nav-link:hover,
        .nav-link.active {
            background: #293b58;
            color: white;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding-top: 25px;
        }

        .admin-profile {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 5px;
            border-top: 1px solid #34445c;
        }

        .admin-avatar {
            width: 35px;
            height: 35px;
            border-radius: 50%;
            background: #2563eb;
            display: flex;
            justify-content: center;
            align-items: center;
            font-weight: bold;
        }

        .admin-info strong {
            display: block;
            font-size: 13px;
        }

        .admin-info span {
            font-size: 11px;
            color: #9eacc1;
        }

        .logout-link {
            display: block;
            padding: 12px 5px;
            color: #cbd5e1;
            font-size: 14px;
        }

        .main-content {
            flex: 1;
            min-width: 0;
        }

        .topbar {
            background: white;
            padding: 22px 32px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e5eaf0;
        }

        .topbar h1 {
            font-size: 22px;
        }

        .topbar p {
            color: #64748b;
            font-size: 13px;
            margin-top: 6px;
        }

        .admin-badge {
            background: #eff6ff;
            color: #2563eb;
            padding: 8px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .content-area {
            padding: 30px 32px;
        }

        .welcome-section {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 25px;
        }

        .welcome-section h2 {
            font-size: 20px;
        }

        .welcome-section p {
            color: #64748b;
            margin-top: 6px;
            font-size: 14px;
        }

        .date-display {
            color: #64748b;
            font-size: 13px;
            background: white;
            padding: 10px 14px;
            border: 1px solid #e5eaf0;
            border-radius: 7px;
            white-space: nowrap;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 18px;
        }

        .stat-card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            border: 1px solid #e8edf3;
        }

        .stat-icon {
            width: 38px;
            height: 38px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
            margin-bottom: 16px;
        }

        .blue {
            background: #dbeafe;
            color: #2563eb;
        }

        .green {
            background: #dcfce7;
            color: #16a34a;
        }

        .orange {
            background: #ffedd5;
            color: #ea580c;
        }

        .purple {
            background: #ede9fe;
            color: #7c3aed;
        }

        .stat-label {
            font-size: 13px;
            color: #64748b;
        }

        .stat-value {
            font-size: 27px;
            font-weight: bold;
            margin-top: 7px;
        }

        .stat-description {
            color: #94a3b8;
            font-size: 12px;
            margin-top: 8px;
        }

        .secondary-stats {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .secondary-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: white;
            border: 1px solid #e8edf3;
            border-radius: 9px;
            padding: 15px 18px;
        }

        .secondary-card span {
            color: #64748b;
            font-size: 12px;
        }

        .secondary-card strong {
            font-size: 21px;
        }

        .panel {
            background: white;
            border: 1px solid #e8edf3;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 20px;
            min-width: 0;
        }

        .panel-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .panel-heading h2 {
            font-size: 16px;
        }

        .panel-heading p {
            color: #64748b;
            font-size: 12px;
            margin-top: 5px;
        }

        .result-count {
            color: #94a3b8;
            font-size: 12px;
        }

        .filter-form {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .filter-form select {
            min-width: 190px;
            padding: 11px 12px;
            border: 1px solid #dbe2ea;
            border-radius: 7px;
            background: white;
            color: #354158;
            font-size: 13px;
            outline: none;
        }

        .filter-form select:focus {
            border-color: #2563eb;
        }

        .primary-button,
        .button-light {
            display: inline-block;
            border: none;
            padding: 11px 16px;
            border-radius: 7px;
            font-size: 13px;
            cursor: pointer;
        }

        .primary-button {
            background: #2563eb;
            color: white;
        }

        .primary-button:hover {
            background: #1d4ed8;
        }

        .button-light {
            background: #f1f5f9;
            color: #475569;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            min-width: 800px;
        }

        th {
            color: #64748b;
            font-size: 11px;
            font-weight: 600;
            padding: 12px 10px;
            background: #f8fafc;
            white-space: nowrap;
        }

        td {
            padding: 13px 10px;
            border-bottom: 1px solid #edf0f4;
            font-size: 12px;
            white-space: nowrap;
        }

        td strong {
            color: #334155;
        }

        .table-subtext {
            display: block;
            color: #94a3b8;
            font-size: 11px;
            margin-top: 5px;
        }

        .empty-state {
            text-align: center;
            color: #94a3b8;
            padding: 25px;
            font-size: 13px;
        }

        .status-badge,
        .queue-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-waiting {
            background: #fff7ed;
            color: #c2410c;
        }

        .status-called {
            background: #eff6ff;
            color: #2563eb;
        }

        .status-serving {
            background: #f5f3ff;
            color: #7c3aed;
        }

        .status-completed,
        .queue-open {
            background: #dcfce7;
            color: #15803d;
        }

        .status-skipped {
            background: #f1f5f9;
            color: #475569;
        }

        .status-cancelled,
        .queue-closed {
            background: #fee2e2;
            color: #b91c1c;
        }

        .queue-paused {
            background: #fff7ed;
            color: #c2410c;
        }

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 900px) {
            .table-wrapper table {
                min-width: 850px;
            }
        }

        @media (max-width: 700px) {
            .sidebar {
                width: 65px;
                padding: 15px 8px;
            }

            .sidebar-brand {
                justify-content: center;
                padding: 0 0 25px;
            }

            .sidebar-brand > div:last-child,
            .sidebar-section {
                display: none;
            }

            .nav-link {
                justify-content: center;
                padding: 13px 5px;
                font-size: 0;
            }

            .nav-link span:first-child {
                font-size: 18px;
            }

            .admin-info,
            .logout-link {
                display: none;
            }

            .admin-profile {
                justify-content: center;
            }

            .topbar {
                padding: 18px;
            }

            .topbar h1 {
                font-size: 18px;
            }

            .content-area {
                padding: 18px;
            }

            .welcome-section {
                align-items: flex-start;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .secondary-stats {
                grid-template-columns: 1fr 1fr;
            }

            .filter-form select {
                flex: 1;
                min-width: 100%;
            }
        }

        @media (max-width: 480px) {
            .welcome-section {
                flex-direction: column;
            }

            .stats-grid,
            .secondary-stats {
                grid-template-columns: 1fr;
            }

            .filter-form button,
            .filter-form a {
                text-align: center;
                flex: 1;
            }
        }
    </style>
</head>

<body>

<div class="dashboard-layout">

    <aside class="sidebar">

        <div class="sidebar-brand">
            <div class="brand-icon">Q</div>
            <div>
                <h2>Q-Less</h2>
                <span>Administration</span>
            </div>
        </div>

        <div class="sidebar-section">MAIN MENU</div>

        <nav class="sidebar-nav">
            <a href="index.php" class="nav-link">
                <span>▦</span> Dashboard
            </a>

            <a href="applications.php" class="nav-link">
                <span>▤</span> Applications
            </a>

            <a href="businesses.php" class="nav-link">
                <span>▣</span> Businesses
            </a>

            <a href="customers.php" class="nav-link">
                <span>♙</span> Customers
            </a>

            <a href="queues.php" class="nav-link active">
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

            <a href="logout.php" class="logout-link">↪ Logout</a>
        </div>

    </aside>

    <main class="main-content">

        <header class="topbar">
            <div>
                <h1>Queue Monitoring</h1>
                <p>Monitor today's queue activity across all businesses.</p>
            </div>

            <span class="admin-badge">Administrator</span>
        </header>

        <section class="content-area">

            <div class="welcome-section">
                <div>
                    <h2>Queue Overview</h2>
                    <p>View ticket activity and queue status for registered businesses.</p>
                </div>

                <div class="date-display">
                    <?= date("d M Y") ?>
                </div>
            </div>

            <section class="stats-grid">

                <div class="stat-card">
                    <div class="stat-icon blue">▤</div>
                    <div class="stat-label">Total Tickets Today</div>
                    <div class="stat-value"><?= number_format($stats["total"]) ?></div>
                    <div class="stat-description">All tickets created today</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon orange">◷</div>
                    <div class="stat-label">Waiting</div>
                    <div class="stat-value"><?= number_format($stats["waiting"]) ?></div>
                    <div class="stat-description">Customers waiting in queues</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon blue">↗</div>
                    <div class="stat-label">Called</div>
                    <div class="stat-value"><?= number_format($stats["called"]) ?></div>
                    <div class="stat-description">Tickets that have been called</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon purple">◉</div>
                    <div class="stat-label">Currently Serving</div>
                    <div class="stat-value"><?= number_format($stats["serving"]) ?></div>
                    <div class="stat-description">Customers currently being served</div>
                </div>

            </section>

            <section class="secondary-stats">

                <div class="secondary-card">
                    <span>Skipped</span>
                    <strong><?= number_format($stats["skipped"]) ?></strong>
                </div>

                <div class="secondary-card">
                    <span>Completed</span>
                    <strong><?= number_format($stats["completed"]) ?></strong>
                </div>

                <div class="secondary-card">
                    <span>Cancelled</span>
                    <strong><?= number_format($stats["cancelled"]) ?></strong>
                </div>

            </section>

            <section class="panel">

                <div class="panel-heading">
                    <div>
                        <h2>Business Queue Overview</h2>
                        <p>Today's queue activity for each registered business.</p>
                    </div>

                    <span class="result-count">
                        <?= count($businessSummary) ?> businesses
                    </span>
                </div>

                <?php if (!$businessSummary): ?>

                    <div class="empty-state">No businesses found.</div>

                <?php else: ?>

                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Business</th>
                                    <th>Queue Status</th>
                                    <th>Total Today</th>
                                    <th>Waiting</th>
                                    <th>Called</th>
                                    <th>Serving</th>
                                    <th>Completed</th>
                                    <th>Current Ticket</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($businessSummary as $business): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($business["name"]) ?></strong>
                                            <span class="table-subtext">
                                                <?= e($business["business_code"]) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <span class="queue-status <?= e(businessQueueClass($business["queue_status"])) ?>">
                                                <?= e(ucfirst($business["queue_status"])) ?>
                                            </span>
                                        </td>

                                        <td><?= (int)$business["total_today"] ?></td>
                                        <td><?= (int)$business["waiting"] ?></td>
                                        <td><?= (int)$business["called"] ?></td>
                                        <td><?= (int)$business["serving"] ?></td>
                                        <td><?= (int)$business["completed"] ?></td>

                                        <td>
                                            <strong>
                                                <?= e($business["current_ticket"] ?: "—") ?>
                                            </strong>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

            <section class="panel">

                <div class="panel-heading">
                    <div>
                        <h2>Today's Queue Tickets</h2>
                        <p>Customer and ticket details for today's queues.</p>
                    </div>

                    <span class="result-count">
                        <?= count($tickets) ?> tickets shown
                    </span>
                </div>

                <form method="GET" class="filter-form">

                    <select name="business_id">
                        <option value="0">All Businesses</option>

                        <?php foreach ($businesses as $business): ?>
                            <option
                                value="<?= (int)$business["id"] ?>"
                                <?= $businessId === (int)$business["id"] ? "selected" : "" ?>
                            >
                                <?= e($business["name"]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="status">
                        <option value="all">All Ticket Statuses</option>

                        <?php foreach ($statusOptions as $option): ?>
                            <option
                                value="<?= e($option) ?>"
                                <?= $status === $option ? "selected" : "" ?>
                            >
                                <?= e($option) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <button type="submit" class="primary-button">
                        Apply Filters
                    </button>

                    <a href="queues.php" class="button-light">
                        Clear
                    </a>

                </form>

                <?php if (!$tickets): ?>

                    <div class="empty-state">
                        No tickets match the selected filters for today.
                    </div>

                <?php else: ?>

                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Ticket</th>
                                    <th>Customer</th>
                                    <th>Business</th>
                                    <th>Queue Position</th>
                                    <th>Status</th>
                                    <th>Joined</th>
                                    <th>Called</th>
                                    <th>Service Started</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($tickets as $ticket): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($ticket["ticket_number"]) ?></strong>
                                        </td>

                                        <td>
                                            <strong><?= e($ticket["customer_name"]) ?></strong>
                                            <span class="table-subtext">
                                                <?= e($ticket["customer_phone"] ?: $ticket["customer_email"]) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <strong><?= e($ticket["business_name"]) ?></strong>
                                            <span class="table-subtext">
                                                <?= e($ticket["business_code"]) ?>
                                            </span>
                                        </td>

                                        <td><?= (int)$ticket["queue_order"] ?></td>

                                        <td>
                                            <span class="status-badge <?= e(ticketStatusClass($ticket["status"])) ?>">
                                                <?= e($ticket["status"]) ?>
                                            </span>
                                        </td>

                                        <td><?= e($ticket["joined_at"] ?: "—") ?></td>
                                        <td><?= e($ticket["called_at"] ?: "—") ?></td>
                                        <td><?= e($ticket["service_started_at"] ?: "—") ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

        </section>

    </main>

</div>

</body>
</html>