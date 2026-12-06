<?php
require_once __DIR__ . "/includes/bootstrap.php";
requireAdmin();

$search = trim($_GET["search"] ?? "");
$viewId = (int)($_GET["view"] ?? 0);
$adminName = $_SESSION["admin_name"] ?? "Administrator";

// Customer statistics
$customerCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM users WHERE role = 'customer'"
)->fetchColumn();

$ticketCount = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM queue_tickets q
     INNER JOIN users u ON u.id = q.customer_id
     WHERE u.role = 'customer'"
)->fetchColumn();

$activeCount = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM queue_tickets q
     INNER JOIN users u ON u.id = q.customer_id
     WHERE u.role = 'customer'
     AND q.queue_date = CURDATE()
     AND q.status IN ('Waiting', 'Called', 'Serving', 'Skipped')"
)->fetchColumn();

// Get customers
$sql = "
    SELECT
        u.id,
        u.name,
        u.email,
        u.phone,
        u.created_at,
        (
            SELECT COUNT(*)
            FROM queue_tickets q
            WHERE q.customer_id = u.id
        ) AS total_tickets
    FROM users u
    WHERE u.role = 'customer'
";

$params = [];

if ($search !== "") {
    $sql .= "
        AND (
            u.name LIKE ?
            OR u.email LIKE ?
            OR u.phone LIKE ?
        )
    ";

    $term = "%" . $search . "%";
    $params = [$term, $term, $term];
}

$sql .= " ORDER BY u.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$customers = $stmt->fetchAll();

// Selected customer and ticket history
$selectedCustomer = null;
$customerTickets = [];

