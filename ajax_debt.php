<?php

/**
 * AJAX endpoint for adding debt to a farmer.
 * Handles requests from both the debts tab and the farmer profile.
 * Returns JSON response.
 */
require_once __DIR__ . '/includes/db.php';
require_once 'auth.php';

// ========== HELPER FUNCTIONS (copied from index.php) ==========

function getMilkPrice($conn, $route_id = null, $date = null)
{
    if (!$date) {
        $date = date('Y-m-d');
    }

    $price = 40.00;

    if ($route_id) {
        $sql = "SELECT price_per_liter FROM milk_prices 
                WHERE route_id = ? 
                AND effective_date <= ? 
                AND is_active = 1
                ORDER BY effective_date DESC 
                LIMIT 1";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param("is", $route_id, $date);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $price = $row['price_per_liter'];
            }
            $stmt->close();
        }
    }

    if (!$route_id || $price == 40.00) {
        $sql = "SELECT price_per_liter FROM milk_prices 
                WHERE route_id IS NULL 
                AND effective_date <= ? 
                AND is_active = 1
                ORDER BY effective_date DESC 
                LIMIT 1";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param("s", $date);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $price = $row['price_per_liter'];
            }
            $stmt->close();
        }
    }

    return $price;
}

function getFarmerDebtInRange($conn, $farmer_id, $start_date, $end_date)
{
    $sql = "SELECT COALESCE(SUM(amount), 0) as total_debt 
            FROM farmer_debt_transactions 
            WHERE farmer_id = ? 
            AND transaction_type = 'debt' 
            AND transaction_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0;
    $stmt->bind_param("iss", $farmer_id, $start_date, $end_date);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $debt = $result['total_debt'] ?? 0;
    $stmt->close();
    return (float)$debt;
}

// ========== END OF HELPER FUNCTIONS ==========

// Set JSON content type
header('Content-Type: application/json');

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_secure', 1);
    ini_set('session.use_strict_mode', 1);
    session_start();
}

// Check if user is logged in and is admin
if (!isLoggedIn() || !isAdmin()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access.']);
    exit();
}

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit();
}

// Validate CSRF token
if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'CSRF token validation failed.']);
    exit();
}

// Check for required fields
if (!isset($_POST['add_debt']) || !isset($_POST['farmer_id']) || !isset($_POST['amount']) || !isset($_POST['reason'])) {
    echo json_encode(['success' => false, 'message' => 'Missing required fields.']);
    exit();
}

$farmer_id = intval($_POST['farmer_id']);
$amount = floatval($_POST['amount']);
$reason = trim($_POST['reason']);
$transaction_date = isset($_POST['transaction_date']) ? $_POST['transaction_date'] : date('Y-m-d');

if ($farmer_id <= 0 || $amount <= 0 || empty($reason)) {
    echo json_encode(['success' => false, 'message' => 'Please provide valid farmer, amount (>0) and reason.']);
    exit();
}

// Insert debt transaction (recorded_by column removed)
$sql = "INSERT INTO farmer_debt_transactions (farmer_id, amount, transaction_type, reason, transaction_date) 
        VALUES (?, ?, 'debt', ?, ?)";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
    exit();
}

$stmt->bind_param("idss", $farmer_id, $amount, $reason, $transaction_date);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    echo json_encode(['success' => false, 'message' => 'Error adding debt: ' . $error]);
    exit();
}
$stmt->close();

// Update farmer's account_balance (increase debt)
$update_sql = "UPDATE farmers SET account_balance = account_balance + ? WHERE id = ?";
$update_stmt = $conn->prepare($update_sql);
if ($update_stmt) {
    $update_stmt->bind_param("di", $amount, $farmer_id);
    $update_stmt->execute();
    $update_stmt->close();
}

$response = ['success' => true, 'message' => 'Debt of KES ' . number_format($amount, 2) . ' added successfully!'];

// Determine source: 'profile' or 'debts'
$source = isset($_POST['source']) ? $_POST['source'] : 'debts';

