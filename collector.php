<?php
$is_secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $is_secure,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();
session_set_cookie_params([
    'lifetime' => 0,             // Session cookie expires when the browser closes
    'path' => '/',               // Available across the entire domain
    'domain' => '',              // Current domain
    'secure' => $is_secure,      // True if using HTTPS (stops cookies from being sent over plain HTTP)
    'httponly' => true,          // BLOCKS JavaScript from reading the cookie (XSS protection)
    'samesite' => 'Lax'          // Protects against Cross-Site Request Forgery (CSRF)
]);
// Start session at the very beginning
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Production settings - errors disabled
error_reporting(0);
ini_set('display_errors', 0);

// Database connection
require_once __DIR__ . '/includes/db.php';


// Check if user is logged in using the session variables from login.php
if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Check if user has the correct role
if ($_SESSION['role'] !== 'collector') {
    // Redirect based on role - CHANGED FROM admin.php TO index.php
    if ($_SESSION['role'] === 'admin') {
        header("Location: index.php");  // CHANGED FROM admin.php
    } else {
        // If role is unknown, log out
        session_destroy();
        header("Location: login.php");
    }
    exit();
}

$user_id = $_SESSION['user_id'];
$collector_id = $user_id; // In your system, collector ID is the same as user ID

// REMOVED: Function to generate farmer ID - collectors cannot add farmers

// REMOVED: Handle add farmer form - collectors cannot add farmers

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

// Check if collector exists
if ($collector_result->num_rows === 0) {
    // Collector not found in database - clear session and redirect
    session_destroy();
    header("Location: login.php");
    exit();
}

$collector = $collector_result->fetch_assoc();

// Get today's date
$today = date('Y-m-d');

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
    
    // Count farmers collected TODAY in THIS ROUTE only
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
    
    // Get total farmers collected today (all routes) for the first card
    $all_today_sql = "SELECT COUNT(DISTINCT farmer_id) as farmers, 
                      COALESCE(SUM(qty), 0) as total 
                      FROM milk_collections 
                      WHERE collector_id = ? AND collection_date = ?";
    $all_today_stmt = $conn->prepare($all_today_sql);
    $all_today_stmt->bind_param("is", $collector_id, $today);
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
    // If no route selected, get overall today's collection
    $today_sql = "SELECT COUNT(DISTINCT farmer_id) as farmers, 
                  COALESCE(SUM(qty), 0) as total 
                  FROM milk_collections 
                  WHERE collector_id = ? AND collection_date = ?";
    $today_stmt = $conn->prepare($today_sql);
    $today_stmt->bind_param("is", $collector_id, $today);
    $today_stmt->execute();
    $today_result = $today_stmt->get_result()->fetch_assoc();
    $dashboard_data['today_total'] = $today_result['total'] ?? 0;
    $dashboard_data['today_farmers'] = $today_result['farmers'] ?? 0;
    $dashboard_data['today_farmers_route'] = 0;
    $dashboard_data['total_farmers_route'] = 0;
    $dashboard_data['remaining_farmers'] = 0;
}

// Get farmers for the selected route (for the "Farmers" tab) with today's collection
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

