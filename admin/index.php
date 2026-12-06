<?php

require_once __DIR__ . "/includes/bootstrap.php";

requireAdmin();


// CUSTOMER STATISTICS
$customerCount = $pdo->query(
    "SELECT COUNT(*) FROM users WHERE role = 'customer'"
)->fetchColumn();


// BUSINESS STATISTICS
$businessStats = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        SUM(approval_status = 'approved') AS approved,
        SUM(approval_status = 'pending') AS pending,
        SUM(approval_status = 'rejected') AS rejected
     FROM businesses"
)->fetch();


// TODAY'S TICKET STATISTICS
$ticketStats = $pdo->query(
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
)->fetch();


// BUSINESSES CURRENTLY HAVING ACTIVE QUEUES
$activeQueueCount = $pdo->query(
    "SELECT COUNT(DISTINCT business_id)
     FROM queue_tickets
     WHERE queue_date = CURDATE()
     AND status IN ('Waiting', 'Called', 'Serving')"
)->fetchColumn();


// RECENT TICKETS
$recentTickets = $pdo->query(
    "SELECT
        qt.id,
        qt.ticket_number,
        qt.status,
        qt.queue_date,
        qt.joined_at,
        u.name AS customer_name,
        b.name AS business_name
     FROM queue_tickets qt
     INNER JOIN users u ON u.id = qt.customer_id
     INNER JOIN businesses b ON b.id = qt.business_id
     ORDER BY qt.created_at DESC
     LIMIT 8"
)->fetchAll();


// RECENT BUSINESS APPLICATIONS
$recentApplications = $pdo->query(
    "SELECT
        b.id,
        b.name,
        b.category,
        b.approval_status,
        b.created_at,
        u.name AS owner_name
     FROM businesses b
     INNER JOIN users u ON u.id = b.owner_id
     ORDER BY b.created_at DESC
     LIMIT 5"
)->fetchAll();


// HELPER VALUES
$totalBusinesses = (int)($businessStats["total"] ?? 0);
$approvedBusinesses = (int)($businessStats["approved"] ?? 0);
$pendingBusinesses = (int)($businessStats["pending"] ?? 0);
$rejectedBusinesses = (int)($businessStats["rejected"] ?? 0);

$totalTickets = (int)($ticketStats["total"] ?? 0);
$waitingTickets = (int)($ticketStats["waiting"] ?? 0);
$calledTickets = (int)($ticketStats["called"] ?? 0);
$servingTickets = (int)($ticketStats["serving"] ?? 0);
$completedTickets = (int)($ticketStats["completed"] ?? 0);
$skippedTickets = (int)($ticketStats["skipped"] ?? 0);
$cancelledTickets = (int)($ticketStats["cancelled"] ?? 0);

