<?php
// live_updates.php - Real-time data endpoint for dashboard
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');

// Use the new API authentication
requireAuth(); // Any logged-in user can access live updates

$action = $_GET['action'] ?? '';

switch($action) {
    case 'get_stats':
        getStats($conn);
        break;
    case 'get_farmer_data':
        getFarmerData($conn);
        break;
    case 'get_collector_data':
        getCollectorData($conn);
        break;
    case 'get_farmer_earnings':
        getFarmerEarnings($conn);
        break;
    case 'get_today_earnings':
        getTodayEarnings($conn);
        break;
    case 'get_month_earnings':
        getMonthEarnings($conn);
        break;
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}

function getStats($conn) {
    $today = $_GET['today'] ?? date('Y-m-d');
    $current_month = $_GET['month'] ?? date('Y-m');
    $last_update = $_GET['last_update'] ?? 0;
    
    // Today's collection
    $today_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM milk_collections WHERE collection_date = ?";
    $today_stmt = $conn->prepare($today_sql);
    $today_stmt->bind_param("s", $today);
    $today_stmt->execute();
    $today_result = $today_stmt->get_result()->fetch_assoc();
    $today_total = $today_result['total'] ?? 0;
    $today_stmt->close();
    
    // Month collection
    $month_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM milk_collections WHERE DATE_FORMAT(collection_date, '%Y-%m') = ?";
    $month_stmt = $conn->prepare($month_sql);
    $month_stmt->bind_param("s", $current_month);
    $month_stmt->execute();
    $month_result = $month_stmt->get_result()->fetch_assoc();
    $month_total = $month_result['total'] ?? 0;
    $month_stmt->close();
    
    // Today's sales
    $today_sales_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM sales WHERE sale_date = ?";
    $today_sales_stmt = $conn->prepare($today_sales_sql);
    $today_sales_stmt->bind_param("s", $today);
    $today_sales_stmt->execute();
    $today_sales_result = $today_sales_stmt->get_result()->fetch_assoc();
    $today_sold = $today_sales_result['total'] ?? 0;
    $today_sales_stmt->close();
    
    // Month sales
    $month_sales_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM sales WHERE DATE_FORMAT(sale_date, '%Y-%m') = ?";
    $month_sales_stmt = $conn->prepare($month_sales_sql);
    $month_sales_stmt->bind_param("s", $current_month);
    $month_sales_stmt->execute();
    $month_sales_result = $month_sales_stmt->get_result()->fetch_assoc();
    $month_sold = $month_sales_result['total'] ?? 0;
    $month_sales_stmt->close();
    
    // Calculate today's farmer earnings
    $today_earnings = calculateTodayEarnings($conn);
    
    // Calculate month's farmer earnings
    $month_earnings = calculateMonthEarnings($conn);
    
    // Calculate revenue
    $today_revenue = calculateTodayRevenue($conn);
    $month_revenue = calculateMonthRevenue($conn);
    
    // Check for new collections since last update
    $new_collections_sql = "SELECT COUNT(*) as count FROM milk_collections WHERE collection_date = ? AND created_at > FROM_UNIXTIME(?)";
    $new_collections_stmt = $conn->prepare($new_collections_sql);
    $new_collections_stmt->bind_param("si", $today, $last_update);
    $new_collections_stmt->execute();
    $new_collections_result = $new_collections_stmt->get_result()->fetch_assoc();
    $new_collections = $new_collections_result['count'] ?? 0;
    $new_collections_stmt->close();
    
    echo json_encode([
        'success' => true,
        'stats' => [
            'today_total' => $today_total,
            'month_total' => $month_total,
            'today_sold' => $today_sold,
            'month_sold' => $month_sold,
            'today_earnings' => $today_earnings,
            'month_earnings' => $month_earnings,
            'today_revenue' => $today_revenue,
            'month_revenue' => $month_revenue
        ],
        'last_update' => time(),
        'has_new_collection' => $new_collections > 0,
        'new_collections' => $new_collections
    ]);
}

function calculateTodayRevenue($conn) {
    $today = date('Y-m-d');
    $total_sales = 0.0;
    
    $sql = "SELECT SUM(qty * sale_price_per_liter) as total FROM sales WHERE sale_date = ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("s", $today);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $total_sales = (float)($row['total'] ?? 0);
        $stmt->close();
    }
    
    $today_earnings = calculateTodayEarnings($conn);
    return (float)($total_sales - $today_earnings);
}

