<?php
// Is the request using HTTPS? (also true behind a proxy or load balancer)
$is_secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

// Cookie settings must be set BEFORE the session starts.
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,           // expires when the browser closes
        'path'     => '/',         // valid across the whole site
        'domain'   => '',          // current domain only
        'secure'   => $is_secure,  // only sent over HTTPS when the site uses HTTPS
        'httponly' => true,        // JavaScript cannot read it (limits XSS damage)
        'samesite' => 'Lax',       // not sent on most cross-site requests (limits CSRF)
    ]);
    session_start();
}

// Production: show nothing to visitors, but keep a private log for you.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/logs/php_errors.log');

// Database connection
require_once __DIR__ . '/includes/db.php';

// Check if user is logged in using the session variables from login.php
if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Check if user has the correct role
if ($_SESSION['role'] !== 'collector' && $_SESSION['role'] !== 'admin') {
    session_destroy();
    header("Location: login.php");
    exit();
}

// === ADMIN/COLLECTOR DATE CHANGE: role flag ===
$is_admin = ($_SESSION['role'] === 'admin');

$user_id = $_SESSION['user_id'];
$collector_id = $user_id; // In your system, collector ID is the same as user ID

// === ADMIN/COLLECTOR DATE CHANGE: admin-only date-change handler ===
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_work_date'])) {
    $new_date = $_POST['work_date'] ?? '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $new_date)) {
        $d = DateTime::createFromFormat('Y-m-d', $new_date);
        if ($d && $d->format('Y-m-d') === $new_date && $new_date <= date('Y-m-d')) {
            $_SESSION['admin_work_date'] = $new_date;
            $_SESSION['message'] = "Working date set to " . date('F j, Y', strtotime($new_date));
            $_SESSION['message_type'] = "success";
            $_SESSION['message_time'] = time();
        } else {
            $_SESSION['message'] = "Invalid date selected (cannot be in the future)";
            $_SESSION['message_type'] = "error";
            $_SESSION['message_time'] = time();
        }
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit();
}

// Handle route selection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['select_route'])) {
    $route_id = intval($_POST['route_id']);
    
    // Verify the collector has access to this route
    $check_route_sql = "SELECT id FROM routes WHERE id = ?";
    $check_route_stmt = $conn->prepare($check_route_sql);
    $check_route_stmt->bind_param("i", $route_id);
    $check_route_stmt->execute();
    
    if ($check_route_stmt->get_result()->num_rows > 0) {
        $_SESSION['selected_route'] = $route_id;
        $_SESSION['message'] = "Route selected successfully";
        $_SESSION['message_type'] = "success";
        $_SESSION['message_time'] = time();
    } else {
        $_SESSION['message'] = "Invalid route selected";
        $_SESSION['message_type'] = "error";
        $_SESSION['message_time'] = time();
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit();
}

// Get collector details from users table (since collectors are in users table)
$collector_sql = "SELECT * FROM users WHERE id = ? AND role = 'collector'";
$collector_stmt = $conn->prepare($collector_sql);
$collector_stmt->bind_param("i", $collector_id);
$collector_stmt->execute();
$collector_result = $collector_stmt->get_result();

// === ADMIN/COLLECTOR DATE CHANGE: allow admin without a collector row ===
if ($collector_result->num_rows === 0) {
    if ($is_admin) {
        // Admin viewing dashboard — no collector record needed
        $collector = ['name' => $_SESSION['name'] ?? 'Admin', 'id' => $user_id];
    } else {
        session_destroy();
        header("Location: login.php");
        exit();
    }
} else {
    $collector = $collector_result->fetch_assoc();
}

// === ADMIN/COLLECTOR DATE CHANGE: role-aware working date ===
if ($is_admin) {
    $today = $_SESSION['admin_work_date'] ?? date('Y-m-d');
    // Validate stored date
    $d = DateTime::createFromFormat('Y-m-d', $today);
    if (!$d || $d->format('Y-m-d') !== $today || $today > date('Y-m-d')) {
        $today = date('Y-m-d');
        $_SESSION['admin_work_date'] = $today;
    }
} else {
    $today = date('Y-m-d'); // Collectors: today only
}

// === ADMIN/COLLECTOR DATE CHANGE: is this a past-date view? ===
$is_past_date = ($today !== date('Y-m-d'));

// Dashboard calculations
$dashboard_data = [
    'today_total' => 0,
    'today_farmers' => 0,
    'today_farmers_route' => 0,
    'total_farmers_route' => 0,
    'remaining_farmers' => 0
];

// Get routes
$routes_sql = "SELECT * FROM routes ORDER BY name";
$routes_result = $conn->query($routes_sql);
$routes = [];
while ($row = $routes_result->fetch_assoc()) {
    $routes[] = $row;
}

// Get selected route (from session or first route)
$selected_route_id = $_SESSION['selected_route'] ?? ($routes[0]['id'] ?? 0);

// Get selected route name
$selected_route_name = '';
if ($selected_route_id > 0) {
    foreach ($routes as $route) {
        if ($route['id'] == $selected_route_id) {
            $selected_route_name = $route['name'];
            break;
        }
    }
}