if ($source === 'profile') {
    // Fetch updated farmer data for the profile page
    $farmer_sql = "SELECT f.*, r.name as route_name 
                   FROM farmers f 
                   LEFT JOIN routes r ON f.route_id = r.id 
                   WHERE f.id = ?";
    $farmer_stmt = $conn->prepare($farmer_sql);
    $farmer_data = [];
    if ($farmer_stmt) {
        $farmer_stmt->bind_param("i", $farmer_id);
        $farmer_stmt->execute();
        $farmer_result = $farmer_stmt->get_result();
        if ($farmer_row = $farmer_result->fetch_assoc()) {
            $current_debt = $farmer_row['account_balance'];
            $first_day_of_month = date('Y-m-01');
            $today = date('Y-m-d');

            $debt_in_month = getFarmerDebtInRange($conn, $farmer_id, $first_day_of_month, $today);

            // Get month earnings
            $month_earnings = 0;
            $month_milk_sql = "SELECT mc.qty, mc.collection_date 
                               FROM milk_collections mc 
                               WHERE mc.farmer_id = ? 
                               AND DATE_FORMAT(mc.collection_date, '%Y-%m') = ?";
            $month_stmt = $conn->prepare($month_milk_sql);
            if ($month_stmt) {
                $current_month = date('Y-m');
                $month_stmt->bind_param("is", $farmer_id, $current_month);
                $month_stmt->execute();
                $month_result = $month_stmt->get_result();
                while ($row = $month_result->fetch_assoc()) {
                    $price = getMilkPrice($conn, $farmer_row['route_id'], $row['collection_date']);
                    $month_earnings += $row['qty'] * $price;
                }
                $month_stmt->close();
            }
            $net_payable = $month_earnings - $debt_in_month;

            $farmer_data = [
                'balance' => $current_debt,
                'month_debt' => $debt_in_month,
                'net_payable' => $net_payable
            ];
        }
        $farmer_stmt->close();
    }

    // Get updated debt transactions HTML
    $transactions_html = '';
    $debt_sql = "SELECT * FROM farmer_debt_transactions WHERE farmer_id = ? ORDER BY transaction_date DESC, created_at DESC";
    $debt_stmt = $conn->prepare($debt_sql);
    if ($debt_stmt) {
        $debt_stmt->bind_param("i", $farmer_id);
        $debt_stmt->execute();
        $trans_result = $debt_stmt->get_result();

        if ($trans_result->num_rows > 0) {
            ob_start();
            echo '<div class="data-table-container">';
            echo '<table class="data-table"><thead><tr><th>Date</th><th>Type</th><th>Amount (KES)</th><th>Reason</th></tr></thead><tbody>';
            while ($trans = $trans_result->fetch_assoc()) {
                echo '<tr>';
                echo '<td>' . date('M j, Y', strtotime($trans['transaction_date'])) . '</td>';
                echo '<td>';
                if ($trans['transaction_type'] == 'debt') {
                    echo '<span class="status-badge status-warning"><i class="fas fa-arrow-up"></i> Debt Added</span>';
                } else {
                    echo '<span class="status-badge status-success"><i class="fas fa-arrow-down"></i> Repayment</span>';
                }
                echo '</td>';
                echo '<td>' . number_format($trans['amount'], 2) . '</td>';
                echo '<td>' . htmlspecialchars($trans['reason'], ENT_QUOTES, 'UTF-8') . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            $transactions_html = ob_get_clean();
        } else {
            $transactions_html = '<div class="empty-state"><div class="icon">💰</div><h3>No Debt Transactions</h3><p>This farmer has no debt records yet.</p></div>';
        }
        $debt_stmt->close();
    }

    $response['farmer_data'] = $farmer_data;
    $response['transactions_html'] = $transactions_html;
} else {
    // Refresh the debts tab content (list of farmers with debt)
    $debt_search = isset($_POST['debt_search']) ? trim($_POST['debt_search']) : '';
    $debt_farmers = [];
    $debt_sql = "SELECT f.id, f.name, f.farmer_id, f.phone, f.account_balance as debt_amount 
                 FROM farmers f 
                 WHERE f.account_balance > 0";
    if (!empty($debt_search)) {
        $debt_sql .= " AND (f.name LIKE ? OR f.farmer_id LIKE ? OR f.phone LIKE ?)";
    }
    $debt_sql .= " ORDER BY f.account_balance DESC";
    $debt_stmt = $conn->prepare($debt_sql);
    if (!empty($debt_search)) {
        $search_param = "%{$debt_search}%";
        $debt_stmt->bind_param("sss", $search_param, $search_param, $search_param);
    }
    if ($debt_stmt) {
        $debt_stmt->execute();
        $debt_result = $debt_stmt->get_result();
        while ($row = $debt_result->fetch_assoc()) {
            $debt_farmers[] = $row;
        }
        $debt_stmt->close();
    }

    // Generate HTML for debts table
    ob_start();
    if (count($debt_farmers) > 0) {
        echo '<table class="data-table"><thead><tr><th>Farmer Name</th><th>Farmer ID</th><th>Phone</th><th>Outstanding Debt (KES)</th><th>Actions</th></tr></thead><tbody>';
        foreach ($debt_farmers as $df) {
            echo '<tr id="debtRow_' . $df['id'] . '">';
            echo '<td><strong>' . htmlspecialchars($df['name'], ENT_QUOTES, 'UTF-8') . '</strong></td>';
            echo '<td>' . htmlspecialchars($df['farmer_id'], ENT_QUOTES, 'UTF-8') . '</td>';
            echo '<td>' . htmlspecialchars($df['phone'] ?? 'N/A', ENT_QUOTES, 'UTF-8') . '</td>';
            echo '<td><span class="status-badge status-warning">KES ' . number_format($df['debt_amount'], 2) . '</span></td>';
            echo '<td><div class="action-buttons"><button class="btn btn-view" onclick="viewFarmer(' . $df['id'] . ')"><i class="fas fa-eye"></i> View</button>';
            echo '<button class="btn btn-warning" onclick="openDebtModalGlobal(' . $df['id'] . ')" style="background-color: #FF9800; color: white;"><i class="fas fa-plus-circle"></i> Add Debt</button></div></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    } else {
        echo '<div class="empty-state"><div class="icon">💰</div><h3>No Farmers with Outstanding Debt</h3><p>' . (!empty($debt_search) ? 'No farmers match your search.' : 'All farmers have zero debt.') . '</p></div>';
    }
    $html = ob_get_clean();

    // Get total count for badge
    $total_debt_farmers_count = 0;
    $count_sql = "SELECT COUNT(*) as total FROM farmers WHERE account_balance > 0";
    $count_stmt = $conn->prepare($count_sql);
    if ($count_stmt) {
        $count_stmt->execute();
        $count_result = $count_stmt->get_result()->fetch_assoc();
        $total_debt_farmers_count = $count_result['total'] ?? 0;
        $count_stmt->close();
    }

    $response['html'] = $html;
    $response['total_count'] = $total_debt_farmers_count;
}

$conn->close();
echo json_encode($response);