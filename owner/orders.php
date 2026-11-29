<?php
session_start();
require_once __DIR__ . '/../config/db.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'owner') {
    header("Location: ../login.php");
    exit();
}
$owner_name = isset($_SESSION['username']) ? $_SESSION['username'] : "owner";

// Fetch lahat ng orders kasama ang Admin details para sa Approved, Declined, at Cancelled requests
$orders_query = $pdo->query("SELECT o.*, 
                             u1.username as approved_admin, 
                             u2.username as declined_admin,
                             u3.username as cancelled_admin 
                             FROM orders o 
                             LEFT JOIN users u1 ON o.approved_by = u1.id 
                             LEFT JOIN users u2 ON o.declined_by = u2.id 
                             LEFT JOIN users u3 ON o.cancelled_by = u3.id 
                             ORDER BY o.id DESC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Management | Owner Panel</title>
    <link rel="icon" type="image/png" href="../assets/favicon.png?v=20261129">
    <link rel="shortcut icon" type="image/png" href="../assets/favicon.png?v=20261129">
    <link rel="apple-touch-icon" href="../assets/favicon.png?v=20261129">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
body{
    margin:0;
    overflow-x:hidden;
    background:#f8f9fa;
    padding-top: 56px;
}

/* NAVBAR */
.navbar{
    height:56px;
    z-index:1100;
    position:fixed;
    top:0;
    left:0;
    right:0;
}

/* SIDEBAR */
.sidebar{
    position:fixed;
    top:56px;
    left:0;
    width:260px;
    height:calc(100vh - 56px);
    background:#001f4d;
    padding:20px;
    overflow-y:auto;
    display:flex;
    flex-direction:column;
    box-shadow:4px 0 15px rgba(0,0,0,0.15);
    transition: transform 0.3s ease;
    z-index: 1040;
}

/* LINKS */
.sidebar-link{
    color:#adb5bd;
    text-decoration:none;
    padding:12px 14px;
    border-radius:8px;
    margin-bottom:8px;
    font-size:15px;
    font-weight:500;
    display:block;
    transition:0.3s;
}

.sidebar-link i{
    margin-right:8px;
}

.sidebar-link:hover{
    background:#0d6efd;
    color:#fff;
    padding-left:20px;
}

.sidebar-link.active{
    background:#0d6efd;
    color:#fff;
}

/* LOGOUT */
.logout-section{
    margin-top:auto;
    padding-top:15px;
    border-top:1px solid rgba(255,255,255,0.2);
}

/* MAIN CONTENT */
.main-content{
    margin-left:260px;
    padding:20px;
    min-height:calc(100vh - 56px);
    box-sizing:border-box;
    transition: margin 0.3s ease;
}

/* SCROLLBAR */
.sidebar::-webkit-scrollbar{
    width:5px;
}

.sidebar::-webkit-scrollbar-thumb{
    background:#0d6efd;
    border-radius:10px;
}

/* MOBILE RESPONSIVENESS */
@media (max-width: 991.98px) {
    .sidebar {
        transform: translateX(-100%);
    }
    .sidebar.show {
        transform: translateX(0);
    }
    .main-content {
        margin-left: 0;
    }
}
    </style>
</head>
<body>

<nav class="navbar navbar-dark px-3" style="background-color:#051c3c;">
    <div class="d-flex align-items-center w-100 justify-content-between">
        <div class="d-flex align-items-center gap-2">
            <span class="navbar-brand fw-bold mb-0">Owner Panel</span>
        </div>
        <div class="d-flex align-items-center text-white gap-3">
            <span>
                Welcome, <strong><?= htmlspecialchars($owner_name); ?></strong>
            </span>
            <button class="btn btn-outline-light btn-sm d-lg-none" type="button" id="sidebarToggle" aria-label="Toggle sidebar">
                <i class="bi bi-list fs-5"></i>
            </button>
        </div>
    </div>
</nav>

<div class="sidebar" id="appSidebar">
    <a href="dashboard.php" class="sidebar-link"><i class="bi bi-graph-up-arrow"></i> Dashboard</a>
    <a href="sales.php" class="sidebar-link"><i class="bi bi-cash-stack"></i> Sales</a>
    <a href="inventory.php" class="sidebar-link"><i class="bi bi-box-seam"></i> Inventory</a>
    <a href="orders.php" class="sidebar-link active"><i class="bi bi-clipboard-check"></i> Order Mgt. Monitoring</a>
    <a href="history.php" class="sidebar-link"><i class="bi bi-clock-history"></i> History</a>
    <a href="auditTrail.php" class="sidebar-link"><i class="bi bi-shield-lock"></i> Audit Trail</a>
     <a href="accountManagement.php" class="sidebar-link"><i class="bi bi-person-gear"></i> Account Management</a>
    <div class="logout-section">
        <a href="../logout.php" class="sidebar-link text-danger" onclick="return appConfirmLink(event, this, 'Are you sure you want to log out?', { title: 'Log Out', confirmText: 'Yes, Log Out', variant: 'danger' })">
            <i class="bi bi-box-arrow-right"></i> Logout
        </a>
    </div>
</div>

<div class="main-content">
    <h3>All Customer Orders</h3>
    <div class="card shadow-sm mt-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Order ID</th>
                            <th>Customer</th>
                            <th>Status</th>
                            <th>Processed By (Admin)</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php 
                    $rows = $orders_query->fetchAll(PDO::FETCH_ASSOC);
                    foreach($rows as $row) { 
                        $status = strtolower(trim($row['status']));

                        // Dynamic Status Badge Color matching Dashboard logic
                        if (in_array($status, ['declined', 'cancelled', 'canceled'])) {
                            $badge_bg = 'bg-danger text-white';
                        } elseif ($status === 'pending') {
                            $badge_bg = 'bg-warning text-dark';
                        } else {
                            // Approved, Preparing, Completed, Out-for-delivery, etc.
                            $badge_bg = 'bg-success text-white';
                        }
                    ?>
                    <tr>
                        <td>#<?php echo $row['id']; ?></td>
                        <td><?php echo htmlspecialchars($row['fullname'] . ' ' . $row['surname']); ?></td>
                        <td>
                            <span class="badge <?php echo $badge_bg; ?>"><?php echo ucfirst($status); ?></span>
                        </td>
                        <td>
                            <?php 
                                if (in_array($status, ['cancelled', 'canceled'])) {
                                    if (!empty($row['cancelled_admin'])) {
                                        echo '<span class="text-danger">Admin Approved: <strong>' . htmlspecialchars($row['cancelled_admin']) . '</strong></span>';
                                    } elseif (($row['cancellation_mode'] ?? '') === 'automatic') {
                                        echo '<span class="text-info fw-semibold">Automatic (Customer)</span>';
                                    } else {
                                        echo '<small class="text-muted">Customer / System</small>';
                                    }
                                } elseif ($status === 'declined') {
                                    if (!empty($row['declined_admin'])) {
                                        echo '<span class="text-danger">Declined: <strong>' . htmlspecialchars($row['declined_admin']) . '</strong></span>';
                                    } else {
                                        echo '<small class="text-muted">N/A</small>';
                                    }
                                } else {
                                    if (!empty($row['approved_admin'])) {
                                        echo '<span class="text-success">Approved: <strong>' . htmlspecialchars($row['approved_admin']) . '</strong></span>';
                                    } else {
                                        echo '<small class="text-muted">N/A</small>';
                                    }
                                }
                            ?>
                        </td>
                        <td><?php echo date('M d, Y', strtotime($row['order_date'])); ?></td>
                    </tr>
                    <?php } ?>
                    <?php if(count($rows) == 0): ?>
                    <tr>
                        <td colspan="5" class="text-center py-3 text-muted">No order record</td>
                    </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    const sidebarToggle = document.getElementById('sidebarToggle');
    const appSidebar = document.getElementById('appSidebar');
    if(sidebarToggle && appSidebar) {
        sidebarToggle.addEventListener('click', function() {
            appSidebar.classList.toggle('show');
        });
        document.addEventListener('click', function(event) {
            if (window.innerWidth < 992) {
                if (!appSidebar.contains(event.target) && !sidebarToggle.contains(event.target)) {
                    appSidebar.classList.remove('show');
                }
            }
        });
    }
});
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php require_once __DIR__ . '/../includes/app_modal.php'; ?>
</body>
</html>