function calculateMonthRevenue($conn) {
    $first_day = date('Y-m-01');
    $today = date('Y-m-d');
    $total_sales = 0.0;
    
    $sql = "SELECT SUM(qty * sale_price_per_liter) as total FROM sales WHERE sale_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("ss", $first_day, $today);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $total_sales = (float)($row['total'] ?? 0);
        $stmt->close();
    }
    
    $month_earnings = calculateMonthEarnings($conn);
    return (float)($total_sales - $month_earnings);
}

function getFarmerData($conn) {
    $farmer_id = intval($_GET['farmer_id']);
    $month = $_GET['month'] ?? date('Y-m');
    $today = date('Y-m-d');
    
    // Today's milk
    $today_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM milk_collections WHERE farmer_id = ? AND collection_date = ?";
    $today_stmt = $conn->prepare($today_sql);
    $today_stmt->bind_param("is", $farmer_id, $today);
    $today_stmt->execute();
    $today_result = $today_stmt->get_result()->fetch_assoc();
    $today_milk = $today_result['total'] ?? 0;
    $today_stmt->close();
    
    // Month milk
    $month_sql = "SELECT COALESCE(SUM(qty), 0) as total, COUNT(*) as collections FROM milk_collections WHERE farmer_id = ? AND DATE_FORMAT(collection_date, '%Y-%m') = ?";
    $month_stmt = $conn->prepare($month_sql);
    $month_stmt->bind_param("is", $farmer_id, $month);
    $month_stmt->execute();
    $month_result = $month_stmt->get_result()->fetch_assoc();
    $month_milk = $month_result['total'] ?? 0;
    $month_collections = $month_result['collections'] ?? 0;
    $month_stmt->close();
    
    // Calculate farmer's month earnings
    $month_earnings = calculateFarmerMonthEarnings($conn, $farmer_id);
    
    // Get farmer debt info
    $first_day_of_month = date('Y-m-01');
    $current_debt = 0;
    $current_month_debt = 0;
    $debt_sql = "SELECT account_balance FROM farmers WHERE id = ?";
    $debt_stmt = $conn->prepare($debt_sql);
    $debt_stmt->bind_param("i", $farmer_id);
    $debt_stmt->execute();
    $debt_result = $debt_stmt->get_result()->fetch_assoc();
    $current_debt = $debt_result['account_balance'] ?? 0;
    $debt_stmt->close();
    
    // Get current month debt
    $debt_range_sql = "SELECT COALESCE(SUM(amount), 0) as total_debt 
                       FROM farmer_debt_transactions 
                       WHERE farmer_id = ? 
                       AND transaction_type = 'debt' 
                       AND transaction_date BETWEEN ? AND ?";
    $debt_range_stmt = $conn->prepare($debt_range_sql);
    $debt_range_stmt->bind_param("iss", $farmer_id, $first_day_of_month, $today);
    $debt_range_stmt->execute();
    $debt_range_result = $debt_range_stmt->get_result()->fetch_assoc();
    $current_month_debt = $debt_range_result['total_debt'] ?? 0;
    $debt_range_stmt->close();
    
    $net_payable = $month_earnings - $current_month_debt;
    
    // Average
    $average = $month_collections > 0 ? $month_milk / $month_collections : 0;
    
    // Check for new collections
    $check_sql = "SELECT MAX(created_at) as last_collection FROM milk_collections WHERE farmer_id = ?";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->bind_param("i", $farmer_id);
    $check_stmt->execute();
    $check_result = $check_stmt->get_result()->fetch_assoc();
    $last_collection = strtotime($check_result['last_collection'] ?? 0);
    $check_stmt->close();
    
    // Get milk history for the last 30 days
    $thirty_days_ago = date('Y-m-d', strtotime('-30 days'));
    $history_sql = "SELECT mc.*, u.name as collector_name 
                    FROM milk_collections mc 
                    LEFT JOIN users u ON mc.collector_id = u.id
                    WHERE mc.farmer_id = ? 
                    AND mc.collection_date BETWEEN ? AND ?
                    ORDER BY mc.collection_date DESC";
    $history_stmt = $conn->prepare($history_sql);
    $history_stmt->bind_param("iss", $farmer_id, $thirty_days_ago, $today);
    $history_stmt->execute();
    $history_result = $history_stmt->get_result();
    
    $html = '';
    if ($history_result->num_rows > 0) {
        $html .= '<table class="data-table"><thead><tr><th>Date</th><th>Quantity (L)</th><th>Collector</th></tr></thead><tbody>';
        while ($collection = $history_result->fetch_assoc()) {
            $collection_date = strtotime($collection['collection_date']);
            $date_display = date('Y-m-d', $collection_date) == $today 
                ? '<strong>Today</strong> (' . date('M j', $collection_date) . ')' 
                : date('M j, Y', $collection_date);
            
            $html .= '<tr>';
            $html .= '<td>' . $date_display . '</td>';
            $html .= '<td><strong>' . number_format($collection['qty'], 2) . ' L</strong></td>';
            $html .= '<td>' . htmlspecialchars($collection['collector_name'] ?? 'Unknown') . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
    } else {
        $html .= '<div class="empty-state"><div class="icon">🥛</div><h3>No Collection Records in Last 30 Days</h3><p>No milk collection records found for this farmer in the last 30 days.</p></div>';
    }
    $history_stmt->close();
    
    echo json_encode([
        'success' => true,
        'today_milk' => number_format($today_milk, 2),
        'month_milk' => number_format($month_milk, 2),
        'month_earnings' => number_format($month_earnings, 2),
        'average' => number_format($average, 2),
        'current_debt' => $current_debt,
        'month_debt' => $current_month_debt,
        'net_payable' => $net_payable,
        'last_update' => $last_collection,
        'html' => $html,
        'has_new_collection' => $last_collection > (time() - 30)
    ]);
}

function getFarmerEarnings($conn) {
    $farmer_id = intval($_GET['farmer_id']);
    $today = date('Y-m-d');
    $start_date = date('Y-m-01');
    $end_date = date('Y-m-t');
    
    $farmer_sql = "SELECT route_id FROM farmers WHERE id = ?";
    $farmer_stmt = $conn->prepare($farmer_sql);
    $farmer_stmt->bind_param("i", $farmer_id);
    $farmer_stmt->execute();
    $farmer_result = $farmer_stmt->get_result()->fetch_assoc();
    $route_id = $farmer_result['route_id'] ?? null;
    $farmer_stmt->close();
    
    $milk_sql = "SELECT COALESCE(SUM(qty), 0) as total_qty FROM milk_collections WHERE farmer_id = ? AND collection_date BETWEEN ? AND ?";
    $milk_stmt = $conn->prepare($milk_sql);
    $milk_stmt->bind_param("iss", $farmer_id, $start_date, $end_date);
    $milk_stmt->execute();
    $milk_result = $milk_stmt->get_result()->fetch_assoc();
    $total_qty = $milk_result['total_qty'] ?? 0;
    $milk_stmt->close();
    
    $price = getSimpleMilkPrice($conn, $route_id, $end_date);
    $gross_earnings = $total_qty * $price;
    
    echo json_encode([
        'success' => true,
        'total_qty' => $total_qty,
        'unit_price' => $price,
        'gross_earnings' => $gross_earnings
    ]);
}

function calculateTodayEarnings($conn) {
    $today = date('Y-m-d');
    $total_earnings = 0;
    
    $sql = "SELECT mc.qty, f.route_id 
            FROM milk_collections mc 
            JOIN farmers f ON mc.farmer_id = f.id 
            WHERE DATE(mc.collection_date) = ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("s", $today);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $price = getSimpleMilkPrice($conn, $row['route_id'], $today);
            $total_earnings += $row['qty'] * $price;
        }
        $stmt->close();
    }
    
    return $total_earnings;
}