// If route is selected, get farmers data
$farmers = [];
if ($selected_route_id > 0) {
    // Count total farmers in route
    $total_farmers_sql = "SELECT COUNT(*) as total FROM farmers WHERE route_id = ?";
    $total_farmers_stmt = $conn->prepare($total_farmers_sql);
    $total_farmers_stmt->bind_param("i", $selected_route_id);
    $total_farmers_stmt->execute();
    $total_farmers_result = $total_farmers_stmt->get_result()->fetch_assoc();
    $dashboard_data['total_farmers_route'] = $total_farmers_result['total'] ?? 0;
    
    // Count farmers collected on WORKING DATE in THIS ROUTE only
    $today_route_sql = "SELECT COUNT(DISTINCT mc.farmer_id) as farmers, 
                        COALESCE(SUM(mc.qty), 0) as total
                        FROM milk_collections mc
                        INNER JOIN farmers f ON mc.farmer_id = f.id
                        WHERE mc.collection_date = ? 
                        AND f.route_id = ?";
    $today_route_stmt = $conn->prepare($today_route_sql);
    $today_route_stmt->bind_param("si", $today, $selected_route_id);
    $today_route_stmt->execute();
    $today_route_result = $today_route_stmt->get_result()->fetch_assoc();
    
    $dashboard_data['today_farmers_route'] = $today_route_result['farmers'] ?? 0;
    $dashboard_data['today_total'] = $today_route_result['total'] ?? 0;
    
    // === ADMIN/COLLECTOR DATE CHANGE: admin sees ALL collectors for the date ===
    if ($is_admin) {
        $all_today_sql = "SELECT COUNT(DISTINCT farmer_id) as farmers, 
                          COALESCE(SUM(qty), 0) as total 
                          FROM milk_collections 
                          WHERE collection_date = ?";
        $all_today_stmt = $conn->prepare($all_today_sql);
        $all_today_stmt->bind_param("s", $today);
    } else {
        $all_today_sql = "SELECT COUNT(DISTINCT farmer_id) as farmers, 
                          COALESCE(SUM(qty), 0) as total 
                          FROM milk_collections 
                          WHERE collector_id = ? AND collection_date = ?";
        $all_today_stmt = $conn->prepare($all_today_sql);
        $all_today_stmt->bind_param("is", $collector_id, $today);
    }
    $all_today_stmt->execute();
    $all_today_result = $all_today_stmt->get_result()->fetch_assoc();
    $dashboard_data['today_farmers'] = $all_today_result['farmers'] ?? 0;
    
    // Calculate remaining farmers for this route
    $dashboard_data['remaining_farmers'] = $dashboard_data['total_farmers_route'] - $dashboard_data['today_farmers_route'];
    
    // Ensure remaining farmers is not negative
    if ($dashboard_data['remaining_farmers'] < 0) {
        $dashboard_data['remaining_farmers'] = 0;
    }
} else {
    // If no route selected, get overall collection for the working date
    if ($is_admin) {
        $today_sql = "SELECT COUNT(DISTINCT farmer_id) as farmers, 
                      COALESCE(SUM(qty), 0) as total 
                      FROM milk_collections 
                      WHERE collection_date = ?";
        $today_stmt = $conn->prepare($today_sql);
        $today_stmt->bind_param("s", $today);
    } else {
        $today_sql = "SELECT COUNT(DISTINCT farmer_id) as farmers, 
                      COALESCE(SUM(qty), 0) as total 
                      FROM milk_collections 
                      WHERE collector_id = ? AND collection_date = ?";
        $today_stmt = $conn->prepare($today_sql);
        $today_stmt->bind_param("is", $collector_id, $today);
    }
    $today_stmt->execute();
    $today_result = $today_stmt->get_result()->fetch_assoc();
    $dashboard_data['today_total'] = $today_result['total'] ?? 0;
    $dashboard_data['today_farmers'] = $today_result['farmers'] ?? 0;
    $dashboard_data['today_farmers_route'] = 0;
    $dashboard_data['total_farmers_route'] = 0;
    $dashboard_data['remaining_farmers'] = 0;
}

// Get farmers for the selected route (for the "Farmers" tab) with working-date collection
if ($selected_route_id > 0) {
    $all_farmers_sql = "SELECT f.*, r.name as route_name,
                        COALESCE(mc.qty, 0) as today_collected,
                        mc.corrected_by,
                        mc.is_correction,
                        mc.correction_reason,
                        uc.name as corrected_by_name,
                        uc2.name as collector_name,
                        mc.collector_id as collected_by_id
                        FROM farmers f 
                        LEFT JOIN routes r ON f.route_id = r.id
                        LEFT JOIN milk_collections mc ON f.id = mc.farmer_id 
                            AND mc.collection_date = ?
                        LEFT JOIN users uc ON mc.corrected_by = uc.id
                        LEFT JOIN users uc2 ON mc.collector_id = uc2.id
                        WHERE f.route_id = ? 
                        ORDER BY f.name";
    
    $all_farmers_stmt = $conn->prepare($all_farmers_sql);
    $all_farmers_stmt->bind_param("si", $today, $selected_route_id);
    $all_farmers_stmt->execute();
    $all_farmers_result = $all_farmers_stmt->get_result();
    $all_farmers = [];
    while ($row = $all_farmers_result->fetch_assoc()) {
        $all_farmers[] = $row;
    }
} else {
    $all_farmers = [];
}

// Get all farmers for search (for the "Search" tab) with working-date collection
$search_farmers_sql = "SELECT f.*, r.name as route_name,
                      COALESCE(mc.qty, 0) as today_collected,
                      mc.corrected_by,
                      mc.is_correction,
                      mc.correction_reason,
                      uc.name as corrected_by_name,
                      uc2.name as collector_name,
                      mc.collector_id as collected_by_id
                      FROM farmers f 
                      LEFT JOIN routes r ON f.route_id = r.id
                      LEFT JOIN milk_collections mc ON f.id = mc.farmer_id 
                          AND mc.collection_date = ?
                      LEFT JOIN users uc ON mc.corrected_by = uc.id
                      LEFT JOIN users uc2 ON mc.collector_id = uc2.id
                      ORDER BY f.name";