$adminName = $_SESSION["admin_name"] ?? "Administrator";

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dashboard | Q-Less Admin</title>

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

            <a href="index.php" class="nav-link active">
                <span>▦</span> Dashboard
            </a>

            <a href="applications.php" class="nav-link">
                <span>▤</span> Applications
                <?php if ($pendingBusinesses > 0): ?>
                    <span class="nav-count">
                        <?= $pendingBusinesses ?>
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
                <h1>Dashboard Overview</h1>
                <p>Monitor the overall performance of Q-Less.</p>
            </div>

            <div class="topbar-right">
                <span class="admin-badge">Administrator</span>
            </div>

        </header>


        <section class="content-area">

            <!-- WELCOME -->
            <div class="welcome-section">
                <div>
                    <h2>Welcome back, <?= e($adminName) ?>!</h2>
                    <p>Here is what is happening across your system.</p>
                </div>

                <div class="date-display">
                    <?= date("d M Y") ?>
                </div>
            </div>


            <!-- STATISTICS -->
            <div class="stats-grid">

                <div class="stat-card">
                    <div class="stat-icon blue">♙</div>
                    <div class="stat-label">Total Customers</div>
                    <div class="stat-value">
                        <?= number_format((int)$customerCount) ?>
                    </div>
                    <div class="stat-description">
                        Registered customer accounts
                    </div>
                </div>


                <div class="stat-card">
                    <div class="stat-icon green">▣</div>
                    <div class="stat-label">Total Businesses</div>
                    <div class="stat-value">
                        <?= number_format($totalBusinesses) ?>
                    </div>
                    <div class="stat-description">
                        <?= $approvedBusinesses ?> approved businesses
                    </div>
                </div>


                <div class="stat-card">
                    <div class="stat-icon orange">◷</div>
                    <div class="stat-label">Pending Applications</div>
                    <div class="stat-value">
                        <?= number_format($pendingBusinesses) ?>
                    </div>
                    <div class="stat-description">
                        Awaiting administrator review
                    </div>
                </div>


                <div class="stat-card">
                    <div class="stat-icon purple">▤</div>
                    <div class="stat-label">Today's Tickets</div>
                    <div class="stat-value">
                        <?= number_format($totalTickets) ?>
                    </div>
                    <div class="stat-description">
                        Tickets created today
                    </div>
                </div>

            </div>


            <!-- QUEUE OVERVIEW -->
            <div class="section-heading">
                <div>
                    <h2>Queue Overview</h2>
                    <p>Today's ticket status across all businesses.</p>
                </div>
            </div>


            <div class="queue-summary-grid">

                <div class="queue-summary waiting">
                    <span>Waiting</span>
                    <strong><?= $waitingTickets ?></strong>
                </div>

                <div class="queue-summary called">
                    <span>Called</span>
                    <strong><?= $calledTickets ?></strong>
                </div>

                <div class="queue-summary serving">
                    <span>Serving</span>
                    <strong><?= $servingTickets ?></strong>
                </div>

                <div class="queue-summary completed">
                    <span>Completed</span>
                    <strong><?= $completedTickets ?></strong>
                </div>

                <div class="queue-summary skipped">
                    <span>Skipped</span>
                    <strong><?= $skippedTickets ?></strong>
                </div>

                <div class="queue-summary cancelled">
                    <span>Cancelled</span>
                    <strong><?= $cancelledTickets ?></strong>
                </div>

            </div>


            <div class="overview-grid">

                <!-- RECENT TICKETS -->
                <div class="panel">

                    <div class="panel-heading">
                        <div>
                            <h2>Recent Queue Activity</h2>
                            <p>Latest tickets across Q-Less.</p>
                        </div>

                        <a href="queues.php" class="view-link">
                            View all
                        </a>
                    </div>


                    <div class="table-wrapper">

                        <table>

                            <thead>
                                <tr>
                                    <th>Ticket</th>
                                    <th>Customer</th>
                                    <th>Business</th>
                                    <th>Status</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if (empty($recentTickets)): ?>

                                <tr>
                                    <td colspan="4" class="empty-state">
                                        No ticket records found.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($recentTickets as $ticket): ?>

                                    <tr>
                                        <td>
                                            <strong>
                                                <?= e($ticket["ticket_number"]) ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?= e($ticket["customer_name"]) ?>
                                        </td>

                                        <td>
                                            <?= e($ticket["business_name"]) ?>
                                        </td>

                                        <td>
                                            <span class="status-badge status-<?= strtolower($ticket["status"]) ?>">
                                                <?= e($ticket["status"]) ?>
                                            </span>
                                        </td>
                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                </div>


                <!-- RECENT APPLICATIONS -->
                <div class="panel">

                    <div class="panel-heading">
                        <div>
                            <h2>Business Applications</h2>
                            <p>Recently registered businesses.</p>
                        </div>

                        <a href="applications.php" class="view-link">
                            View all
                        </a>
                    </div>


                    <div class="application-list">

                        <?php if (empty($recentApplications)): ?>

                            <p class="empty-state">
                                No business applications found.
                            </p>

                        <?php else: ?>

                            <?php foreach ($recentApplications as $application): ?>

                                <div class="application-item">

                                    <div class="application-icon">
                                        ▣
                                    </div>

                                    <div class="application-info">

                                        <strong>
                                            <?= e($application["name"]) ?>
                                        </strong>

                                        <span>
                                            Owner: <?= e($application["owner_name"]) ?>
                                        </span>

                                        <span>
                                            <?= e($application["category"] ?? "Uncategorised") ?>
                                        </span>

                                    </div>

                                    <span class="status-badge status-<?= e($application["approval_status"]) ?>">
                                        <?= e(ucfirst($application["approval_status"])) ?>
                                    </span>

                                </div>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </div>

                </div>

            </div>


            <!-- SYSTEM SUMMARY -->
            <div class="system-summary">

                <div>
                    <span>Approved Businesses</span>
                    <strong><?= $approvedBusinesses ?></strong>
                </div>

                <div>
                    <span>Rejected Applications</span>
                    <strong><?= $rejectedBusinesses ?></strong>
                </div>

                <div>
                    <span>Active Queue Businesses</span>
                    <strong><?= (int)$activeQueueCount ?></strong>
                </div>

                <div>
                    <span>Total Tickets Today</span>
                    <strong><?= $totalTickets ?></strong>
                </div>

            </div>

        </section>

    </main>

</div>

</body>
</html>