function calculateMonthEarnings($conn) {
    $first_day = date('Y-m-01');
    $today = date('Y-m-d');
    $total_earnings = 0;
    
    $sql = "SELECT mc.qty, f.route_id, mc.collection_date 
            FROM milk_collections mc 
            JOIN farmers f ON mc.farmer_id = f.id 
            WHERE mc.collection_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("ss", $first_day, $today);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $price = getSimpleMilkPrice($conn, $row['route_id'], $row['collection_date']);
            $total_earnings += $row['qty'] * $price;
        }
        $stmt->close();
    }
    
    return $total_earnings;
}

function calculateFarmerMonthEarnings($conn, $farmer_id) {
    $first_day = date('Y-m-01');
    $today = date('Y-m-d');
    $total_earnings = 0;
    
    $farmer_sql = "SELECT route_id FROM farmers WHERE id = ?";
    $farmer_stmt = $conn->prepare($farmer_sql);
    $farmer_stmt->bind_param("i", $farmer_id);
    $farmer_stmt->execute();
    $farmer_result = $farmer_stmt->get_result()->fetch_assoc();
    $route_id = $farmer_result['route_id'] ?? null;
    $farmer_stmt->close();
    
    $sql = "SELECT qty, collection_date 
            FROM milk_collections 
            WHERE farmer_id = ? 
            AND collection_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("iss", $farmer_id, $first_day, $today);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $price = getSimpleMilkPrice($conn, $route_id, $row['collection_date']);
            $total_earnings += $row['qty'] * $price;
        }
        $stmt->close();
    }
    
    return $total_earnings;
}