$search_farmers_stmt = $conn->prepare($search_farmers_sql);
$search_farmers_stmt->bind_param("s", $today);
$search_farmers_stmt->execute();
$search_farmers_result = $search_farmers_stmt->get_result();
$search_farmers = [];
while ($row = $search_farmers_result->fetch_assoc()) {
    $search_farmers[] = $row;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <link rel="icon" type="image/png" href="favicon.ico/ICON SG.png">
    <title>Collector Dashboard - Milk Collection System</title>
    <link rel="stylesheet" href="assets/collector-styles.css">
    <script src="https://unpkg.com/lucide@latest"></script>

</head>

<body>
    <div class="container">
        <!-- Header -->
        <div class="header">
            <div class="header-content">
                <div class="header-top">
                    <h1>Milk Collection System</h1>
                    <div class="user-info">
                        <div class="user-avatar"><?php echo strtoupper(substr($collector['name'], 0, 1)); ?></div>
                        <div class="user-details">
                            <div style="font-weight: 600; font-size: 14px;">
                                <?php echo htmlspecialchars($collector['name']); ?></div>
                        </div>

                        <?php if ($is_admin): ?>
                        <!-- === ADMIN: Back to Admin Dashboard + Exit Past Date === -->
                        <button class="back-admin-btn" onclick="location.href='index.php'">
                            <span style="margin-right: 5px;"></span> Back to Admin
                        </button>
                        <?php if ($is_past_date): ?>
                        <form method="POST" style="display:inline;">
                            <input type="hidden" name="set_work_date" value="1">
                            <input type="hidden" name="work_date" value="<?php echo date('Y-m-d'); ?>">
                            <button type="submit" class="exit-past-btn" title="Return to today's records">
                                Back to Today
                            </button>
                        </form>
                        <?php endif; ?>
                        <?php endif; ?>

                        <button class="logout-btn" onclick="location.href='logout.php'">
                            <span style="margin-right: 5px;"></span> Logout
                        </button>
                    </div>
                </div>
                <div style="font-size: 14px; opacity: 0.9; text-align: center;">
                    <?php if ($is_past_date): ?>
                    <span style="color:#f39c12; font-weight:600;">
                        Viewing: <?php echo date('l, F j, Y', strtotime($today)); ?>
                    </span>
                    <?php else: ?>
                    <?php echo date('l, F j, Y', strtotime($today)); ?>
                    <?php endif; ?>
                </div>
                <!-- === ADMIN/COLLECTOR DATE CHANGE: admin-only date bar === -->
                <?php if ($is_admin): ?>
                <div class="admin-date-bar">
                    <form method="POST">
                        <input type="hidden" name="set_work_date" value="1">
                        <label for="workDateInput"
                            style="font-size:13px; opacity:0.9; display:inline-flex; align-items:center; gap:6px;">
                            <i data-lucide="calendar"></i>
                            <span>Working date:</span>
                        </label>
                        <input id="workDateInput" type="date" name="work_date"
                            value="<?php echo htmlspecialchars($today); ?>" max="<?php echo date('Y-m-d'); ?>">
                        <button type="submit">Apply</button>
                        <?php if ($is_past_date): ?>
                        <span class="past-date-badge">
                            <i data-lucide="alert-triangle"></i>
                            <span>EDITING PAST RECORD: <?php echo date('M j, Y', strtotime($today)); ?></span>
                        </span>
                        <?php endif; ?>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Desktop Navigation Tabs -->
        <div class="tabs">
            <div class="tab active" onclick="switchTab('dashboard')">
                <i data-lucide="bar-chart-3"></i>
                <span>Dashboard</span>
            </div>
            <div class="tab" onclick="switchTab('farmers')">
                <i data-lucide="users"></i>
                <span>Farmers Collection</span>
            </div>
            <div class="tab" onclick="switchTab('search')">
                <i data-lucide="search"></i>
                <span>Quick Search</span>
            </div>
        </div>
        <!-- Messages -->
        <?php if (isset($_SESSION['message'])): 
            $message_time = $_SESSION['message_time'] ?? 0;
            $is_recent = (time() - $message_time) < 10; // Show auto-hide only for recent messages
        ?>
        <div
            class="alert alert-<?php echo $_SESSION['message_type'] === 'success' ? 'success' : ($_SESSION['message_type'] === 'warning' ? 'warning' : 'error'); ?> <?php echo $is_recent ? 'auto-hide' : ''; ?>">
            <?php 
                echo htmlspecialchars($_SESSION['message']); 
                unset($_SESSION['message']);
                unset($_SESSION['message_type']);
                unset($_SESSION['message_time']);
                ?>
        </div>
        <?php endif; ?>

        <!-- Dashboard Tab -->
        <div id="dashboard" class="tab-content active">
            <!-- Route Selector Button -->
            <button class="route-selector-btn" onclick="openRouteModal()">
                <span class="route-icon"><i data-lucide="map-pin"></i></span>
                <?php if ($selected_route_id > 0): ?>
                <span>Current Route: <?php echo htmlspecialchars($selected_route_name); ?></span>
                <?php else: ?>
                <span>Select a Route to Begin Collection</span>
                <?php endif; ?>
                <span class="route-icon"><i data-lucide="chevron-down"></i></span>
            </button>

            <?php if ($selected_route_id > 0): ?>
            <!-- Current Route Info -->
            <div class="current-route-info">
                <h3><?php echo htmlspecialchars($selected_route_name); ?></h3>
                <div class="route-stats">
                    <div class="route-stat">
                        <span class="route-stat-value"><?php echo $dashboard_data['today_farmers_route']; ?></span>
                        <span class="route-stat-label">Collected
                            <?php echo $is_past_date ? 'That Day' : 'Today'; ?></span>
                    </div>
                    <div class="route-stat">
                        <span class="route-stat-value"><?php echo $dashboard_data['total_farmers_route']; ?></span>
                        <span class="route-stat-label">Total Farmers</span>
                    </div>
                    <div class="route-stat">
                        <span class="route-stat-value"><?php echo $dashboard_data['remaining_farmers']; ?></span>
                        <span class="route-stat-label">Remaining</span>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Dashboard Cards -->
            <div class="card-grid">
                <div class="card">
                    <div class="card-icon"><i data-lucide="milk"></i></div>
                    <div class="card-title">
                        <?php echo $is_past_date ? "Milk Collected ({$today})" : "Today's Milk Collected"; ?></div>
                    <div class="card-value" id="todayTotal">
                        <?php echo number_format($dashboard_data['today_total'], 2); ?> L</div>
                    <div style="font-size: 12px; color: #a0a0a0;">in current route</div>
                </div>

                <div class="card">
                    <div class="card-icon"><i data-lucide="user-check"></i></div>
                    <div class="card-title">Farmers Collected <?php echo $is_past_date ? 'That Day' : 'Today'; ?></div>
                    <div class="card-value" id="todayFarmersRoute"><?php echo $dashboard_data['today_farmers_route']; ?>
                    </div>
                    <div style="font-size: 12px; color: #a0a0a0;">(this route)</div>
                </div>

                <div class="card">
                    <div class="card-icon"><i data-lucide="users"></i></div>
                    <div class="card-title">Total Farmers in Route</div>
                    <div class="card-value" id="totalFarmersRoute"><?php echo $dashboard_data['total_farmers_route']; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-icon"><i data-lucide="user-minus"></i></div>
                    <div class="card-title">Remaining Farmers</div>
                    <div class="card-value" id="remainingFarmers"><?php echo $dashboard_data['remaining_farmers']; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Farmers Tab (Excel-like view) - NOW SHOWING ONLY SELECTED ROUTE -->
        <div id="farmers" class="tab-content">
            <?php if ($selected_route_id > 0): ?>
            <div
                style="margin-bottom: 20px; padding: 15px; background: #1e1e1e; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.2); border: 1px solid #333;">
                <h3 style="color: var(--secondary); font-size: 18px; margin-bottom: 5px;">
                    Farmers in <?php echo htmlspecialchars($selected_route_name); ?> Route
                </h3>
                <p style="color: #a0a0a0; font-size: 14px;">
                    Total: <?php echo count($all_farmers); ?> farmers
                    <?php if ($is_past_date): ?>
                    &nbsp;·&nbsp;<span style="color:#f39c12; font-weight:600;">Viewing
                        <?php echo date('M j, Y', strtotime($today)); ?></span>
                    <?php endif; ?>
                </p>
            </div>

            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>Farmer ID</th>
                            <th>Name</th>
                            <th class="mobile-hide">Route</th>
                            <th class="mobile-hide">Phone</th>
                            <th><?php echo $is_past_date ? 'Collection (' . date('M j', strtotime($today)) . ')' : "Today's Collection"; ?>
                            </th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="farmersTableBody">
                        <?php foreach ($all_farmers as $farmer): 
                                $collected = floatval($farmer['today_collected']) > 0;
                                $is_correction = $farmer['is_correction'] == 1;
                                $collected_by_id = $farmer['collected_by_id'] ?? 0;
                                $collected_by_name = $farmer['collector_name'] ?? '';
                                $is_collected_by_you = $collected_by_id == $collector_id;
                            ?>
                        <tr data-farmer-id="<?php echo $farmer['id']; ?>" id="farmer-row-<?php echo $farmer['id']; ?>">
                            <td><?php echo htmlspecialchars($farmer['farmer_id']); ?></td>
                            <td><?php echo htmlspecialchars($farmer['name']); ?></td>
                            <td class="mobile-hide"><?php echo htmlspecialchars($farmer['route_name']); ?></td>
                            <td class="mobile-hide"><?php echo htmlspecialchars($farmer['phone']); ?></td>
                            <td id="collection-cell-<?php echo $farmer['id']; ?>">
                                <?php if ($collected): ?>
                                <strong
                                    style="color: #27ae60;"><?php echo number_format($farmer['today_collected'], 2); ?>
                                    L</strong>
                                <div class="collected-by <?php echo $is_collected_by_you ? 'you' : ''; ?>">
                                    <?php if ($is_correction): ?>
                                    ✓ Corrected by
                                    <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($farmer['corrected_by_name'] ?? 'Unknown'); ?>
                                    <?php else: ?>
                                    Collected by
                                    <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($collected_by_name); ?>
                                    <?php endif; ?>
                                </div>
                                <?php else: ?>
                                <em style="color: #a0a0a0;">Not collected</em>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button class="action-btn <?php echo $collected ? 'correct-btn' : 'collect-btn'; ?>"
                                    onclick="openCollectModal(<?php echo $farmer['id']; ?>, '<?php echo addslashes($farmer['name']); ?>', <?php echo $farmer['route_id']; ?>, <?php echo $collected ? 'true' : 'false'; ?>, <?php echo $is_collected_by_you ? 'true' : 'false'; ?>)">
                                    <?php echo $collected ? ($is_collected_by_you ? 'Update' : 'Correct') : 'Collect'; ?>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>

                        <?php if (empty($all_farmers)): ?>
                        <tr>
                            <td colspan="6" style="text-align: center; padding: 30px; color: #a0a0a0;">
                                No farmers found in this route.
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <div class="empty-state-icon">📍</div>
                <h3 style="color: var(--secondary); margin-bottom: 10px;">No Route Selected</h3>
                <p
                    style="color: #a0a0a0; margin-bottom: 20px; max-width: 300px; margin-left: auto; margin-right: auto;">
                    Please select a route from the Dashboard to view and manage farmers.
                </p>
                <button onclick="switchTab('dashboard')"
                    style="padding: 12px 24px; background: var(--secondary); color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 500; transition: all 0.3s;">
                    Go to Dashboard
                </button>
            </div>
            <?php endif; ?>
        </div>

        <!-- Quick Search Tab - NOW LIMITED TO SELECTED ROUTE -->
        <div id="search" class="tab-content">
            <div class="search-box">
                <input type="text" id="searchInput" class="search-input"
                    placeholder="Search farmer by name or ID in <?php echo $selected_route_id > 0 ? htmlspecialchars($selected_route_name) : 'selected route'; ?>...">
            </div>

            <div class="table-container">
                <?php if ($selected_route_id > 0): ?>
                <h3 style="padding: 15px 15px 10px; color: var(--secondary); font-size: 18px;">
                    Searching in: <?php echo htmlspecialchars($selected_route_name); ?>
                    <?php if ($is_past_date): ?>
                    &nbsp;·&nbsp;<span style="color:#f39c12;">(<?php echo date('M j, Y', strtotime($today)); ?>)</span>
                    <?php endif; ?>
                </h3>

                <table id="searchTable">
                    <thead>
                        <tr>
                            <th>Farmer ID</th>
                            <th>Name</th>
                            <th class="mobile-hide">Route</th>
                            <th class="mobile-hide">Phone</th>
                            <th><?php echo $is_past_date ? 'Collection (' . date('M j', strtotime($today)) . ')' : "Today's Collection"; ?>
                            </th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="searchTableBody">
                        <?php 
                        // Filter search farmers by selected route
                        $filtered_search_farmers = array_filter($search_farmers, function($farmer) use ($selected_route_id) {
                            return $farmer['route_id'] == $selected_route_id;
                        });
                        
                        foreach ($filtered_search_farmers as $farmer): 
                            $collected = floatval($farmer['today_collected']) > 0;
                            $is_correction = $farmer['is_correction'] == 1;
                            $collected_by_id = $farmer['collected_by_id'] ?? 0;
                            $collected_by_name = $farmer['collector_name'] ?? '';
                            $is_collected_by_you = $collected_by_id == $collector_id;
                        ?>
                        <tr class="search-row" data-farmer-id="<?php echo $farmer['id']; ?>"
                            data-name="<?php echo strtolower(htmlspecialchars($farmer['name'])); ?>"
                            data-id="<?php echo strtolower(htmlspecialchars($farmer['farmer_id'])); ?>"
                            data-route="<?php echo strtolower(htmlspecialchars($farmer['route_name'])); ?>"
                            data-phone="<?php echo strtolower(htmlspecialchars($farmer['phone'])); ?>"
                            id="search-row-<?php echo $farmer['id']; ?>">
                            <td><?php echo htmlspecialchars($farmer['farmer_id']); ?></td>
                            <td><?php echo htmlspecialchars($farmer['name']); ?></td>
                            <td class="mobile-hide"><?php echo htmlspecialchars($farmer['route_name']); ?></td>
                            <td class="mobile-hide"><?php echo htmlspecialchars($farmer['phone']); ?></td>
                            <td id="search-collection-<?php echo $farmer['id']; ?>">
                                <?php if ($collected): ?>
                                <strong
                                    style="color: #27ae60;"><?php echo number_format($farmer['today_collected'], 2); ?>
                                    L</strong>
                                <div class="collected-by <?php echo $is_collected_by_you ? 'you' : ''; ?>">
                                    <?php if ($is_correction): ?>
                                    ✓ Corrected by
                                    <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($farmer['corrected_by_name'] ?? 'Unknown'); ?>
                                    <?php else: ?>
                                    Collected by
                                    <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($collected_by_name); ?>
                                    <?php endif; ?>
                                </div>
                                <?php else: ?>
                                <em style="color: #a0a0a0;">Not collected</em>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button class="action-btn <?php echo $collected ? 'correct-btn' : 'collect-btn'; ?>"
                                    onclick="openCollectModal(<?php echo $farmer['id']; ?>, '<?php echo addslashes($farmer['name']); ?>', <?php echo $farmer['route_id']; ?>, <?php echo $collected ? 'true' : 'false'; ?>, <?php echo $is_collected_by_you ? 'true' : 'false'; ?>)">
                                    <?php echo $collected ? ($is_collected_by_you ? 'Update' : 'Correct') : 'Collect'; ?>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>

                        <?php if (empty($filtered_search_farmers)): ?>
                        <tr>
                            <td colspan="6" style="text-align: center; padding: 30px; color: #a0a0a0;">
                                No farmers found in <?php echo htmlspecialchars($selected_route_name); ?> route.
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <div class="empty-state">
                    <div class="empty-state-icon">🔍</div>
                    <h3 style="color: var(--secondary); margin-bottom: 10px;">No Route Selected</h3>
                    <p
                        style="color: #a0a0a0; margin-bottom: 20px; max-width: 300px; margin-left: auto; margin-right: auto;">
                        Please select a route from the Dashboard to search farmers.
                    </p>
                    <button onclick="switchTab('dashboard')"
                        style="padding: 12px 24px; background: var(--secondary); color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 500; transition: all 0.3s;">
                        Go to Dashboard
                    </button>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Bottom Tabs Navigation -->
    <div class="bottom-tabs">
        <a href="#dashboard" class="bottom-tab active" onclick="switchTab('dashboard'); return false;">
            <div class="tab-icon"><i data-lucide="bar-chart-3"></i></div>
            <div class="tab-label">Dashboard</div>
        </a>
        <a href="#farmers" class="bottom-tab" onclick="switchTab('farmers'); return false;">
            <div class="tab-icon"><i data-lucide="users"></i></div>
            <div class="tab-label">Farmers</div>
        </a>
        <a href="#search" class="bottom-tab" onclick="switchTab('search'); return false;">
            <div class="tab-icon"><i data-lucide="search"></i></div>
            <div class="tab-label">Search</div>
        </a>
    </div>

    <!-- Route Selection Modal -->
    <div id="routeModal" class="modal-overlay">
        <div class="modal-content route-modal-content">
            <div class="modal-header">
                <h3>Select Collection Route</h3>
                <button class="close-modal" onclick="closeRouteModal()">×</button>
            </div>
            <form method="POST" id="routeForm">
                <input type="hidden" name="route_id" id="modalRouteIdInput" value="<?php echo $selected_route_id; ?>">
                <input type="hidden" name="select_route" value="1">

                <div class="route-list">
                    <?php foreach ($routes as $route): 
                    // Get stats for this route
                    $route_farmers_sql = "SELECT COUNT(*) as total FROM farmers WHERE route_id = ?";
                    $route_farmers_stmt = $conn->prepare($route_farmers_sql);
                    $route_farmers_stmt->bind_param("i", $route['id']);
                    $route_farmers_stmt->execute();
                    $route_farmers_result = $route_farmers_stmt->get_result()->fetch_assoc();
                    $total_farmers = $route_farmers_result['total'] ?? 0;
                    
                    // Get working-date collected count for this route
                    $route_collected_sql = "SELECT COUNT(DISTINCT mc.farmer_id) as collected 
                                            FROM milk_collections mc
                                            INNER JOIN farmers f ON mc.farmer_id = f.id
                                            WHERE mc.collection_date = ? AND f.route_id = ?";
                    $route_collected_stmt = $conn->prepare($route_collected_sql);
                    $route_collected_stmt->bind_param("si", $today, $route['id']);
                    $route_collected_stmt->execute();
                    $route_collected_result = $route_collected_stmt->get_result()->fetch_assoc();
                    $collected_count = $route_collected_result['collected'] ?? 0;
                    
                    $is_active = $selected_route_id == $route['id'];
                ?>
                    <div class="route-item <?php echo $is_active ? 'active' : ''; ?>"
                        onclick="selectRoute(<?php echo $route['id']; ?>, '<?php echo addslashes($route['name']); ?>')">
                        <div class="route-name"><?php echo htmlspecialchars($route['name']); ?></div>
                        <div class="route-stats-small">
                            <div class="route-stat-small">
                                <span style="font-weight: 600;"><?php echo $collected_count; ?></span>
                                <span>Collected</span>
                            </div>
                            <div class="route-stat-small">
                                <span style="font-weight: 600;"><?php echo $total_farmers; ?></span>
                                <span>Total</span>
                            </div>
                            <div class="route-stat-small">
                                <span
                                    style="font-weight: 600;"><?php echo max(0, $total_farmers - $collected_count); ?></span>
                                <span>Remaining</span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <button type="submit" class="submit-btn" style="display: none;" id="routeSubmitBtn">Select
                    Route</button>
            </form>
        </div>
    </div>

    <!-- Collect Milk Modal - NOW WITH AJAX -->
    <div id="collectModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3>Collect Milk</h3>
                <button class="close-modal" onclick="closeCollectModal()">×</button>
            </div>
            <form id="collectForm" onsubmit="submitCollection(event)">
                <input type="hidden" name="farmer_id" id="modalFarmerId">
                <input type="hidden" name="route_id" id="modalRouteId">
                <!-- === ADMIN/COLLECTOR DATE CHANGE: send working date === -->
                <input type="hidden" name="collection_date" value="<?php echo htmlspecialchars($today); ?>">

                <div class="form-group">
                    <label>Farmer Name</label>
                    <input type="text" id="modalFarmerName" readonly>
                </div>

                <div class="form-group">
                    <label>Quantity (Liters)</label>
                    <input type="number" name="qty" step="0.01" min="0" max="5000" required
                        placeholder="Enter milk quantity in liters" value="" id="modalQty">
                </div>

                <div class="form-group">
                    <label>Collection Date</label>
                    <input type="text" value="<?php echo date('F j, Y', strtotime($today)); ?>" readonly>
                    <?php if ($is_past_date): ?>
                    <div style="margin-top:6px; font-size:12px; color:#f39c12; font-weight:600;">
                        ⚠️ Editing past record for <?php echo date('M j, Y', strtotime($today)); ?>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label>Note (Optional - for corrections)</label>
                    <textarea name="correction_note" placeholder="Add a note if this is a correction..." rows="3"
                        id="modalNote"></textarea>
                </div>

                <button type="submit" class="submit-btn" id="modalSubmitBtn">
                    <span class="spinner" id="collectSpinner"></span>
                    <span id="collectBtnText">Submit Collection</span>
                </button>
            </form>
        </div>
    </div>

    <!-- === ADMIN/COLLECTOR DATE CHANGE: pass role & date to JS === -->
    <script>
    const IS_ADMIN = <?php echo $is_admin ? 'true' : 'false'; ?>;
    const WORK_DATE = "<?php echo $today; ?>";
    const SERVER_TODAY = "<?php echo date('Y-m-d'); ?>";
    </script>

    <script>
    // API endpoint for milk collection
    const API_ENDPOINT = 'api_collect_milk.php';

    // Tab switching
    window.currentTab = 'dashboard';

    // Store current farmer data
    let currentFarmerData = {
        id: 0,
        name: '',
        routeId: 0,
        isCollected: false,
        isCollectedByYou: false
    };

    function switchTab(tabName) {
        // Hide all tab contents
        document.querySelectorAll('.tab-content').forEach(tab => {
            tab.classList.remove('active');
        });

        // Remove active class from all desktop tabs
        document.querySelectorAll('.tab').forEach(tab => {
            tab.classList.remove('active');
        });

        // Remove active class from all bottom tabs
        document.querySelectorAll('.bottom-tab').forEach(tab => {
            tab.classList.remove('active');
        });

        // Show selected tab content
        document.getElementById(tabName).classList.add('active');
        window.currentTab = tabName;

        // Activate selected desktop tab
        document.querySelectorAll('.tab').forEach(tab => {
            if (tab.textContent.toLowerCase().includes(tabName.toLowerCase())) {
                tab.classList.add('active');
            }
        });

        // Activate selected bottom tab
        document.querySelectorAll('.bottom-tab').forEach(tab => {
            if (tab.getAttribute('href') === '#' + tabName) {
                tab.classList.add('active');
            }
        });

        // Scroll to top when switching tabs
        window.scrollTo(0, 0);

        // Focus on search input if search tab
        if (tabName === 'search') {
            setTimeout(() => {
                document.getElementById('searchInput')?.focus();
            }, 300);
        }
    }

    // Route Modal functions
    function openRouteModal() {
        document.getElementById('routeModal').style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }

    function closeRouteModal() {
        document.getElementById('routeModal').style.display = 'none';
        document.body.style.overflow = 'auto';
    }

    function selectRoute(routeId, routeName) {
        // Update the hidden input
        document.getElementById('modalRouteIdInput').value = routeId;

        // Highlight selected route
        document.querySelectorAll('.route-item').forEach(item => {
            item.classList.remove('active');
        });

        // Find and activate the selected route item
        document.querySelectorAll('.route-item').forEach(item => {
            if (item.querySelector('.route-name').textContent === routeName) {
                item.classList.add('active');
            }
        });

        // Auto-submit the form after a brief delay
        setTimeout(() => {
            document.getElementById('routeForm').submit();
        }, 300);
    }

    // Collect Milk Modal functions
    function openCollectModal(farmerId, farmerName, routeId, isCollected = false, isCollectedByYou = false) {
        // Store farmer data
        currentFarmerData = {
            id: farmerId,
            name: farmerName,
            routeId: routeId,
            isCollected: isCollected,
            isCollectedByYou: isCollectedByYou
        };

        document.getElementById('modalFarmerId').value = farmerId;
        document.getElementById('modalFarmerName').value = farmerName;
        document.getElementById('modalRouteId').value = routeId;
        document.getElementById('collectModal').style.display = 'flex';

        // Reset form
        document.getElementById('modalQty').value = '';
        document.getElementById('modalNote').value = '';

        // Update button text based on context
        const submitBtn = document.getElementById('modalSubmitBtn');
        const btnText = document.getElementById('collectBtnText');
        const spinner = document.getElementById('collectSpinner');

        // Ensure button is enabled
        submitBtn.disabled = false;
        spinner.style.display = 'none';

        if (isCollected) {
            if (isCollectedByYou) {
                btnText.textContent = 'Update Collection';
            } else {
                btnText.textContent = 'Correct Collection';
            }
        } else {
            btnText.textContent = 'Submit Collection';
        }

        // Prevent body scroll when modal is open
        document.body.style.overflow = 'hidden';

        // Focus on quantity field
        setTimeout(() => {
            document.getElementById('modalQty').focus();
        }, 100);
    }

    function closeCollectModal() {
        document.getElementById('collectModal').style.display = 'none';
        document.body.style.overflow = 'auto';

        // Reset form
        document.getElementById('modalQty').value = '';
        document.getElementById('modalNote').value = '';

        // Ensure button is reset
        const submitBtn = document.getElementById('modalSubmitBtn');
        const spinner = document.getElementById('collectSpinner');
        submitBtn.disabled = false;
        spinner.style.display = 'none';
    }

    // Close modals when clicking outside
    document.getElementById('routeModal')?.addEventListener('click', function(e) {
        if (e.target === this) {
            closeRouteModal();
        }
    });

    document.getElementById('collectModal')?.addEventListener('click', function(e) {
        if (e.target === this) {
            closeCollectModal();
        }
    });

    // Close modals with Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (document.getElementById('routeModal').style.display === 'flex') {
                closeRouteModal();
            } else if (document.getElementById('collectModal').style.display === 'flex') {
                closeCollectModal();
            }
        }
    });

    // Search functionality
    document.getElementById('searchInput')?.addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase().trim();
        const rows = document.querySelectorAll('#searchTable .search-row');

        rows.forEach(row => {
            const farmerName = row.getAttribute('data-name');
            const farmerId = row.getAttribute('data-id');
            const farmerRoute = row.getAttribute('data-route');
            const farmerPhone = row.getAttribute('data-phone');

            if (farmerName.includes(searchTerm) ||
                farmerId.includes(searchTerm) ||
                farmerRoute.includes(searchTerm) ||
                farmerPhone.includes(searchTerm)) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    });

    // Show API message
    function showAPIMessage(message, type = 'success') {
        // Remove existing message
        const existingMsg = document.querySelector('.api-message');
        if (existingMsg) {
            existingMsg.remove();
        }

        // Create new message
        const msgDiv = document.createElement('div');
        msgDiv.className = `api-message ${type}`;
        msgDiv.textContent = message;
        document.body.appendChild(msgDiv);

        // Auto remove after 5 seconds
        setTimeout(() => {
            msgDiv.style.animation = 'slideOutRight 0.3s ease-out forwards';
            setTimeout(() => {
                if (msgDiv.parentNode) {
                    msgDiv.parentNode.removeChild(msgDiv);
                }
            }, 300);
        }, 5000);
    }

    // Update farmer row after collection
    function updateFarmerRow(farmerId, data) {
        const {
            quantity,
            is_correction,
            collected_by_name,
            corrected_by_name,
            is_collected_by_you,
            farmer_name,
            route_id
        } = data;

        // Format quantity
        const formattedQty = parseFloat(quantity).toFixed(2);

        // Update farmers table
        const farmerCell = document.getElementById(`collection-cell-${farmerId}`);
        const searchCell = document.getElementById(`search-collection-${farmerId}`);

        const collectionHTML = `
        <strong style="color: #27ae60;">${formattedQty} L</strong>
        <div class="collected-by ${is_collected_by_you ? 'you' : ''}">
            ${is_correction ? 
                `✓ Corrected by ${is_collected_by_you ? 'You' : corrected_by_name}` : 
                `Collected by ${is_collected_by_you ? 'You' : collected_by_name}`
            }
        </div>
    `;

        if (farmerCell) {
            farmerCell.innerHTML = collectionHTML;
        }

        if (searchCell) {
            searchCell.innerHTML = collectionHTML;
        }

        // Update action button text and onclick
        const farmerRow = document.getElementById(`farmer-row-${farmerId}`);
        const searchRow = document.getElementById(`search-row-${farmerId}`);

        // Update main farmers table button
        if (farmerRow) {
            const button = farmerRow.querySelector('button');
            if (button) {
                button.className = 'action-btn correct-btn';
                button.textContent = is_collected_by_you ? 'Update' : 'Correct';

                // Create a new onclick handler with updated data
                button.onclick = () => {
                    openCollectModal(
                        farmerId,
                        farmer_name || currentFarmerData.name,
                        route_id || currentFarmerData.routeId,
                        true,
                        is_collected_by_you
                    );
                };
            }
        }

        // Update search table button
        if (searchRow) {
            const button = searchRow.querySelector('button');
            if (button) {
                button.className = 'action-btn correct-btn';
                button.textContent = is_collected_by_you ? 'Update' : 'Correct';

                // Create a new onclick handler with updated data
                button.onclick = () => {
                    openCollectModal(
                        farmerId,
                        farmer_name || currentFarmerData.name,
                        route_id || currentFarmerData.routeId,
                        true,
                        is_collected_by_you
                    );
                };
            }
        }
    }

    // Update dashboard stats
    function updateDashboardStats(data) {
        const {
            today_total,
            today_farmers_route,
            total_farmers_route,
            remaining_farmers
        } = data;

        if (today_total !== undefined) {
            document.getElementById('todayTotal').textContent = `${parseFloat(today_total).toFixed(2)} L`;
        }

        if (today_farmers_route !== undefined) {
            document.getElementById('todayFarmersRoute').textContent = today_farmers_route;
        }

        if (remaining_farmers !== undefined) {
            document.getElementById('remainingFarmers').textContent = remaining_farmers;
        }
    }

    // Reset collection form
    function resetCollectionForm() {
        document.getElementById('modalQty').value = '';
        document.getElementById('modalNote').value = '';

        const submitBtn = document.getElementById('modalSubmitBtn');
        const spinner = document.getElementById('collectSpinner');
        const btnText = document.getElementById('collectBtnText');

        submitBtn.disabled = false;
        spinner.style.display = 'none';
        btnText.textContent = 'Submit Collection';
    }

    // Submit collection via AJAX
    async function submitCollection(event) {
        event.preventDefault();

        const form = document.getElementById('collectForm');
        const farmerId = currentFarmerData.id;
        const formData = new FormData(form);

        // === ADMIN/COLLECTOR DATE CHANGE: extra client-side safety ===
        // Collectors should never send a date other than today.
        if (!IS_ADMIN) {
            formData.set('collection_date', SERVER_TODAY);
        }

        // Show loading spinner
        const submitBtn = document.getElementById('modalSubmitBtn');
        const spinner = document.getElementById('collectSpinner');
        const btnText = document.getElementById('collectBtnText');

        spinner.style.display = 'inline-block';
        btnText.textContent = 'Processing...';
        submitBtn.disabled = true;

        try {
            const response = await fetch(API_ENDPOINT, {
                method: 'POST',
                body: formData
            });

            const result = await response.json();

            if (result.success) {
                // Show success message
                showAPIMessage(result.message, result.message_type || 'success');

                // Update farmer row
                updateFarmerRow(farmerId, result.data || {});

                // Update dashboard stats
                if (result.stats) {
                    updateDashboardStats(result.stats);
                }

                // Reset form and update button
                resetCollectionForm();

                // Update current farmer data
                if (result.data) {
                    currentFarmerData.isCollected = true;
                    currentFarmerData.isCollectedByYou = result.data.is_collected_by_you || false;
                }

                // Close modal after a short delay
                setTimeout(() => {
                    closeCollectModal();
                }, 1000);

            } else {
                // Show error message
                showAPIMessage(result.message || 'Error collecting milk', 'error');

                // Reset button state
                submitBtn.disabled = false;
                spinner.style.display = 'none';

                // Update button text based on current farmer data
                if (currentFarmerData.isCollected) {
                    btnText.textContent = currentFarmerData.isCollectedByYou ? 'Update Collection' :
                        'Correct Collection';
                } else {
                    btnText.textContent = 'Submit Collection';
                }
            }
        } catch (error) {
            console.error('Error:', error);
            showAPIMessage('Network error. Please try again.', 'error');

            // Reset button state
            submitBtn.disabled = false;
            spinner.style.display = 'none';

            // Update button text based on current farmer data
            if (currentFarmerData.isCollected) {
                btnText.textContent = currentFarmerData.isCollectedByYou ? 'Update Collection' :
                    'Correct Collection';
            } else {
                btnText.textContent = 'Submit Collection';
            }
        }
    }

    // Auto-hide success messages after 5 seconds
    function setupAutoHideMessages() {
        const messages = document.querySelectorAll('.alert.auto-hide');
        messages.forEach(message => {
            setTimeout(() => {
                message.style.opacity = '0';
                setTimeout(() => {
                    if (message.parentNode) {
                        message.parentNode.removeChild(message);
                    }
                }, 500);
            }, 5000);
        });
    }

    // Initialize when DOM loads
    document.addEventListener('DOMContentLoaded', function() {
        // Set up bottom tab click handlers
        document.querySelectorAll('.bottom-tab').forEach(tab => {
            tab.addEventListener('click', function(e) {
                e.preventDefault();
                const tabName = this.getAttribute('href').substring(1);
                switchTab(tabName);
            });
        });

        // Check URL hash for tab
        const hash = window.location.hash.substring(1);
        if (hash && ['dashboard', 'farmers', 'search'].includes(hash)) {
            switchTab(hash);
        }

        // Update URL hash when switching tabs
        const originalSwitchTab = window.switchTab;
        window.switchTab = function(tabName) {
            originalSwitchTab(tabName);
            window.location.hash = tabName;
        };

        // Handle back/forward buttons
        window.addEventListener('hashchange', function() {
            const hash = window.location.hash.substring(1);
            if (hash && ['dashboard', 'farmers', 'search'].includes(hash)) {
                switchTab(hash);
            }
        });

        // Hide/show columns based on screen size
        function updateColumnVisibility() {
            const isMobile = window.innerWidth <= 767;
            const columns = document.querySelectorAll('.mobile-hide');

            columns.forEach(col => {
                col.style.display = isMobile ? 'none' : 'table-cell';
            });
        }

        // Initial update
        updateColumnVisibility();

        // Update on resize
        window.addEventListener('resize', updateColumnVisibility);

        // Setup auto-hide for messages
        setupAutoHideMessages();

        // Reset collection form when modal opens
        document.getElementById('collectModal')?.addEventListener('click', function(e) {
            if (e.target === this) {
                resetCollectionForm();
            }
        });
    });

    // Prevent zoom on double-tap on mobile
    let lastTouchEnd = 0;
    document.addEventListener('touchend', function(event) {
        const now = (new Date()).getTime();
        if (now - lastTouchEnd <= 300) {
            event.preventDefault();
        }
        lastTouchEnd = now;
    }, false);

    // Better touch handling for buttons
    document.querySelectorAll('button').forEach(button => {
        button.addEventListener('touchstart', function() {
            this.style.transform = 'scale(0.98)';
        });

        button.addEventListener('touchend', function() {
            this.style.transform = 'scale(1)';
        });
    });
    </script>

    <div id="holiday-overlay" style="
  position:fixed; inset:0; background:rgba(0,0,0,0.55);
  display:flex; align-items:center; justify-content:center;
  z-index:9999; transition:opacity 0.6s;">
        <div style="
    background:#fff; border-radius:16px;
    padding:32px 40px; text-align:center; max-width:340px;
    animation: popIn 0.4s cubic-bezier(.17,.89,.32,1.28);">
            <div style="display:flex;width:56px;height:8px;border-radius:4px;overflow:hidden;margin:0 auto 16px;">
                <div style="flex:1;background:#006600;"></div>
                <div style="flex:1;background:#bb0000;"></div>
                <div style="flex:1;background:#000;"></div>
                <div style="flex:1;background:#fff;border:1px solid #ccc;"></div>
            </div>
            <h2 id="holiday-msg" style="font-size:22px;margin:0 0 8px;color:#111;"></h2>
            <p style="font-size:14px;color:#555;margin:0;line-height:1.6;">
                Enjoy the holiday! 🇰🇪
            </p>
        </div>
    </div>

    <canvas id="holiday-canvas" style="position:fixed;inset:0;pointer-events:none;z-index:9998;"></canvas>

    <style>
    @keyframes popIn {
        from {
            transform: scale(0.6);
            opacity: 0;
        }

        to {
            transform: scale(1);
            opacity: 1;
        }
    }
    </style>

    <script>
    const HOLIDAYS = {
        "01-01": "Happy New Year! 🎉",
        "05-01": "Happy Labour Day! 🇰🇪",
        "06-01": "Happy Madaraka Day! 🇰🇪",
        "10-10": "Happy Huduma Day! 🇰🇪",
        "10-20": "Happy Mashujaa Day! 🇰🇪",
        "12-12": "Happy Jamhuri Day! 🇰🇪",
        "12-25": "Merry Christmas! 🎄",
        "05-30": "Happy Boxing Day! 🎁",
    };

    const today = new Date();
    const key = String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');

    if (HOLIDAYS[key]) {
        document.getElementById('holiday-msg').textContent = HOLIDAYS[key];
        startConfetti();

        // auto-hide after 3 seconds
        setTimeout(() => {
            const overlay = document.getElementById('holiday-overlay');
            overlay.style.opacity = '0';
            setTimeout(() => overlay.style.display = 'none', 600);
        }, 3000);

    } else {
        document.getElementById('holiday-overlay').style.display = 'none';
    }

    function startConfetti() {
        const canvas = document.getElementById('holiday-canvas');
        const ctx = canvas.getContext('2d');
        canvas.width = window.innerWidth;
        canvas.height = window.innerHeight;
        window.addEventListener('resize', () => {
            canvas.width = window.innerWidth;
            canvas.height = window.innerHeight;
        });

        const COLORS = ['#006600', '#bb0000', '#000000', '#ffcc00', '#ff6600', '#ffffff'];
        let particles = [];

        function makeP(x, y) {
            const a = Math.random() * Math.PI * 2;
            const s = 4 + Math.random() * 8;
            return {
                x,
                y,
                vx: Math.cos(a) * s,
                vy: Math.sin(a) * s,
                gravity: 0.15,
                color: COLORS[Math.floor(Math.random() * COLORS.length)],
                w: 5 + Math.random() * 7,
                h: 3 + Math.random() * 4,
                rot: Math.random() * Math.PI * 2,
                rs: (Math.random() - 0.5) * 0.2,
                alpha: 1,
                decay: 0.018 + Math.random() * 0.01
            };
        }

        function fireworkBurst() {
            // random spot — upper 2/3 of screen like real fireworks in the sky
            const x = Math.random() * canvas.width;
            const y = Math.random() * (canvas.height * 0.65);
            for (let i = 0; i < 60; i++) particles.push(makeP(x, y));
        }

        // fire multiple bursts at random intervals
        fireworkBurst();
        setTimeout(fireworkBurst, 400);
        setTimeout(fireworkBurst, 750);
        setTimeout(fireworkBurst, 1100);
        setTimeout(fireworkBurst, 1500);
        setTimeout(fireworkBurst, 1850);

        (function tick() {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            particles.forEach(p => {
                p.x += p.vx;
                p.y += p.vy;
                p.vy += p.gravity;
                p.vx *= 0.97;
                p.rot += p.rs;
                p.alpha -= p.decay;
                ctx.save();
                ctx.globalAlpha = Math.max(0, p.alpha);
                ctx.fillStyle = p.color;
                ctx.translate(p.x, p.y);
                ctx.rotate(p.rot);
                ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h);
                ctx.restore();
            });
            particles = particles.filter(p => p.alpha > 0);
            if (particles.length) requestAnimationFrame(tick);
            else ctx.clearRect(0, 0, canvas.width, canvas.height);
        })();
    }
    document.addEventListener('DOMContentLoaded', () => {
        lucide.createIcons();
    });

    document.getElementById('workDateInput')?.addEventListener('change', function() {
        if (this.value) {
            this.form.submit();
        }
    });
    </script>

</body>

</html>