if ($viewId > 0) {
    $customerStmt = $pdo->prepare(
        "SELECT id, name, email, phone, created_at
         FROM users
         WHERE id = ? AND role = 'customer'
         LIMIT 1"
    );

    $customerStmt->execute([$viewId]);
    $selectedCustomer = $customerStmt->fetch();

    if ($selectedCustomer) {
        $ticketStmt = $pdo->prepare(
            "SELECT
                q.id,
                q.ticket_number,
                q.queue_date,
                q.status,
                q.queue_order,
                q.joined_at,
                q.called_at,
                q.completed_at,
                b.name AS business_name
             FROM queue_tickets q
             INNER JOIN businesses b ON b.id = q.business_id
             WHERE q.customer_id = ?
             ORDER BY q.queue_date DESC, q.joined_at DESC
             LIMIT 50"
        );

        $ticketStmt->execute([$viewId]);
        $customerTickets = $ticketStmt->fetchAll();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers | Q-Less Admin</title>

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
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 25px;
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

        .search-form {
            display: flex;
            gap: 9px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .search-form input {
            flex: 1;
            min-width: 200px;
            padding: 11px 13px;
            border: 1px solid #dbe2ea;
            border-radius: 7px;
            outline: none;
            font-size: 13px;
        }

        .search-form input:focus {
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

        .text-link {
            color: #2563eb;
            font-size: 12px;
            font-weight: bold;
        }

        .text-link:hover {
            text-decoration: underline;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            min-width: 750px;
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

        .customer-profile-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            padding: 18px;
            background: #f8fafc;
            border: 1px solid #eef0f4;
            border-radius: 9px;
        }

        .customer-profile-grid > div {
            min-width: 0;
        }

        .detail-label {
            display: block;
            color: #94a3b8;
            font-size: 11px;
            margin-bottom: 7px;
        }

        .customer-profile-grid strong {
            display: block;
            color: #27344b;
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        .history-heading {
            margin-top: 25px;
        }

        .status-badge {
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

        .status-completed {
            background: #dcfce7;
            color: #15803d;
        }

        .status-skipped {
            background: #f1f5f9;
            color: #475569;
        }

        .status-cancelled {
            background: #fee2e2;
            color: #b91c1c;
        }

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 900px) {
            .customer-profile-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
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

            .customer-profile-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 480px) {
            .welcome-section {
                flex-direction: column;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .search-form input {
                width: 100%;
            }

            .search-form button,
            .search-form a {
                text-align: center;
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

            <a href="customers.php" class="nav-link active">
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

            <a href="logout.php" class="logout-link">↪ Logout</a>
        </div>

    </aside>

    <main class="main-content">

        <header class="topbar">
            <div>
                <h1>Customer Management</h1>
                <p>View registered customers and their queue ticket history.</p>
            </div>

            <span class="admin-badge">Administrator</span>
        </header>

        <section class="content-area">

            <div class="welcome-section">
                <div>
                    <h2>Customer Overview</h2>
                    <p>Manage customer accounts and review their ticket activity.</p>
                </div>

                <div class="date-display">
                    <?= date("d M Y") ?>
                </div>
            </div>

            <section class="stats-grid">

                <div class="stat-card">
                    <div class="stat-icon blue">♙</div>
                    <div class="stat-label">Registered Customers</div>
                    <div class="stat-value"><?= number_format($customerCount) ?></div>
                    <div class="stat-description">Total customer accounts</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon green">▤</div>
                    <div class="stat-label">Total Tickets</div>
                    <div class="stat-value"><?= number_format($ticketCount) ?></div>
                    <div class="stat-description">Tickets created by customers</div>
                </div>

                <div class="stat-card">
                    <div class="stat-icon orange">◷</div>
                    <div class="stat-label">Active Tickets Today</div>
                    <div class="stat-value"><?= number_format($activeCount) ?></div>
                    <div class="stat-description">Waiting, called, serving or skipped</div>
                </div>

            </section>

            <?php if ($viewId > 0): ?>
                <section class="panel">

                    <?php if ($selectedCustomer): ?>

                        <div class="panel-heading">
                            <div>
                                <h2>Customer Details</h2>
                                <p>Account information and recent ticket history.</p>
                            </div>

                            <a class="text-link" href="customers.php">
                                Back to customers
                            </a>
                        </div>

                        <div class="customer-profile-grid">
                            <div>
                                <span class="detail-label">Name</span>
                                <strong><?= e($selectedCustomer["name"]) ?></strong>
                            </div>

                            <div>
                                <span class="detail-label">Email</span>
                                <strong><?= e($selectedCustomer["email"]) ?></strong>
                            </div>

                            <div>
                                <span class="detail-label">Phone</span>
                                <strong><?= e($selectedCustomer["phone"] ?: "Not provided") ?></strong>
                            </div>

                            <div>
                                <span class="detail-label">Registered</span>
                                <strong><?= e($selectedCustomer["created_at"]) ?></strong>
                            </div>
                        </div>

                        <div class="panel-heading history-heading">
                            <div>
                                <h2>Ticket History</h2>
                                <p>Showing the most recent 50 tickets.</p>
                            </div>

                            <span class="result-count">
                                <?= count($customerTickets) ?> tickets
                            </span>
                        </div>

                        <?php if (!$customerTickets): ?>
                            <div class="empty-state">
                                This customer has no ticket history.
                            </div>
                        <?php else: ?>
                            <div class="table-wrapper">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Ticket</th>
                                            <th>Business</th>
                                            <th>Date</th>
                                            <th>Status</th>
                                            <th>Joined</th>
                                            <th>Called</th>
                                            <th>Completed</th>
                                        </tr>
                                    </thead>

                                    <tbody>
                                        <?php foreach ($customerTickets as $ticket): ?>
                                            <?php
                                            $ticketStatusClass = "status-" . strtolower($ticket["status"]);
                                            ?>

                                            <tr>
                                                <td><strong><?= e($ticket["ticket_number"]) ?></strong></td>
                                                <td><?= e($ticket["business_name"]) ?></td>
                                                <td><?= e($ticket["queue_date"]) ?></td>
                                                <td>
                                                    <span class="status-badge <?= e($ticketStatusClass) ?>">
                                                        <?= e($ticket["status"]) ?>
                                                    </span>
                                                </td>
                                                <td><?= e($ticket["joined_at"] ?: "—") ?></td>
                                                <td><?= e($ticket["called_at"] ?: "—") ?></td>
                                                <td><?= e($ticket["completed_at"] ?: "—") ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                    <?php else: ?>

                        <div class="empty-state">Customer account not found.</div>
                        <a class="text-link" href="customers.php">Back to customers</a>

                    <?php endif; ?>

                </section>
            <?php endif; ?>

            <section class="panel">

                <div class="panel-heading">
                    <div>
                        <h2>Customer Directory</h2>
                        <p>All registered customer accounts.</p>
                    </div>

                    <span class="result-count">
                        <?= count($customers) ?> results
                    </span>
                </div>

                <form method="GET" class="search-form">
                    <input
                        type="text"
                        name="search"
                        placeholder="Search by name, email, or phone..."
                        value="<?= e($search) ?>"
                    >

                    <button type="submit" class="primary-button">Search</button>

                    <?php if ($search !== ""): ?>
                        <a href="customers.php" class="button-light">Clear</a>
                    <?php endif; ?>
                </form>

                <?php if (!$customers): ?>

                    <div class="empty-state">
                        No customers found.
                    </div>

                <?php else: ?>

                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Registered</th>
                                    <th>Total Tickets</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($customers as $customer): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($customer["name"]) ?></strong>
                                        </td>

                                        <td><?= e($customer["email"]) ?></td>
                                        <td><?= e($customer["phone"] ?: "—") ?></td>
                                        <td><?= e($customer["created_at"]) ?></td>
                                        <td><?= (int)$customer["total_tickets"] ?></td>

                                        <td>
                                            <a
                                                class="text-link"
                                                href="customers.php?view=<?= (int)$customer["id"] ?>"
                                            >
                                                View History
                                            </a>
                                        </td>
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