function getSimpleMilkPrice($conn, $route_id = null, $date = null) {
    if (!$date) $date = date('Y-m-d');
    
    if ($route_id) {
        $sql = "SELECT price_per_liter FROM milk_prices WHERE route_id = ? AND effective_date <= ? AND is_active = 1 ORDER BY effective_date DESC LIMIT 1";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("is", $route_id, $date);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stmt->close();
            return $row['price_per_liter'];
        }
        $stmt->close();
    }
    
    $sql = "SELECT price_per_liter FROM milk_prices WHERE route_id IS NULL AND effective_date <= ? AND is_active = 1 ORDER BY effective_date DESC LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $date);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $stmt->close();
        return $row['price_per_liter'];
    }
    $stmt->close();
    
    return 40.00;
}

function getCollectorData($conn) {
    $collector_id = intval($_GET['collector_id']);
    $month = $_GET['month'] ?? date('Y-m');
    $today = date('Y-m-d');
    
    $today_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM milk_collections WHERE collector_id = ? AND collection_date = ?";
    $today_stmt = $conn->prepare($today_sql);
    $today_stmt->bind_param("is", $collector_id, $today);
    $today_stmt->execute();
    $today_result = $today_stmt->get_result()->fetch_assoc();
    $today_milk = $today_result['total'] ?? 0;
    $today_stmt->close();
    
    $month_sql = "SELECT COALESCE(SUM(qty), 0) as total FROM milk_collections WHERE collector_id = ? AND DATE_FORMAT(collection_date, '%Y-%m') = ?";
    $month_stmt = $conn->prepare($month_sql);
    $month_stmt->bind_param("is", $collector_id, $month);
    $month_stmt->execute();
    $month_result = $month_stmt->get_result()->fetch_assoc();
    $month_milk = $month_result['total'] ?? 0;
    $month_stmt->close();
    
    $history_sql = "SELECT DATE(collection_date) as collection_day, 
                           SUM(qty) as daily_total,
                           COUNT(DISTINCT farmer_id) as farmers_count
                    FROM milk_collections
                    WHERE collector_id = ?
                    AND DATE_FORMAT(collection_date, '%Y-%m') = ?
                    GROUP BY DATE(collection_date)
                    ORDER BY collection_date DESC";
    $history_stmt = $conn->prepare($history_sql);
    $history_stmt->bind_param("is", $collector_id, $month);
    $history_stmt->execute();
    $history_result = $history_stmt->get_result();
    
    $html = '';
    if ($history_result->num_rows > 0) {
        $html .= '<table class="data-table"><thead><tr><th>Date</th><th>Daily Total (L)</th><th>Farmers Collected</th></tr></thead><tbody>';
        while ($daily = $history_result->fetch_assoc()) {
            $collection_date = strtotime($daily['collection_day']);
            $date_display = date('Y-m-d', $collection_date) == $today 
                ? '<strong>Today</strong> (' . date('M j', $collection_date) . ')' 
                : date('M j, Y', $collection_date);
            
            $html .= '<tr>';
            $html .= '<td>' . $date_display . '</td>';
            $html .= '<td><strong>' . number_format($daily['daily_total'], 2) . ' L</strong></td>';
            $html .= '<td>' . $daily['farmers_count'] . ' farmers</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
    } else {
        $html .= '<div class="empty-state"><div class="icon">📊</div><h3>No Collection Records This Month</h3><p>No collection records found for this collector in ' . date('F Y', strtotime($month . '-01')) . '</p></div>';
    }
    $history_stmt->close();
    
    echo json_encode([
        'success' => true,
        'today_milk' => number_format($today_milk, 2),
        'month_milk' => number_format($month_milk, 2),
        'last_update' => time(),
        'html' => $html,
        'has_new_collection' => false
    ]);
}

function getTodayEarnings($conn) {
    $today = date('Y-m-d');
    $earnings = calculateTodayEarnings($conn);
    
    echo json_encode([
        'success' => true,
        'today_earnings' => $earnings
    ]);
}

function getMonthEarnings($conn) {
    $earnings = calculateMonthEarnings($conn);
    
    echo json_encode([
        'success' => true,
        'month_earnings' => $earnings
    ]);
}
?>