// Get all farmers for search (for the "Search" tab) with today's collection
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
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        :root {
            --primary: #2c3e50;
            --secondary: #3498db;
            --success: #27ae60;
            --warning: #f39c12;
            --danger: #e74c3c;
            --light: #ecf0f1;
            --dark: #121212;
            --tab-height: 60px;
            --bottom-tabs-height: 70px;
        }
        
        body {
            background-color: #121212;
            color: #e0e0e0;
            padding-bottom: var(--bottom-tabs-height);
            -webkit-tap-highlight-color: transparent;
        }
        
        .container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 15px;
        }
        
        /* Header Styles */
        .header {
            background: linear-gradient(135deg, var(--primary), #1a1a2e);
            color: white;
            padding: 15px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
        }
        
        .header-content {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }
        
        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .header h1 {
            font-size: 20px;
            font-weight: 600;
            line-height: 1.3;
        }
        
        .user-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        
        .user-avatar {
            width: 40px;
            height: 40px;
            background-color: rgba(52, 152, 219, 0.8);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            font-weight: bold;
            flex-shrink: 0;
        }
        
        .logout-btn {
            background-color: #e74c3c;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            font-size: 14px;
            transition: all 0.3s;
            white-space: nowrap;
            box-shadow: 0 2px 8px rgba(231, 76, 60, 0.3);
            border: 2px solid rgba(255,255,255,0.1);
        }
        
        .logout-btn:hover {
            background-color: #c0392b;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(231, 76, 60, 0.4);
        }
        
        .user-details {
            font-size: 13px;
            opacity: 0.9;
        }
        
        /* Route Selector Button */
        .route-selector-btn {
            background: #1e1e1e;
            color: var(--secondary);
            border: 2px solid #3498db;
            padding: 12px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            font-size: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin: 15px auto;
            width: 100%;
            max-width: 400px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.3);
            transition: all 0.3s;
        }
        
        .route-selector-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(52, 152, 219, 0.3);
            background: #252525;
        }
        
        .route-selector-btn .route-icon {
            font-size: 20px;
        }
        
        .current-route-info {
            text-align: center;
            margin-bottom: 20px;
            padding: 10px;
            background: #1e1e1e;
            border-radius: 8px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.2);
            border: 1px solid #333;
        }
        
        .current-route-info h3 {
            color: var(--secondary);
            margin-bottom: 5px;
            font-size: 18px;
        }
        
        .route-stats {
            display: flex;
            justify-content: center;
            gap: 20px;
            margin-top: 10px;
            font-size: 14px;
            color: #b0b0b0;
        }
        
        .route-stat {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        
        .route-stat-value {
            font-weight: 600;
            color: var(--secondary);
            font-size: 16px;
        }
        
        .route-stat-label {
            font-size: 12px;
            color: #888;
        }
        
        /* Bottom Tabs Navigation */
        .bottom-tabs {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: #1e1e1e;
            display: flex;
            border-top: 1px solid #333;
            z-index: 1000;
            height: var(--bottom-tabs-height);
            box-shadow: 0 -2px 10px rgba(0,0,0,0.3);
        }
        
        .bottom-tab {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 10px 5px;
            cursor: pointer;
            text-decoration: none;
            color: #b0b0b0;
            transition: all 0.3s;
            min-width: 0;
            position: relative;
        }
        
        .bottom-tab.active {
            color: var(--secondary);
            background-color: #252525;
        }
        
        .bottom-tab.active::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background-color: var(--secondary);
        }
        
        .tab-icon {
            font-size: 20px;
            margin-bottom: 4px;
        }
        
        .tab-label {
            font-size: 12px;
            font-weight: 500;
            text-align: center;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            width: 100%;
        }
        
        /* Top Tabs (Hidden on mobile) */
        .tabs {
            display: none;
        }
        
        /* Card Grid */
        .card-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }
        
        .card {
            background: #1e1e1e;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
            transition: transform 0.3s, box-shadow 0.3s;
            border-top: 4px solid var(--secondary);
            min-height: 120px;
            border: 1px solid #333;
        }
        
        .card:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.3);
            background: #252525;
        }
        
        .card-title {
            font-size: 12px;
            color: #a0a0a0;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 8px;
            font-weight: 600;
        }
        
        .card-value {
            font-size: 24px;
            font-weight: 700;
            color: #e0e0e0;
            margin-bottom: 5px;
            line-height: 1.2;
        }
        
        .card-icon {
            font-size: 30px;
            color: var(--secondary);
            margin-bottom: 10px;
        }
        
        /* Farmers Table */
        .table-container {
            background: #1e1e1e;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 2px 10px rgba(0,0,0,0.2);
            margin-bottom: 25px;
            overflow-x: auto;
            border: 1px solid #333;
        }
        
        .table-container::-webkit-scrollbar {
            height: 4px;
        }
        
        .table-container::-webkit-scrollbar-track {
            background: #333;
        }
        
        .table-container::-webkit-scrollbar-thumb {
            background: #555;
            border-radius: 2px;
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 400px;
        }
        
        thead {
            background-color: #2c3e50;
            color: white;
        }
        
        th {
            padding: 12px 15px;
            text-align: left;
            font-weight: 600;
            font-size: 14px;
            white-space: nowrap;
            border-bottom: 2px solid #444;
        }
        
        tbody tr {
            border-bottom: 1px solid #333;
            transition: background-color 0.2s;
        }
        
        tbody tr:hover {
            background-color: #252525;
        }
        
        td {
            padding: 12px 15px;
            color: #e0e0e0;
            font-size: 14px;
        }
        
        .status-badge {
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            display: inline-block;
        }
        
        .collected {
            background-color: #2d4a2d;
            color: #90ee90;
        }
        
        .pending {
            background-color: #4a3d1a;
            color: #ffd700;
        }
        
        .action-btn {
            padding: 8px 15px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 500;
            font-size: 13px;
            transition: all 0.3s;
            white-space: nowrap;
            margin: 2px;
        }
        
        .collect-btn {
            background-color: var(--success);
            color: white;
        }
        
        .collect-btn:hover {
            background-color: #219653;
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(39, 174, 96, 0.3);
        }
        
        .collect-btn:disabled {
            background-color: #555;
            cursor: not-allowed;
        }
        
        .correct-btn {
            background-color: var(--warning);
            color: white;
        }
        
        .correct-btn:hover {
            background-color: #e67e22;
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(243, 156, 18, 0.3);
        }
        
        .add-btn {
            background-color: var(--secondary);
            color: white;
        }
        
        .add-btn:hover {
            background-color: #2980b9;
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(52, 152, 219, 0.3);
        }
        
        /* Search Box */
        .search-box {
            margin-bottom: 20px;
        }
        
        .search-input {
            width: 100%;
            padding: 12px 15px;
            background-color: #2d2d2d;
            border: 2px solid #444;
            border-radius: 8px;
            font-size: 16px;
            transition: border-color 0.3s;
            color: #e0e0e0;
        }
        
        .search-input:focus {
            outline: none;
            border-color: var(--secondary);
        }
        
        /* Modal Styles */
        .modal-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.8);
            z-index: 1100;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        
        .modal-content {
            background-color: #1e1e1e;
            border-radius: 12px;
            width: 100%;
            max-width: 500px;
            max-height: 90vh;
            overflow-y: auto;
            padding: 20px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            animation: modalSlideIn 0.3s ease-out;
            border: 1px solid #444;
        }
        
        @keyframes modalSlideIn {
            from {
                opacity: 0;
                transform: translateY(-50px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            position: sticky;
            top: 0;
            background: #1e1e1e;
            padding: 10px 0;
            z-index: 1;
        }
        
        .modal-header h3 {
            color: var(--secondary);
            font-size: 20px;
        }
        
        .close-modal {
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: #a0a0a0;
            line-height: 1;
            padding: 0;
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        .close-modal:hover {
            color: var(--secondary);
        }
        
        /* Route Selection Modal Specific */
        .route-modal-content {
            max-width: 600px;
        }
        
        .route-list {
            display: grid;
            gap: 10px;
            margin-top: 15px;
        }
        
        .route-item {
            background: #2d2d2d;
            border: 2px solid #444;
            border-radius: 8px;
            padding: 15px;
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .route-item:hover {
            background: #3d3d3d;
            border-color: var(--secondary);
        }
        
        .route-item.active {
            background: var(--secondary);
            color: white;
            border-color: var(--secondary);
        }
        
        .route-item.active .route-stats-small {
            color: rgba(255,255,255,0.9);
        }
        
        .route-name {
            font-weight: 600;
            font-size: 16px;
        }
        
        .route-stats-small {
            font-size: 12px;
            color: #b0b0b0;
            display: flex;
            gap: 10px;
        }
        
        .route-stat-small {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        
        .form-group {
            margin-bottom: 15px;
        }
        
        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-weight: 500;
            color: #b0b0b0;
            font-size: 14px;
        }
        
        .form-group input, .form-group textarea, .form-group select {
            width: 100%;
            padding: 10px 12px;
            background-color: #2d2d2d;
            border: 2px solid #444;
            border-radius: 8px;
            font-size: 16px;
            color: #e0e0e0;
        }
        
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus {
            outline: none;
            border-color: var(--secondary);
        }
        
        .form-group input[readonly] {
            background-color: #333;
            color: #999;
            cursor: not-allowed;
        }
        
        .submit-btn {
            background-color: var(--secondary);
            color: white;
            border: none;
            padding: 12px;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            width: 100%;
            transition: all 0.3s;
            margin-top: 10px;
        }
        
        .submit-btn:hover {
            background-color: #2980b9;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(52, 152, 219, 0.3);
        }
        
        /* Message Alert */
        .alert {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-weight: 500;
            font-size: 14px;
            opacity: 1;
            transition: opacity 0.5s ease-out;
        }
        
        .alert.auto-hide {
            animation: fadeOut 0.5s ease-out 5s forwards;
        }
        
        @keyframes fadeOut {
            from { opacity: 1; }
            to { opacity: 0; display: none; }
        }
        
        .alert-success {
            background-color: #2d4a2d;
            color: #90ee90;
            border: 1px solid #3a5a3a;
        }
        
        .alert-error {
            background-color: #4a2d2d;
            color: #ff6b6b;
            border: 1px solid #5a3a3a;
        }
        
        .alert-warning {
            background-color: #4a3d1a;
            color: #ffd700;
            border: 1px solid #5a4d2a;
        }
        
        /* Tab Content */
        .tab-content {
            display: none;
            animation: fadeIn 0.3s ease-out;
        }
        
        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        
        .tab-content.active {
            display: block;
        }
        
        /* Collected By Info */
        .collected-by {
            font-size: 12px;
            color: #b0b0b0;
            margin-top: 5px;
            padding: 3px 8px;
            background: #2d2d2d;
            border-radius: 4px;
            display: inline-block;
        }
        
        .collected-by.you {
            background: #1a365d;
            color: #63b3ed;
        }
        
        /* Add Farmer Button - REMOVED */
        
        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #a0a0a0;
        }
        
        .empty-state-icon {
            font-size: 48px;
            margin-bottom: 15px;
            opacity: 0.5;
        }
        
        /* Animation */
        @keyframes slideIn {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }
        
        @keyframes slideOut {
            from { transform: translateX(0); opacity: 1; }
            to { transform: translateX(100%); opacity: 0; }
        }
        
        /* Responsive - Mobile optimizations */
        @media (max-width: 767px) {
            .header-top {
                flex-direction: column;
                gap: 15px;
                align-items: flex-start;
            }
            
            .user-info {
                width: 100%;
                justify-content: space-between;
            }
            
            .logout-btn {
                padding: 10px 25px;
                font-size: 15px;
                font-weight: 600;
            }
            
            .table-container {
                margin-left: -15px;
                margin-right: -15px;
                border-radius: 0;
            }
            
            .table-container h3 {
                padding-left: 15px !important;
            }
            
            .modal-content {
                padding: 15px;
            }
            
            .modal-header h3 {
                font-size: 18px;
            }
            
            .action-btn {
                padding: 6px 12px;
                font-size: 12px;
            }
            
            th, td {
                padding: 10px 12px;
            }
            
            .user-details div {
                font-size: 12px;
            }
            
            /* Hide phone and route columns on mobile */
            th:nth-child(3), td:nth-child(3), 
            th:nth-child(4), td:nth-child(4) {
                display: none !important;
            }
            
            /* Adjust table width for mobile */
            table {
                min-width: 350px;
            }
            
            th, td {
                font-size: 13px;
            }
            
            .card-value {
                font-size: 20px;
            }
            
            /* REMOVED: Add farmer button mobile styles */
            
        }
        
        @media (min-width: 768px) {
            .container {
                padding: 20px;
            }
            
            .header {
                padding: 20px;
            }
            
            .header h1 {
                font-size: 24px;
            }
            
            .card-grid {
                grid-template-columns: repeat(4, 1fr);
                gap: 20px;
            }
            
            .card {
                min-height: 140px;
            }
            
            .card-value {
                font-size: 28px;
            }
            
            .bottom-tabs {
                display: none;
            }
            
            .tabs {
                display: flex;
                background-color: #1e1e1e;
                border-radius: 10px;
                overflow: hidden;
                margin-bottom: 30px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.2);
                border: 1px solid #333;
            }
            
            .tab {
                flex: 1;
                padding: 18px 30px;
                cursor: pointer;
                font-weight: 500;
                font-size: 16px;
                transition: all 0.3s;
                border-bottom: 3px solid transparent;
                text-align: center;
                color: #b0b0b0;
            }
            
            .tab.active {
                background-color: #252525;
                color: var(--secondary);
                border-bottom: 3px solid var(--secondary);
            }
            
            .tab:hover:not(.active) {
                background-color: #252525;
                color: var(--secondary);
            }
            
            body {
                padding-bottom: 0;
            }
            
            .route-selector-btn {
                margin: 20px auto;
                font-size: 18px;
                padding: 15px 25px;
            }
            
            .route-item {
                padding: 20px;
            }
            
            .route-name {
                font-size: 18px;
            }
            
            /* Show all columns on desktop */
            th:nth-child(3), td:nth-child(3), 
            th:nth-child(4), td:nth-child(4) {
                display: table-cell !important;
            }
        }
        
        @media (min-width: 1024px) {
            .container {
                padding: 30px;
            }
            
            .header {
                padding: 25px 30px;
            }
            
            .header h1 {
                font-size: 28px;
            }
            
            .card-grid {
                gap: 25px;
            }
            
            .card {
                padding: 25px;
            }
            
            .card-value {
                font-size: 32px;
            }
        }
        
        /* Added for AJAX functionality */
        .spinner {
            display: none;
            width: 20px;
            height: 20px;
            border: 3px solid rgba(255,255,255,.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 1s ease-in-out infinite;
            margin-right: 8px;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        /* Success/Error message styles for API responses */
        .api-message {
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 15px 20px;
            border-radius: 8px;
            color: white;
            font-weight: 500;
            z-index: 2000;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
            animation: slideInRight 0.3s ease-out;
            max-width: 400px;
            border: 1px solid rgba(255,255,255,0.1);
        }
        
        .api-message.success {
            background-color: var(--success);
        }
        
        .api-message.error {
            background-color: var(--danger);
        }
        
        .api-message.warning {
            background-color: var(--warning);
        }
        
        @keyframes slideInRight {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }
        
        @keyframes slideOutRight {
            from { transform: translateX(0); opacity: 1; }
            to { transform: translateX(100%); opacity: 0; }
        }
    </style>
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
                            <div style="font-weight: 600; font-size: 14px;"><?php echo htmlspecialchars($collector['name']); ?></div>
                            <div>Collector ID: COL<?php echo str_pad($collector_id, 4, '0', STR_PAD_LEFT); ?></div>
                        </div>
                        <button class="logout-btn" onclick="location.href='logout.php'">
                            <span style="margin-right: 5px;">🚪</span> Logout
                        </button>
                    </div>
                </div>
                <div style="font-size: 14px; opacity: 0.9; text-align: center;">
                    <?php echo date('F j, Y'); ?>
                </div>
            </div>
        </div>
        
        <!-- Desktop Navigation Tabs -->
        <div class="tabs">
            <div class="tab active" onclick="switchTab('dashboard')">Dashboard</div>
            <div class="tab" onclick="switchTab('farmers')">Farmers Collection</div>
            <div class="tab" onclick="switchTab('search')">Quick Search</div>
        </div>
        
        <!-- Messages -->
        <?php if (isset($_SESSION['message'])): 
            $message_time = $_SESSION['message_time'] ?? 0;
            $is_recent = (time() - $message_time) < 10; // Show auto-hide only for recent messages
        ?>
            <div class="alert alert-<?php echo $_SESSION['message_type'] === 'success' ? 'success' : ($_SESSION['message_type'] === 'warning' ? 'warning' : 'error'); ?> <?php echo $is_recent ? 'auto-hide' : ''; ?>">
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
                <span class="route-icon">📍</span>
                <?php if ($selected_route_id > 0): ?>
                    <span>Current Route: <?php echo htmlspecialchars($selected_route_name); ?></span>
                <?php else: ?>
                    <span>Select a Route to Begin Collection</span>
                <?php endif; ?>
                <span class="route-icon">▼</span>
            </button>
            
            <?php if ($selected_route_id > 0): ?>
                <!-- Current Route Info -->
                <div class="current-route-info">
                    <h3><?php echo htmlspecialchars($selected_route_name); ?></h3>
                    <div class="route-stats">
                        <div class="route-stat">
                            <span class="route-stat-value"><?php echo $dashboard_data['today_farmers_route']; ?></span>
                            <span class="route-stat-label">Collected Today</span>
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
                    <div class="card-icon">🥛</div>
                    <div class="card-title">Today's Milk Collected</div>
                    <div class="card-value" id="todayTotal"><?php echo number_format($dashboard_data['today_total'], 2); ?> L</div>
                    <div style="font-size: 12px; color: #a0a0a0;">in current route</div>
                </div>
                
                <div class="card">
                    <div class="card-icon">👨‍🌾</div>
                    <div class="card-title">Farmers Collected Today</div>
                    <div class="card-value" id="todayFarmersRoute"><?php echo $dashboard_data['today_farmers_route']; ?></div>
                    <div style="font-size: 12px; color: #a0a0a0;">(this route)</div>
                </div>
                
                <div class="card">
                    <div class="card-icon">📍</div>
                    <div class="card-title">Total Farmers in Route</div>
                    <div class="card-value" id="totalFarmersRoute"><?php echo $dashboard_data['total_farmers_route']; ?></div>
                </div>
                
                <div class="card">
                    <div class="card-icon">⏳</div>
                    <div class="card-title">Remaining Farmers</div>
                    <div class="card-value" id="remainingFarmers"><?php echo $dashboard_data['remaining_farmers']; ?></div>
                </div>
            </div>
        </div>
        
        <!-- Farmers Tab (Excel-like view) - NOW SHOWING ONLY SELECTED ROUTE -->
        <div id="farmers" class="tab-content">
            <?php if ($selected_route_id > 0): ?>
                <!-- REMOVED: Add Farmer Button Section -->
                <div style="margin-bottom: 20px; padding: 15px; background: #1e1e1e; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.2); border: 1px solid #333;">
                    <h3 style="color: var(--secondary); font-size: 18px; margin-bottom: 5px;">
                        Farmers in <?php echo htmlspecialchars($selected_route_name); ?> Route
                    </h3>
                    <p style="color: #a0a0a0; font-size: 14px;">
                        Total: <?php echo count($all_farmers); ?> farmers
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
                                <th>Today's Collection</th>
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
                                            <strong style="color: #27ae60;"><?php echo number_format($farmer['today_collected'], 2); ?> L</strong>
                                            <div class="collected-by <?php echo $is_collected_by_you ? 'you' : ''; ?>">
                                                <?php if ($is_correction): ?>
                                                    ✓ Corrected by <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($farmer['corrected_by_name'] ?? 'Unknown'); ?>
                                                <?php else: ?>
                                                    Collected by <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($collected_by_name); ?>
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
                    <p style="color: #a0a0a0; margin-bottom: 20px; max-width: 300px; margin-left: auto; margin-right: auto;">
                        Please select a route from the Dashboard to view and manage farmers.
                    </p>
                    <button onclick="switchTab('dashboard')" style="padding: 12px 24px; background: var(--secondary); color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 500; transition: all 0.3s;">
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
                </h3>
                
                <table id="searchTable">
                    <thead>
                        <tr>
                            <th>Farmer ID</th>
                            <th>Name</th>
                            <th class="mobile-hide">Route</th>
                            <th class="mobile-hide">Phone</th>
                            <th>Today's Collection</th>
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
                            <tr class="search-row" 
                                data-farmer-id="<?php echo $farmer['id']; ?>"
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
                                        <strong style="color: #27ae60;"><?php echo number_format($farmer['today_collected'], 2); ?> L</strong>
                                        <div class="collected-by <?php echo $is_collected_by_you ? 'you' : ''; ?>">
                                            <?php if ($is_correction): ?>
                                                ✓ Corrected by <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($farmer['corrected_by_name'] ?? 'Unknown'); ?>
                                            <?php else: ?>
                                                Collected by <?php echo $is_collected_by_you ? 'You' : htmlspecialchars($collected_by_name); ?>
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
                        <p style="color: #a0a0a0; margin-bottom: 20px; max-width: 300px; margin-left: auto; margin-right: auto;">
                            Please select a route from the Dashboard to search farmers.
                        </p>
                        <button onclick="switchTab('dashboard')" style="padding: 12px 24px; background: var(--secondary); color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: 500; transition: all 0.3s;">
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
            <div class="tab-icon">📊</div>
            <div class="tab-label">Dashboard</div>
        </a>
        <a href="#farmers" class="bottom-tab" onclick="switchTab('farmers'); return false;">
            <div class="tab-icon">👨‍🌾</div>
            <div class="tab-label">Farmers</div>
        </a>
        <a href="#search" class="bottom-tab" onclick="switchTab('search'); return false;">
            <div class="tab-icon">🔍</div>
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
                    
                    // Get today's collected count for this route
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
                                <span style="font-weight: 600;"><?php echo max(0, $total_farmers - $collected_count); ?></span>
                                <span>Remaining</span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            
            <button type="submit" class="submit-btn" style="display: none;" id="routeSubmitBtn">Select Route</button>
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
                <input type="text" value="<?php echo date('F j, Y'); ?>" readonly>
            </div>
            
            <div class="form-group">
                <label>Note (Optional - for corrections)</label>
                <textarea name="correction_note" placeholder="Add a note if this is a correction..." rows="3" id="modalNote"></textarea>
            </div>
            
            <button type="submit" class="submit-btn" id="modalSubmitBtn">
                <span class="spinner" id="collectSpinner"></span>
                <span id="collectBtnText">Submit Collection</span>
            </button>
        </form>
    </div>
</div>

<!-- REMOVED: Add Farmer Modal - Collectors cannot add farmers -->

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

// REMOVED: Add Farmer Modal functions - collectors cannot add farmers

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
    const { quantity, is_correction, collected_by_name, corrected_by_name, is_collected_by_you, farmer_name, route_id } = data;
    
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
    const { today_total, today_farmers_route, total_farmers_route, remaining_farmers } = data;
    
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
                btnText.textContent = currentFarmerData.isCollectedByYou ? 'Update Collection' : 'Correct Collection';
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
            btnText.textContent = currentFarmerData.isCollectedByYou ? 'Update Collection' : 'Correct Collection';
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
    from { transform:scale(0.6); opacity:0; }
    to   { transform:scale(1);   opacity:1; }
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
  const key = String(today.getMonth()+1).padStart(2,'0') + '-' + String(today.getDate()).padStart(2,'0');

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

    const COLORS = ['#006600','#bb0000','#000000','#ffcc00','#ff6600','#ffffff'];
    let particles = [];

    function makeP(x, y) {
      const a = Math.random() * Math.PI * 2;
      const s = 4 + Math.random() * 8;
      return {
        x, y,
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
        p.x += p.vx; p.y += p.vy; p.vy += p.gravity;
        p.vx *= 0.97; p.rot += p.rs; p.alpha -= p.decay;
        ctx.save();
        ctx.globalAlpha = Math.max(0, p.alpha);
        ctx.fillStyle = p.color;
        ctx.translate(p.x, p.y);
        ctx.rotate(p.rot);
        ctx.fillRect(-p.w/2, -p.h/2, p.w, p.h);
        ctx.restore();
      });
      particles = particles.filter(p => p.alpha > 0);
      if (particles.length) requestAnimationFrame(tick);
      else ctx.clearRect(0, 0, canvas.width, canvas.height);
    })();
  }
</script>

</body>
</html>