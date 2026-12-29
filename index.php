<?php
// index.php - Admin Dashboard Main File (AJAX‑enabled version)
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/reports.php';

// Apply all security measures
setSecurityHeaders();
configureSecureSession();


//check if user has loged in
requireAuth();
// Generate CSRF token if not exists
$csrf_token = generateCsrfToken();

// Get user info
$user = getCurrentUser();
$user_id = $user['id'];
$user_name = sanitizeInput($user['name'] ?? 'Admin');
$user_role = sanitizeInput($user['role']);

// Handle password reset
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_password'])) {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
        $_SESSION['message'] = "CSRF token validation failed!";
        $_SESSION['message_type'] = "error";
        header("Location: index.php");
        exit();
    }

    // Check rate limiting
    if (!checkPasswordResetRateLimit($user_id, $conn)) {
        $_SESSION['message'] = "Too many password reset attempts. Please try again later.";
        $_SESSION['message_type'] = "error";
        header("Location: index.php#settings");
        exit();
    }

    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    $errors = validatePasswordReset($current_password, $new_password, $confirm_password, $conn, $user_id);

    if (empty($errors)) {
        if (changePassword($user_id, $new_password, $conn)) {
            $_SESSION['message'] = "Password updated successfully!";
            $_SESSION['message_type'] = "success";
            logSecurityEvent($user_id, 'password_change', 'Password changed successfully', $conn);
        } else {
            $_SESSION['message'] = "Error updating password!";
            $_SESSION['message_type'] = "error";
            logSecurityEvent($user_id, 'password_change_failed', 'Failed to change password', $conn);
        }
    } else {
        $_SESSION['message'] = $errors[0];
        $_SESSION['message_type'] = "error";
        recordPasswordResetAttempt($user_id, $conn);
        logSecurityEvent($user_id, 'password_reset_failed', implode(', ', $errors), $conn);
    }

    refreshCsrfToken();
    header("Location: index.php#settings");
    exit();
}

// Generate auto-incremented farmer ID
function generateFarmerId($conn)
{
    $sql = "SELECT farmer_id FROM farmers WHERE farmer_id REGEXP '^F[0-9]+$' ORDER BY CAST(SUBSTRING(farmer_id, 2) AS UNSIGNED) DESC LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 'F0001';

    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $last_id = $row['farmer_id'];
        preg_match('/F(\d+)/', $last_id, $matches);
        if (isset($matches[1])) {
            $next_number = intval($matches[1]) + 1;
        } else {
            $next_number = 1;
        }
    } else {
        $next_number = 1;
    }

    $stmt->close();
    return 'F' . str_pad($next_number, 4, '0', STR_PAD_LEFT);
}

// Function to get current milk price for a route
function getMilkPrice($conn, $route_id = null, $date = null)
{
    if (!$date) {
        $date = date('Y-m-d');
    }

    $price = isset($env['DEFAULT_MILK_PRICE']) ? (float)$env['DEFAULT_MILK_PRICE'] : null;
 // Default fallback price

    // First try to get route-specific price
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

    // If no route-specific price or route_id is null, get default price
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

// Function to get current sale price
function getSalePrice($conn, $date = null)
{
    if (!$date) {
        $date = date('Y-m-d');
    }

    $sql = "SELECT sale_price_per_liter FROM sale_prices 
            WHERE effective_date <= ? 
            AND is_active = 1
            ORDER BY effective_date DESC 
            LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 50.00; // Default fallback sale price

    $stmt->bind_param("s", $date);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $stmt->close();
        return $row['sale_price_per_liter'];
    }

    $stmt->close();
    return 50.00; // Default fallback sale price
}

// Helper function to get total farmer earnings for a specific date
function getFarmerEarningsByDate($conn, $date)
{
    $sql = "SELECT SUM(mc.qty * COALESCE(
                (SELECT mp.price_per_liter 
                 FROM milk_prices mp 
                 WHERE (mp.route_id = f.route_id OR mp.route_id IS NULL)
                 AND mp.effective_date <= mc.collection_date 
                 AND mp.is_active = 1
                 ORDER BY mp.route_id DESC, mp.effective_date DESC 
                 LIMIT 1), 40.00)) as total
            FROM milk_collections mc 
            JOIN farmers f ON mc.farmer_id = f.id 
            WHERE DATE(mc.collection_date) = ?";

    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0;
    $stmt->bind_param("s", $date);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (float)($result['total'] ?? 0);
}

// Calculate total farmer earnings for today (OPTIMIZED - called less frequently)
function calculateTodayEarnings($conn)
{
    $today = date('Y-m-d');
    return getFarmerEarningsByDate($conn, $today);
}

// Calculate total farmer earnings for current month (OPTIMIZED)
function calculateMonthEarnings($conn)
{
    $first_day = date('Y-m-01');
    $today = date('Y-m-d');

    $sql = "SELECT SUM(mc.qty * COALESCE(
                (SELECT mp.price_per_liter 
                 FROM milk_prices mp 
                 WHERE (mp.route_id = f.route_id OR mp.route_id IS NULL)
                 AND mp.effective_date <= mc.collection_date 
                 AND mp.is_active = 1
                 ORDER BY mp.route_id DESC, mp.effective_date DESC 
                 LIMIT 1), 40.00)) as total_monthly_earnings
            FROM milk_collections mc
            JOIN farmers f ON mc.farmer_id = f.id
            WHERE mc.collection_date BETWEEN ? AND ?";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("Database Error: " . $conn->error);
        return 0.0;
    }

    $stmt->bind_param("ss", $first_day, $today);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();

    return (float)($row['total_monthly_earnings'] ?? 0.0);
}

// Calculate today's revenue - FIXED: ensures numeric return, prevents NaN
function calculateTodayRevenue($conn)
{
    $today = date('Y-m-d');
    $total_revenue = 0.0;

    $sql = "SELECT SUM(qty * sale_price_per_liter) as total FROM sales WHERE sale_date = ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("Failed to prepare revenue query: " . $conn->error);
        return 0.0;
    }

    $stmt->bind_param("s", $today);
    if (!$stmt->execute()) {
        error_log("Failed to execute revenue query: " . $stmt->error);
        $stmt->close();
        return 0.0;
    }
    $result = $stmt->get_result();
    if (!$result) {
        error_log("Failed to get result for revenue: " . $stmt->error);
        $stmt->close();
        return 0.0;
    }

    $row = $result->fetch_assoc();
    $total_sales = isset($row['total']) ? (float)$row['total'] : 0.0;
    $stmt->close();

    $today_earnings = calculateTodayEarnings($conn);
    $total_revenue = $total_sales - $today_earnings;

    return $total_revenue;
}

// Calculate current month revenue - FIXED: ensures numeric return
function calculateMonthRevenue($conn)
{
    $first_day = date('Y-m-01');
    $today = date('Y-m-d');
    $total_revenue = 0.0;

    $sql = "SELECT SUM(qty * sale_price_per_liter) as total FROM sales 
            WHERE sale_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("Failed to prepare month revenue query: " . $conn->error);
        return 0.0;
    }

    $stmt->bind_param("ss", $first_day, $today);
    if (!$stmt->execute()) {
        error_log("Failed to execute month revenue query: " . $stmt->error);
        $stmt->close();
        return 0.0;
    }
    $result = $stmt->get_result();
    if (!$result) {
        error_log("Failed to get result for month revenue: " . $stmt->error);
        $stmt->close();
        return 0.0;
    }

    $row = $result->fetch_assoc();
    $total_sales = isset($row['total']) ? (float)$row['total'] : 0.0;
    $stmt->close();

    $month_earnings = calculateMonthEarnings($conn);
    $total_revenue = $total_sales - $month_earnings;

    return $total_revenue;
}

// Check if farmer can be deleted (no milk for 3 recent months) - UPDATED
function canDeleteFarmer($conn, $farmer_id)
{
    $three_months_ago = date('Y-m-01', strtotime('-3 months'));
    $today = date('Y-m-d');

    $sql = "SELECT COUNT(*) as count FROM milk_collections 
            WHERE farmer_id = ? 
            AND collection_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return false;

    $stmt->bind_param("iss", $farmer_id, $three_months_ago, $today);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return ($result['count'] == 0);
}

// Check if collector can be deleted (no milk for 3 recent months) - NEW FUNCTION
function canDeleteCollector($conn, $collector_id)
{
    $three_months_ago = date('Y-m-01', strtotime('-3 months'));
    $today = date('Y-m-d');

    $sql = "SELECT COUNT(*) as count FROM milk_collections 
            WHERE collector_id = ? 
            AND collection_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return false;

    $stmt->bind_param("iss", $collector_id, $three_months_ago, $today);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return ($result['count'] == 0);
}

// Helper function to get total debt for a farmer within a date range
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

// Helper function to get current month debt for a farmer
function getFarmerCurrentMonthDebt($conn, $farmer_id)
{
    $first_day_of_month = date('Y-m-01');
    $today = date('Y-m-d');

    $sql = "SELECT COALESCE(SUM(amount), 0) as total_debt 
            FROM farmer_debt_transactions 
            WHERE farmer_id = ? 
            AND transaction_type = 'debt' 
            AND transaction_date BETWEEN ? AND ?";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0;
    $stmt->bind_param("iss", $farmer_id, $first_day_of_month, $today);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $debt = $result['total_debt'] ?? 0;
    $stmt->close();
    return (float)$debt;
}

// Handle ALL form submissions (except farmer operations – now handled by AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
        $_SESSION['message'] = "CSRF token validation failed!";
        $_SESSION['message_type'] = "error";
        header("Location: index.php");
        exit();
    }

    // Add Milk Price
    if (isset($_POST['add_milk_price'])) {
        $route_id = !empty($_POST['route_id']) ? intval($_POST['route_id']) : NULL;
        $price_per_liter = floatval($_POST['price_per_liter'] ?? 0);
        $effective_date = $_POST['effective_date'] ?? date('Y-m-d');

        if ($price_per_liter <= 0) {
            $_SESSION['message'] = "Price must be greater than 0!";
            $_SESSION['message_type'] = "error";
        } else {
            $sql = "INSERT INTO milk_prices (route_id, price_per_liter, effective_date, is_active) 
                VALUES (?, ?, ?, 1)";
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param("ids", $route_id, $price_per_liter, $effective_date);

                if ($stmt->execute()) {
                    $route_name = $route_id ? "for selected route" : "for all routes";
                    $_SESSION['message'] = "Milk price set to KES " . number_format($price_per_liter, 2) . " per liter $route_name!";
                    $_SESSION['message_type'] = "success";
                    logSecurityEvent($user_id, 'milk_price_added', "Set price KES $price_per_liter for route ID: " . ($route_id ?? 'all'), $conn);
                } else {
                    $_SESSION['message'] = "Error adding milk price!";
                    $_SESSION['message_type'] = "error";
                }
                $stmt->close();
            } else {
                $_SESSION['message'] = "Error preparing query!";
                $_SESSION['message_type'] = "error";
            }
        }
    }
    // Set Sale Price
    elseif (isset($_POST['set_sale_price'])) {
        $sale_price_per_liter = floatval($_POST['sale_price_per_liter'] ?? 0);
        $effective_date = $_POST['effective_date'] ?? date('Y-m-d');

        if ($sale_price_per_liter <= 0) {
            $_SESSION['message'] = "Sale price must be greater than 0!";
            $_SESSION['message_type'] = "error";
        } else {
            $sql = "INSERT INTO sale_prices (sale_price_per_liter, effective_date, is_active) 
                VALUES (?, ?, 1)";
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param("ds", $sale_price_per_liter, $effective_date);

                if ($stmt->execute()) {
                    $_SESSION['message'] = "Sale price set to KES " . number_format($sale_price_per_liter, 2) . " per liter!";
                    $_SESSION['message_type'] = "success";
                    logSecurityEvent($user_id, 'sale_price_set', "Set sale price KES $sale_price_per_liter", $conn);
                } else {
                    $_SESSION['message'] = "Error setting sale price!";
                    $_SESSION['message_type'] = "error";
                }
                $stmt->close();
            } else {
                $_SESSION['message'] = "Error preparing query!";
                $_SESSION['message_type'] = "error";
            }
        }
    }

    // Add Route
    elseif (isset($_POST['add_route'])) {
        $name = trim($_POST['route_name'] ?? '');
        $name = sanitizeInput($name);

        if (empty($name)) {
            $_SESSION['message'] = "Route name is required!";
            $_SESSION['message_type'] = "error";
        } else {
            $sql = "INSERT INTO routes (name) VALUES (?)";
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param("s", $name);

                if ($stmt->execute()) {
                    $_SESSION['message'] = "Route added successfully!";
                    $_SESSION['message_type'] = "success";
                    logSecurityEvent($user_id, 'route_added', "Added route: $name", $conn);
                } else {
                    $_SESSION['message'] = "Error adding route!";
                    $_SESSION['message_type'] = "error";
                }
                $stmt->close();
            } else {
                $_SESSION['message'] = "Error preparing query!";
                $_SESSION['message_type'] = "error";
            }
        }
    }

    // Add Collector
    elseif (isset($_POST['add_collector'])) {
        $name = sanitizeInput(trim($_POST['collector_name'] ?? ''));
        $username = sanitizeInput(trim($_POST['username'] ?? ''));
        $password = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        $phone = sanitizeInput(trim($_POST['phone'] ?? ''));

        if (empty($name) || empty($username) || empty($password)) {
            $_SESSION['message'] = "Name, username and password are required!";
            $_SESSION['message_type'] = "error";
        } elseif (strlen($password) < 6) {
            $_SESSION['message'] = "Password must be at least 6 characters!";
            $_SESSION['message_type'] = "error";
        } elseif ($password !== $confirm_password) {
            $_SESSION['message'] = "Passwords do not match!";
            $_SESSION['message_type'] = "error";
        } else {
            $check_sql = "SELECT id FROM users WHERE username = ?";
            $check_stmt = $conn->prepare($check_sql);
            if (!$check_stmt) {
                $_SESSION['message'] = "Error checking username!";
                $_SESSION['message_type'] = "error";
                header("Location: index.php");
                exit();
            }

            $check_stmt->bind_param("s", $username);
            $check_stmt->execute();
            $check_result = $check_stmt->get_result();

            if ($check_result->num_rows > 0) {
                $_SESSION['message'] = "Username already exists!";
                $_SESSION['message_type'] = "error";
                $check_stmt->close();
            } else {
                $check_stmt->close();

                $password_hash = password_hash($password, PASSWORD_DEFAULT);

                $user_sql = "INSERT INTO users (username, password_hash, role, name, phone, is_active) 
                            VALUES (?, ?, 'collector', ?, ?, 1)";
                $user_stmt = $conn->prepare($user_sql);
                if ($user_stmt) {
                    $user_stmt->bind_param("ssss", $username, $password_hash, $name, $phone);

                    if ($user_stmt->execute()) {
                        $_SESSION['message'] = "Collector added successfully! Username: " . htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
                        $_SESSION['message_type'] = "success";
                        logSecurityEvent($user_id, 'collector_added', "Added collector: $username", $conn);
                    } else {
                        $_SESSION['message'] = "Error adding collector!";
                        $_SESSION['message_type'] = "error";
                    }
                    $user_stmt->close();
                } else {
                    $_SESSION['message'] = "Error preparing query!";
                    $_SESSION['message_type'] = "error";
                }
            }
        }
    }

    // Update collector status
    elseif (isset($_POST['toggle_collector_status'])) {
        $collector_id = intval($_POST['collector_id'] ?? 0);
        $current_status = intval($_POST['current_status'] ?? 0);
        $new_status = $current_status == 1 ? 0 : 1;

        if ($collector_id <= 0) {
            $_SESSION['message'] = "Invalid collector ID!";
            $_SESSION['message_type'] = "error";
        } else {
            $sql = "UPDATE users SET is_active = ? WHERE id = ? AND role = 'collector'";
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param("ii", $new_status, $collector_id);

                if ($stmt->execute()) {
                    $status_text = $new_status == 1 ? 'activated' : 'deactivated';
                    $_SESSION['message'] = "Collector $status_text successfully!";
                    $_SESSION['message_type'] = "success";
                    logSecurityEvent($user_id, 'collector_status_toggled', "Collector ID $collector_id $status_text", $conn);
                } else {
                    $_SESSION['message'] = "Error updating collector status!";
                    $_SESSION['message_type'] = "error";
                }
                $stmt->close();
            } else {
                $_SESSION['message'] = "Error preparing query!";
                $_SESSION['message_type'] = "error";
            }
        }
    }

    
    

    // Add milk sale - MODIFIED to prevent duplicate per day and allow update
    elseif (isset($_POST['add_sale'])) {
        $sale_date = $_POST['sale_date'] ?? date('Y-m-d');
        $qty = floatval($_POST['qty'] ?? 0);

        if ($qty <= 0) {
            $_SESSION['message'] = "Quantity must be greater than 0!";
            $_SESSION['message_type'] = "error";
        } else {
            $sale_price = getSalePrice($conn, $sale_date);

            $check_sql = "SELECT id FROM sales WHERE sale_date = ?";
            $check_stmt = $conn->prepare($check_sql);
            if ($check_stmt) {
                $check_stmt->bind_param("s", $sale_date);
                $check_stmt->execute();
                $check_result = $check_stmt->get_result();

                if ($check_result->num_rows > 0) {
                    $existing = $check_result->fetch_assoc();
                    $sale_id = $existing['id'];

                    $update_sql = "UPDATE sales SET qty = ?, sale_price_per_liter = ?, notes = CONCAT('Updated on ', NOW(), ': Sold ', ?, 'L at KES ', ?, '/L') WHERE id = ?";
                    $update_stmt = $conn->prepare($update_sql);
                    if ($update_stmt) {
                        $update_stmt->bind_param("ddsdi", $qty, $sale_price, $qty, $sale_price, $sale_id);

                        if ($update_stmt->execute()) {
                            $_SESSION['message'] = "Sale for " . date('M j, Y', strtotime($sale_date)) . " updated to " . number_format($qty, 2) . "L at KES " . number_format($sale_price, 2) . "/L!";
                            $_SESSION['message_type'] = "success";
                            logSecurityEvent($user_id, 'sale_updated', "Updated sale for $sale_date: $qty L", $conn);
                        } else {
                            $_SESSION['message'] = "Error updating sale!";
                            $_SESSION['message_type'] = "error";
                        }
                        $update_stmt->close();
                    }
                } else {
                    $insert_sql = "INSERT INTO sales (sale_date, qty, sale_price_per_liter, notes) 
                                   VALUES (?, ?, ?, CONCAT('Sold ', ?, 'L at KES ', ?, '/L'))";
                    $insert_stmt = $conn->prepare($insert_sql);
                    if ($insert_stmt) {
                        $insert_stmt->bind_param("sddds", $sale_date, $qty, $sale_price, $qty, $sale_price);

                        if ($insert_stmt->execute()) {
                            $_SESSION['message'] = "Sale of " . number_format($qty, 2) . "L recorded at KES " . number_format($sale_price, 2) . "/L!";
                            $_SESSION['message_type'] = "success";
                            logSecurityEvent($user_id, 'sale_recorded', "Recorded sale for $sale_date: $qty L", $conn);
                        } else {
                            $_SESSION['message'] = "Error recording sale!";
                            $_SESSION['message_type'] = "error";
                        }
                        $insert_stmt->close();
                    }
                }
                $check_stmt->close();
            } else {
                $_SESSION['message'] = "Error preparing query!";
                $_SESSION['message_type'] = "error";
            }
        }
    }

    // Generate Report with Date Range, Earnings, and Route Filter
    elseif (isset($_POST['generate_report'])) {
        $start_date = $_POST['start_date'] ?? date('Y-m-01');
        $end_date = $_POST['end_date'] ?? date('Y-m-d');
        $report_type = $_POST['report_type'] ?? 'csv';
        $report_content = $_POST['report_content'] ?? 'collections';
        $include_earnings = isset($_POST['include_earnings']);
        $route_id = isset($_POST['report_route_id']) && !empty($_POST['report_route_id']) ? intval($_POST['report_route_id']) : null;

        if (empty($start_date) || empty($end_date)) {
            $_SESSION['message'] = "Please select a date range for the report!";
            $_SESSION['message_type'] = "error";
            header("Location: index.php");
            exit();
        }

        if ($start_date > $end_date) {
            $_SESSION['message'] = "Start date cannot be after end date!";
            $_SESSION['message_type'] = "error";
            header("Location: index.php");
            exit();
        }

        logSecurityEvent($user_id, 'report_generated', "Generated $report_type report from $start_date to $end_date", $conn);

        if ($report_content === 'collections') {
            if ($report_type === 'csv') {
                generateCSVReport($start_date, $end_date, $conn, $include_earnings, $route_id);
            } elseif ($report_type === 'pdf') {
                generatePDFReport($start_date, $end_date, $conn, $include_earnings, $route_id);
            }
        } else {
            if ($report_type === 'csv') {
                generateSalesCSVReport($start_date, $end_date, $conn);
            } elseif ($report_type === 'pdf') {
                generateSalesPDFReport($start_date, $end_date, $conn);
            }
        }
        exit();
    }

    // Delete operations (for routes and collectors only – farmers handled via AJAX)
    elseif (isset($_POST['delete_item'])) {
        $item_type = $_POST['item_type'] ?? '';
        $item_id = intval($_POST['item_id'] ?? 0);

        if ($item_id <= 0 || !in_array($item_type, ['route', 'collector'])) {
            $_SESSION['message'] = "Invalid deletion request!";
            $_SESSION['message_type'] = "error";
            header("Location: index.php");
            exit();
        }

        switch ($item_type) {
            case 'route':
                $check_sql = "SELECT COUNT(*) as count FROM farmers WHERE route_id = ?";
                $check_stmt = $conn->prepare($check_sql);
                if (!$check_stmt) {
                    $_SESSION['message'] = "Error checking route!";
                    $_SESSION['message_type'] = "error";
                    break;
                }

                $check_stmt->bind_param("i", $item_id);
                $check_stmt->execute();
                $result = $check_stmt->get_result()->fetch_assoc();
                $check_stmt->close();

                if ($result['count'] > 0) {
                    $_SESSION['message'] = "Cannot delete route with assigned farmers!";
                    $_SESSION['message_type'] = "error";
                } else {
                    $delete_sql = "DELETE FROM routes WHERE id = ?";
                    $delete_stmt = $conn->prepare($delete_sql);
                    if ($delete_stmt) {
                        $delete_stmt->bind_param("i", $item_id);

                        if ($delete_stmt->execute()) {
                            $_SESSION['message'] = "Route deleted successfully!";
                            $_SESSION['message_type'] = "success";
                            logSecurityEvent($user_id, 'route_deleted', "Deleted route ID: $item_id", $conn);
                        } else {
                            $_SESSION['message'] = "Error deleting route!";
                            $_SESSION['message_type'] = "error";
                        }
                        $delete_stmt->close();
                    } else {
                        $_SESSION['message'] = "Error preparing delete query!";
                        $_SESSION['message_type'] = "error";
                    }
                }
                break;

            case 'collector':
                if (!canDeleteCollector($conn, $item_id)) {
                    $_SESSION['message'] = "Cannot delete collector! Collector has milk collections in the last 3 months.";
                    $_SESSION['message_type'] = "error";
                } else {
                    $check_sql = "SELECT COUNT(*) as count FROM milk_collections WHERE collector_id = ?";
                    $check_stmt = $conn->prepare($check_sql);
                    if (!$check_stmt) {
                        $_SESSION['message'] = "Error checking collector!";
                        $_SESSION['message_type'] = "error";
                        break;
                    }

                    $check_stmt->bind_param("i", $item_id);
                    $check_stmt->execute();
                    $result = $check_stmt->get_result()->fetch_assoc();
                    $check_stmt->close();

                    if ($result['count'] > 0) {
                        $_SESSION['message'] = "Cannot delete collector with existing milk collections!";
                        $_SESSION['message_type'] = "error";
                    } else {
                        $delete_sql = "DELETE FROM users WHERE id = ? AND role = 'collector'";
                        $delete_stmt = $conn->prepare($delete_sql);
                        if ($delete_stmt) {
                            $delete_stmt->bind_param("i", $item_id);

                            if ($delete_stmt->execute()) {
                                if ($delete_stmt->affected_rows > 0) {
                                    $_SESSION['message'] = "Collector deleted successfully!";
                                    $_SESSION['message_type'] = "success";
                                    logSecurityEvent($user_id, 'collector_deleted', "Deleted collector ID: $item_id", $conn);
                                } else {
                                    $_SESSION['message'] = "Collector not found or is not a collector!";
                                    $_SESSION['message_type'] = "error";
                                }
                            } else {
                                $_SESSION['message'] = "Error deleting collector!";
                                $_SESSION['message_type'] = "error";
                            }
                            $delete_stmt->close();
                        } else {
                            $_SESSION['message'] = "Error preparing delete query!";
                            $_SESSION['message_type'] = "error";
                        }
                    }
                }
                break;
        }
    }

    refreshCsrfToken();

    if (isset($_POST['search']) && !empty($_POST['search'])) {
        $search = urlencode(trim($_POST['search']));
        header("Location: index.php?search=" . $search . "&tab=farmers");
    } else if (isset($_POST['search'])) {
        header("Location: index.php?tab=farmers");
    } else {
        header("Location: index.php");
    }
    exit();
}

// Handle GET requests for viewing profiles
$view_farmer_id = isset($_GET['view_farmer']) ? intval($_GET['view_farmer']) : 0;
$view_collector_id = isset($_GET['view_collector']) ? intval($_GET['view_collector']) : 0;

// Handle search query - preserve search when switching tabs
$search_query = isset($_GET['search']) ? sanitizeInput(trim($_GET['search'])) : '';
if (isset($_POST['search'])) {
    $search_query = sanitizeInput(trim($_POST['search']));
}

// Get current active tab from URL
$current_tab = isset($_GET['tab']) ? sanitizeInput($_GET['tab']) : 'dashboard';

// Pagination settings
$records_per_page = 50;
$current_page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($current_page < 1) $current_page = 1;
$offset = ($current_page - 1) * $records_per_page;

// Get today's date
$today = date('Y-m-d');
$current_month = date('Y-m');
$first_day_of_month = date('Y-m-01');

// Calculate today's farmer earnings
$today_earnings = calculateTodayEarnings($conn);
$month_earnings = calculateMonthEarnings($conn);

// Calculate revenue - Now shows negative values (safely cast to float)
$today_revenue = (float)calculateTodayRevenue($conn);
$month_revenue = (float)calculateMonthRevenue($conn);

// Get routes
$routes_sql = "SELECT * FROM routes ORDER BY name";
$routes_result = $conn->query($routes_sql);
$routes = [];
if ($routes_result) {
    while ($row = $routes_result->fetch_assoc()) {
        $routes[] = $row;
    }
    $routes_result->free();
}

// Get current milk prices (all active)
$prices_sql = "SELECT mp.*, r.name as route_name 
               FROM milk_prices mp 
               LEFT JOIN routes r ON mp.route_id = r.id 
               WHERE mp.is_active = 1 
               ORDER BY mp.route_id IS NULL, r.name";
$prices_result = $conn->query($prices_sql);
$milk_prices = [];
if ($prices_result) {
    while ($row = $prices_result->fetch_assoc()) {
        $milk_prices[] = $row;
    }
    $prices_result->free();
}

// Filter active milk prices to show only the two most recent per route
$filtered_prices = [];
$route_prices = [];
foreach ($milk_prices as $price) {
    $route_key = $price['route_id'] === null ? 'default' : $price['route_id'];
    $route_prices[$route_key][] = $price;
}
foreach ($route_prices as $prices) {
    usort($prices, function ($a, $b) {
        return strtotime($b['effective_date']) - strtotime($a['effective_date']);
    });
    $filtered_prices = array_merge($filtered_prices, array_slice($prices, 0, 2));
}
usort($filtered_prices, function ($a, $b) {
    if ($a['route_id'] === null && $b['route_id'] !== null) return -1;
    if ($a['route_id'] !== null && $b['route_id'] === null) return 1;
    return strcmp($a['route_name'] ?? '', $b['route_name'] ?? '');
});
$milk_prices = $filtered_prices;

// Get current sale price
$sale_price = getSalePrice($conn);

// Get farmers list with prepared statements - WITH current month debt
if (!empty($search_query)) {
    $count_sql = "SELECT COUNT(*) as total FROM farmers f 
                 LEFT JOIN routes r ON f.route_id = r.id 
                 WHERE f.name LIKE ? OR f.farmer_id LIKE ? OR f.phone LIKE ? OR f.national_id LIKE ?";
    $count_stmt = $conn->prepare($count_sql);
    if (!$count_stmt) {
        $_SESSION['message'] = "Error preparing count query!";
        $_SESSION['message_type'] = "error";
        $total_farmers_count = 0;
    } else {
        $search_param = "%{$search_query}%";
        $count_stmt->bind_param("ssss", $search_param, $search_param, $search_param, $search_param);
        $count_stmt->execute();
        $count_result = $count_stmt->get_result()->fetch_assoc();
        $total_farmers_count = $count_result['total'] ?? 0;
        $count_stmt->close();
    }

    $farmers_list_sql = "SELECT f.*, r.name as route_name FROM farmers f 
                         LEFT JOIN routes r ON f.route_id = r.id 
                         WHERE f.name LIKE ? OR f.farmer_id LIKE ? OR f.phone LIKE ? OR f.national_id LIKE ?
                         ORDER BY f.name 
                         LIMIT ? OFFSET ?";
    $farmers_stmt = $conn->prepare($farmers_list_sql);
    if (!$farmers_stmt) {
        $_SESSION['message'] = "Error preparing farmers query!";
        $_SESSION['message_type'] = "error";
        $farmers_list = [];
    } else {
        $search_param = "%{$search_query}%";
        $farmers_stmt->bind_param("ssssii", $search_param, $search_param, $search_param, $search_param, $records_per_page, $offset);
        $farmers_stmt->execute();
        $farmers_list_result = $farmers_stmt->get_result();
        $farmers_list = [];
        if ($farmers_list_result) {
            while ($row = $farmers_list_result->fetch_assoc()) {
                $row['current_month_debt'] = getFarmerCurrentMonthDebt($conn, $row['id']);
                $farmers_list[] = $row;
            }
            $farmers_list_result->free();
        }
        $farmers_stmt->close();
    }
} else {
    $count_sql = "SELECT COUNT(*) as total FROM farmers";
    $count_stmt = $conn->prepare($count_sql);
    if (!$count_stmt) {
        $total_farmers_count = 0;
    } else {
        $count_stmt->execute();
        $count_result = $count_stmt->get_result()->fetch_assoc();
        $total_farmers_count = $count_result['total'] ?? 0;
        $count_stmt->close();
    }

    $farmers_list_sql = "SELECT f.*, r.name as route_name FROM farmers f 
                         LEFT JOIN routes r ON f.route_id = r.id 
                         ORDER BY f.name 
                         LIMIT ? OFFSET ?";
    $farmers_stmt = $conn->prepare($farmers_list_sql);
    if (!$farmers_stmt) {
        $farmers_list = [];
    } else {
        $farmers_stmt->bind_param("ii", $records_per_page, $offset);
        $farmers_stmt->execute();
        $farmers_list_result = $farmers_stmt->get_result();
        $farmers_list = [];
        if ($farmers_list_result) {
            while ($row = $farmers_list_result->fetch_assoc()) {
                $row['current_month_debt'] = getFarmerCurrentMonthDebt($conn, $row['id']);
                $farmers_list[] = $row;
            }
            $farmers_list_result->free();
        }
        $farmers_stmt->close();
    }
}

$total_pages = ceil($total_farmers_count / $records_per_page);

// Get collectors list
// Get collectors list (collectors and the admin account)
$collectors_sql = "SELECT id, username, name, phone, created_at, is_active, role
                   FROM users
                   WHERE role IN ('collector', 'admin')
                   ORDER BY (role = 'admin') DESC, name";
$collectors_stmt = $conn->prepare($collectors_sql);
$collectors = [];
if ($collectors_stmt) {
    $collectors_stmt->execute();
    $collectors_result = $collectors_stmt->get_result();
    if ($collectors_result) {
        while ($row = $collectors_result->fetch_assoc()) {
            $collectors[] = $row;
        }
        $collectors_result->free();
    }
    $collectors_stmt->close();
}

// Get sales list
$sales_sql = "SELECT * FROM sales 
              WHERE DATE_FORMAT(sale_date, '%Y-%m') = ?
              ORDER BY sale_date DESC 
              LIMIT 20";
$sales_stmt = $conn->prepare($sales_sql);
$sales_list = [];
if ($sales_stmt) {
    $sales_stmt->bind_param("s", $current_month);
    $sales_stmt->execute();
    $sales_result = $sales_stmt->get_result();
    if ($sales_result) {
        while ($row = $sales_result->fetch_assoc()) {
            $sales_list[] = $row;
        }
        $sales_result->free();
    }
    $sales_stmt->close();
}

// Today's summary
$today_summary_sql = "SELECT
                      DATE(collection_date) as collection_day,
                      collector_id,
                      u.name as collector_name,
                      COALESCE(SUM(mc.qty), 0) as total_collection,
                      COUNT(DISTINCT farmer_id) as farmers_count
                      FROM milk_collections mc
                      JOIN users u ON mc.collector_id = u.id
                      WHERE u.role IN ('collector', 'admin')
                      AND DATE(mc.collection_date) = ?
                      GROUP BY DATE(mc.collection_date), mc.collector_id, u.name
                      ORDER BY total_collection DESC";
$today_summary_stmt = $conn->prepare($today_summary_sql);
$today_summary = [];
if ($today_summary_stmt) {
    $today_summary_stmt->bind_param("s", $today);
    $today_summary_stmt->execute();
    $today_summary_result = $today_summary_stmt->get_result();
    if ($today_summary_result) {
        while ($row = $today_summary_result->fetch_assoc()) {
            $today_summary[] = $row;
        }
        $today_summary_result->free();
    }
    $today_summary_stmt->close();
}

// Get farmer profile
$farmer_profile = null;
$milk_history = null;
$debt_transactions = null;
$current_debt = 0;
$current_month_debt = 0;
$total_debt_all_time = 0;
if ($view_farmer_id > 0) {
    $farmer_sql = "SELECT f.*, r.name as route_name FROM farmers f 
                   LEFT JOIN routes r ON f.route_id = r.id 
                   WHERE f.id = ?";
    $farmer_stmt = $conn->prepare($farmer_sql);
    if ($farmer_stmt) {
        $farmer_stmt->bind_param("i", $view_farmer_id);
        $farmer_stmt->execute();
        $farmer_result = $farmer_stmt->get_result();
        if ($farmer_result) {
            $farmer_profile = $farmer_result->fetch_assoc();
            $total_debt_all_time = $farmer_profile['account_balance'] ?? 0;

            $current_debt = getFarmerDebtInRange($conn, $view_farmer_id, $first_day_of_month, $today);
            $current_month_debt = $current_debt;

            if ($farmer_profile) {
                $thirty_days_ago = date('Y-m-d', strtotime('-30 days'));
                $today_for_history = date('Y-m-d');
                $milk_sql = "SELECT mc.*, u.name as collector_name 
                            FROM milk_collections mc 
                            LEFT JOIN users u ON mc.collector_id = u.id
                            WHERE mc.farmer_id = ? 
                            AND mc.collection_date BETWEEN ? AND ?
                            ORDER BY mc.collection_date DESC";
                $milk_stmt = $conn->prepare($milk_sql);
                if ($milk_stmt) {
                    $milk_stmt->bind_param("iss", $view_farmer_id, $thirty_days_ago, $today_for_history);
                    $milk_stmt->execute();
                    $milk_history = $milk_stmt->get_result();
                }
                $thirty_days_ago = date('Y-m-d', strtotime('-30 days'));
                $today_date = date('Y-m-d');
                $debt_sql = "SELECT * FROM farmer_debt_transactions 
                                    WHERE farmer_id = ? 
                                    AND transaction_date BETWEEN ? AND ? 
                                    ORDER BY transaction_date DESC, created_at DESC";
                $debt_stmt = $conn->prepare($debt_sql);
                if ($debt_stmt) {
                    $debt_stmt->bind_param("iss", $view_farmer_id, $thirty_days_ago, $today_date);
                    $debt_stmt->execute();
                    $debt_transactions = $debt_stmt->get_result();
                }
            }
        }
        $farmer_stmt->close();
    }
}// Get collector profile (collectors and the admin account)
$collector_profile = null;
$collector_daily_history = null;
if ($view_collector_id > 0) {
    $collector_sql = "SELECT id, username, name, phone, created_at, is_active, role
                      FROM users
                      WHERE id = ? AND role IN ('collector', 'admin')";
    $collector_stmt = $conn->prepare($collector_sql);

    if ($collector_stmt) {
        $collector_stmt->bind_param("i", $view_collector_id);
        $collector_stmt->execute();
        $collector_result = $collector_stmt->get_result();
        if ($collector_result) {
            $collector_profile = $collector_result->fetch_assoc();
        }
        $collector_stmt->close();
    }

    $collector_daily_sql = "SELECT
                                DATE(collection_date) AS collection_day,
                                SUM(qty) AS daily_total,
                                COUNT(DISTINCT farmer_id) AS farmers_count
                            FROM milk_collections
                            WHERE collector_id = ?
                            AND DATE_FORMAT(collection_date, '%Y-%m') = ?
                            GROUP BY DATE(collection_date)
                            ORDER BY collection_day DESC";
    $collector_daily_stmt = $conn->prepare($collector_daily_sql);

    if ($collector_daily_stmt) {
        $collector_daily_stmt->bind_param("is", $view_collector_id, $current_month);
        $collector_daily_stmt->execute();
        $collector_daily_history = $collector_daily_stmt->get_result();
        $collector_daily_stmt->close();
    }
}

$first_day_of_month = date('Y-m-01');
$last_day_of_month = date('Y-m-t');

$total_debt_farmers_count = 0;
$debt_count_sql = "SELECT COUNT(DISTINCT f.id) as total
                   FROM farmers f
                   INNER JOIN farmer_debt_transactions fdt 
                       ON f.id = fdt.farmer_id 
                       AND fdt.transaction_type = 'debt'
                       AND fdt.transaction_date BETWEEN ? AND ?";
$debt_count_stmt = $conn->prepare($debt_count_sql);
if ($debt_count_stmt) {
    $debt_count_stmt->bind_param("ss", $first_day_of_month, $last_day_of_month);
    $debt_count_stmt->execute();
    $debt_count_result = $debt_count_stmt->get_result()->fetch_assoc();
    $total_debt_farmers_count = $debt_count_result['total'] ?? 0;
    $debt_count_stmt->close();
}

$debt_farmers = [];
$debt_search = isset($_GET['debt_search']) ? sanitizeInput(trim($_GET['debt_search'])) : '';
if ($current_tab == 'debts') {
    $debt_sql = "SELECT f.id, f.name, f.farmer_id, f.phone,
                        COALESCE(SUM(fdt.amount), 0) as debt_amount
                 FROM farmers f
                 LEFT JOIN farmer_debt_transactions fdt 
                     ON f.id = fdt.farmer_id 
                     AND fdt.transaction_type = 'debt'
                     AND fdt.transaction_date BETWEEN ? AND ?
                 GROUP BY f.id
                 HAVING debt_amount > 0
                 ORDER BY debt_amount DESC";

    $debt_stmt = $conn->prepare($debt_sql);
    if ($debt_stmt) {
        $debt_stmt->bind_param("ss", $first_day_of_month, $last_day_of_month);
        $debt_stmt->execute();
        $debt_result = $debt_stmt->get_result();

        $all_debt_farmers = [];
        while ($row = $debt_result->fetch_assoc()) {
            $all_debt_farmers[] = $row;
        }
        $debt_stmt->close();

        if (!empty($debt_search)) {
            foreach ($all_debt_farmers as $farmer) {
                if (
                    stripos($farmer['name'], $debt_search) !== false ||
                    stripos($farmer['farmer_id'], $debt_search) !== false ||
                    stripos($farmer['phone'], $debt_search) !== false
                ) {
                    $debt_farmers[] = $farmer;
                }
            }
        } else {
            $debt_farmers = $all_debt_farmers;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <link rel="icon" type="image/png" href="favicon.ico/ICON SG.png">
    <title>Admin Dashboard - Milk Collection System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/styles.css">
    <script src="https://unpkg.com/lucide@latest"></script>
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="#0f766e">
    <!-- For iPhone / Safari Home Screen icon -->
    <link rel="apple-touch-icon" href="/icons/icon-192.png">

</head>

<body>
    <!-- Mobile Bottom Navigation -->
    <nav class="mobile-nav">
        <a href="#dashboard" class="mobile-nav-item <?php echo $current_tab == 'dashboard' ? 'active' : ''; ?>"
            onclick="switchTab('dashboardTab', this, 'dashboard')">
            <i class="fas fa-tachometer-alt mobile-nav-icon"></i>
            <span class="mobile-nav-label">Dashboard</span>
        </a>
        <a href="#farmers" class="mobile-nav-item <?php echo $current_tab == 'farmers' ? 'active' : ''; ?>"
            onclick="switchTab('farmersTab', this, 'farmers')">
            <i class="fas fa-users mobile-nav-icon"></i>
            <span class="mobile-nav-label">Farmers</span>
            <?php if ($total_farmers_count > 0): ?>
            <span class="mobile-nav-badge"><?php echo min(99, $total_farmers_count); ?></span>
            <?php endif; ?>
        </a>
        <a href="#debts" class="mobile-nav-item <?php echo $current_tab == 'debts' ? 'active' : ''; ?>"
            onclick="switchTab('debtsTab', this, 'debts')">
            <i class="fas fa-hand-holding-usd mobile-nav-icon"></i>
            <span class="mobile-nav-label">Debts</span>
            <?php if ($total_debt_farmers_count > 0): ?>
            <span class="mobile-nav-badge"><?php echo min(99, $total_debt_farmers_count); ?></span>
            <?php endif; ?>
        </a>
        <a href="#pricing" class="mobile-nav-item <?php echo $current_tab == 'pricing' ? 'active' : ''; ?>"
            onclick="switchTab('pricingTab', this, 'pricing')">
            <i class="fas fa-tags mobile-nav-icon"></i>
            <span class="mobile-nav-label">Pricing</span>
        </a>
        <a href="#collectors" class="mobile-nav-item <?php echo $current_tab == 'collectors' ? 'active' : ''; ?>"
            onclick="switchTab('collectorsTab', this, 'collectors')">
            <i class="fas fa-user-tie mobile-nav-icon"></i>
            <span class="mobile-nav-label">Collectors</span>
            <?php if (count($collectors) > 0): ?>
            <span class="mobile-nav-badge"><?php echo min(99, count($collectors)); ?></span>
            <?php endif; ?>
        </a>
        <a href="#routes" class="mobile-nav-item <?php echo $current_tab == 'routes' ? 'active' : ''; ?>"
            onclick="switchTab('routesTab', this, 'routes')">
            <i class="fas fa-route mobile-nav-icon"></i>
            <span class="mobile-nav-label">Routes</span>
        </a>
        <a href="#sales" class="mobile-nav-item <?php echo $current_tab == 'sales' ? 'active' : ''; ?>"
            onclick="switchTab('salesTab', this, 'sales')">
            <i class="fas fa-industry mobile-nav-icon"></i>
            <span class="mobile-nav-label">Sales</span>
        </a>

    </nav>

    <div class="container">
        <?php if ($farmer_profile): ?>
        <!-- ========== FARMER PROFILE VIEW ========== -->
        <button class="back-btn"
            onclick="window.location.href='index.php?tab=farmers<?php echo !empty($search_query) ? '&search=' . urlencode($search_query) : ''; ?>'">
            <i class="fas fa-arrow-left"></i> Back to Farmers
        </button>

        <div class="card">
            <div class="profile-header">
                <div class="profile-avatar">
                    <?php echo strtoupper(substr($farmer_profile['name'], 0, 1)); ?>
                </div>
                <div class="profile-info">
                    <h3><?php echo htmlspecialchars($farmer_profile['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                    <p>
                        <i class="fas fa-id-card"></i> ID:
                        <?php echo htmlspecialchars($farmer_profile['farmer_id'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($farmer_profile['national_id']): ?>
                        | <i class="fas fa-id-card"></i> National ID:
                        <?php echo htmlspecialchars($farmer_profile['national_id'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <div class="collection-summary">
                <div class="summary-box summary-today">
                    <h4><i class="fas fa-calendar-day"></i> Today's Collection</h4>
                    <div class="value" id="todayFarmerMilk">
                        <?php
                            $today_milk_sql = "SELECT SUM(qty) as total FROM milk_collections 
                                              WHERE farmer_id = ? AND collection_date = ?";
                            $today_milk_stmt = $conn->prepare($today_milk_sql);
                            $today_total = 0;
                            if ($today_milk_stmt) {
                                $today_milk_stmt->bind_param("is", $view_farmer_id, $today);
                                $today_milk_stmt->execute();
                                $today_milk_result = $today_milk_stmt->get_result()->fetch_assoc();
                                $today_total = $today_milk_result['total'] ?? 0;
                                $today_milk_stmt->close();
                                echo number_format($today_total, 2);
                            } else {
                                echo "0.00";
                            }
                            ?>
                    </div>
                    <div class="unit">Liters</div>
                </div>

                <div class="summary-box summary-month">
                    <h4><i class="fas fa-calendar-alt"></i> Current Month Collection</h4>
                    <div class="value" id="monthFarmerMilk">
                        <?php
                            $month_milk_sql = "SELECT SUM(qty) as total, COUNT(*) as collections 
                                              FROM milk_collections 
                                              WHERE farmer_id = ? 
                                              AND DATE_FORMAT(collection_date, '%Y-%m') = ?";
                            $month_milk_stmt = $conn->prepare($month_milk_sql);
                            $month_total = 0;
                            $month_collections = 0;
                            if ($month_milk_stmt) {
                                $month_milk_stmt->bind_param("is", $view_farmer_id, $current_month);
                                $month_milk_stmt->execute();
                                $month_milk_result = $month_milk_stmt->get_result()->fetch_assoc();
                                $month_total = $month_milk_result['total'] ?? 0;
                                $month_collections = $month_milk_result['collections'] ?? 0;
                                $month_milk_stmt->close();
                                echo number_format($month_total, 2);
                            } else {
                                echo "0.00";
                            }
                            ?>
                    </div>
                    <div class="unit">Liters (<?php echo $month_collections; ?> collections)</div>
                </div>

                <div class="summary-box" style="border-top-color: #FF9800;">
                    <h4><i class="fas fa-money-bill-wave"></i> Month Earnings</h4>
                    <div class="value" id="monthFarmerEarnings">
                        <?php
                            $total_earnings = 0;
                            $month_milk_sql = "SELECT mc.qty, mc.collection_date 
                                             FROM milk_collections mc 
                                             WHERE mc.farmer_id = ? 
                                             AND DATE_FORMAT(mc.collection_date, '%Y-%m') = ?";
                            $month_milk_stmt = $conn->prepare($month_milk_sql);
                            if ($month_milk_stmt) {
                                $month_milk_stmt->bind_param("is", $view_farmer_id, $current_month);
                                $month_milk_stmt->execute();
                                $month_milk_result = $month_milk_stmt->get_result();
                                while ($row = $month_milk_result->fetch_assoc()) {
                                    $price = getMilkPrice($conn, $farmer_profile['route_id'], $row['collection_date']);
                                    $total_earnings += $row['qty'] * $price;
                                }
                                $month_milk_stmt->close();
                            }
                            echo 'KES ' . number_format($total_earnings, 2);
                            ?>
                    </div>
                    <div class="unit">
                        <?php echo number_format($month_total, 2); ?>L
                    </div>
                </div>

                <div class="summary-box" style="border-top-color: #9C27B0;">
                    <h4><i class="fas fa-chart-line"></i> Net Payable (Earnings - Month Debt)</h4>
                    <div class="value" id="netPayable">
                        <?php
                            $net = $total_earnings - $current_month_debt;
                            echo 'KES ' . number_format($net, 2);
                            ?>
                    </div>
                    <div class="unit">
                        <?php if ($net < 0): ?>
                        <span class="status-badge status-inactive">Farmer owes you</span>
                        <?php else: ?>
                        <span class="status-badge status-active">Payable to farmer</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="profile-details">
                <div class="detail-item">
                    <label><i class="fas fa-route"></i> Route</label>
                    <span><?php echo htmlspecialchars($farmer_profile['route_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="detail-item">
                    <label><i class="fas fa-phone"></i> Phone Number</label>
                    <span><?php echo htmlspecialchars($farmer_profile['phone'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="detail-item">
                    <label><i class="fas fa-history"></i> Average per Day</label>
                    <span id="farmerAverage">
                        <?php
                            if ($month_collections > 0) {
                                $avg = $month_total / $month_collections;
                                echo number_format($avg, 2) . ' L';
                            } else {
                                echo '0.00 L';
                            }
                            ?>
                    </span>
                </div>
                <div class="detail-item">
                    <label><i class="fas fa-hand-holding-usd"></i> Current Month Debt</label>
                    <span id="totalOutstandingDebt"
                        class="status-badge <?php echo $current_debt > 0 ? 'status-warning' : 'status-active'; ?>">
                        KES <?php echo number_format($current_debt, 2); ?>
                    </span>
                </div>
            </div>

            <!-- Debt Management (Only Add Debt) -->
            <div class="card-header" style="margin-top: 20px;">
                <div class="card-title">
                    <i class="fas fa-hand-holding-usd"></i> Debt Management
                </div>
                <div>
                    <button class="btn btn-warning" onclick="openDebtModalGlobal(<?php echo $farmer_profile['id']; ?>)"
                        style="background-color: #FF9800; color: white;">
                        <i class="fas fa-plus-circle"></i> Add Debt
                    </button>
                </div>
            </div>

            <!-- Debt Transactions Table -->
            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-list-alt"></i> Debt Transaction History
                </div>
            </div>
            <div class="data-table-container" id="debtTransactionsContainer">
                <?php if ($debt_transactions && $debt_transactions->num_rows > 0): ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Amount (KES)</th>
                            <th>Reason</th>
                        </tr>
                    </thead>
                    <tbody id="debtTransactionsBody">
                        <?php while ($trans = $debt_transactions->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo date('M j, Y', strtotime($trans['transaction_date'])); ?></td>
                            <td>
                                <?php if ($trans['transaction_type'] == 'debt'): ?>
                                <span class="status-badge status-warning"><i class="fas fa-arrow-up"></i> Debt
                                    Added</span>
                                <?php else: ?>
                                <span class="status-badge status-success"><i class="fas fa-arrow-down"></i>
                                    Repayment</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo number_format($trans['amount'], 2); ?></td>
                            <td><?php echo htmlspecialchars($trans['reason'], ENT_QUOTES, 'UTF-8'); ?></td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <div class="empty-state">
                    <div class="icon">💰</div>
                    <h3>No Debt Transactions</h3>
                    <p>This farmer has no debt records for the last 30 days yet.</p>
                </div>
                <?php endif; ?>
            </div>

            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-history"></i> Recent Collections (Last 30 Days)
                    <span class="current-month-tag">
                        <i class="fas fa-calendar-alt"></i>
                        <?php
                            $thirty_days_ago = date('Y-m-d', strtotime('-30 days'));
                            echo date('M j', strtotime($thirty_days_ago)) . ' - ' . date('M j, Y');
                            ?>
                    </span>
                    <span class="live-indicator">LIVE</span>
                </div>
            </div>

            <div class="data-table-container">
                <div id="farmerHistoryTable">
                    <?php if ($milk_history && $milk_history->num_rows > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Quantity (L)</th>
                                <th>Collector</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($collection = $milk_history->fetch_assoc()): ?>
                            <tr>
                                <td>
                                    <?php
                                                $collection_date = strtotime($collection['collection_date']);
                                                if (date('Y-m-d', $collection_date) == $today) {
                                                    echo '<strong>Today</strong> (' . date('M j', $collection_date) . ')';
                                                } else {
                                                    echo date('M j, Y', $collection_date);
                                                }
                                                ?>
                                </td>
                                <td><strong><?php echo number_format($collection['qty'], 2); ?> L</strong></td>
                                <td><?php echo htmlspecialchars($collection['collector_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                    <?php else: ?>
                    <div class="empty-state">
                        <div class="icon">🥛</div>
                        <h3>No Collection Records in Last 30 Days</h3>
                        <p>No milk collection records found for this farmer in the last 30 days.</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Live update for farmer stats (unchanged) -->
        <script>
        let lastFarmerUpdate = Date.now();
        let farmerRetryDelay = 60000;
        let farmerInterval;

        function updateFarmerLiveData() {
            if (document.hidden) return;
            const farmerId = <?php echo $view_farmer_id; ?>;
            const currentMonth = '<?php echo $current_month; ?>';
            fetch(`live_updates.php?action=get_farmer_data&farmer_id=${farmerId}&month=${currentMonth}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        if (data.today_milk != document.getElementById('todayFarmerMilk').innerText) {
                            document.getElementById('todayFarmerMilk').innerText = data.today_milk;
                            document.getElementById('todayFarmerMilk').parentElement.classList.add('pulse');
                            setTimeout(() => {
                                document.getElementById('todayFarmerMilk').parentElement.classList
                                    .remove(
                                        'pulse');
                            }, 1000);
                        }
                        if (data.month_milk != document.getElementById('monthFarmerMilk').innerText) {
                            document.getElementById('monthFarmerMilk').innerText = data.month_milk;
                            document.getElementById('monthFarmerMilk').parentElement.classList.add('pulse');
                            setTimeout(() => {
                                document.getElementById('monthFarmerMilk').parentElement.classList
                                    .remove(
                                        'pulse');
                            }, 1000);
                        }
                        if (data.average != document.getElementById('farmerAverage').innerText.replace(' L',
                                '')) {
                            document.getElementById('farmerAverage').innerText = data.average + ' L';
                        }
                        farmerRetryDelay = 60000;
                    }
                })
                .catch(error => {
                    console.error('Error fetching farmer data:', error);
                    clearInterval(farmerInterval);
                    farmerRetryDelay = Math.min(farmerRetryDelay * 2, 300000);
                    farmerInterval = setInterval(updateFarmerLiveData, farmerRetryDelay);
                });
        }
        farmerInterval = setInterval(updateFarmerLiveData, farmerRetryDelay);
        window.addEventListener('beforeunload', function() {
            clearInterval(farmerInterval);
        });
        </script>

        <?php elseif ($collector_profile): ?>
        <!-- ========== COLLECTOR PROFILE VIEW ========== -->
        <button class="back-btn" onclick="window.location.href='index.php?tab=collectors'">
            <i class="fas fa-arrow-left"></i> Back to Collectors
        </button>

        <div class="card">
            <div class="profile-header">
                <div class="profile-avatar">
                    <?php echo strtoupper(substr($collector_profile['name'] ?? 'C', 0, 1)); ?>
                </div>
                <div class="profile-info">
                    <h3><?php echo htmlspecialchars($collector_profile['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?>
                    </h3>
                    <p><i class="fas fa-user"></i> Username:
                        <?php echo htmlspecialchars($collector_profile['username'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                    </p>
                </div>
            </div>

            <div class="collection-summary">
                <div class="summary-box summary-today">
                    <h4><i class="fas fa-calendar-day"></i> Today's Collection</h4>
                    <div class="value" id="todayCollectorMilk">
                        <?php
                            $today_sql = "SELECT SUM(qty) as total 
                                         FROM milk_collections 
                                         WHERE collector_id = ? AND collection_date = ?";
                            $today_stmt = $conn->prepare($today_sql);
                            $today_total = 0;
                            if ($today_stmt) {
                                $today_stmt->bind_param("is", $view_collector_id, $today);
                                $today_stmt->execute();
                                $today_result = $today_stmt->get_result()->fetch_assoc();
                                $today_total = $today_result['total'] ?? 0;
                                $today_stmt->close();
                                echo number_format($today_total, 2);
                            } else {
                                echo "0.00";
                            }
                            ?>
                    </div>
                    <div class="unit">Liters</div>
                </div>

                <div class="summary-box summary-month">
                    <h4><i class="fas fa-calendar-alt"></i> Current Month Collection</h4>
                    <div class="value" id="monthCollectorMilk">
                        <?php
                            $month_sql = "SELECT SUM(qty) as total, COUNT(*) as collections 
                                         FROM milk_collections 
                                         WHERE collector_id = ? 
                                         AND DATE_FORMAT(collection_date, '%Y-%m') = ?";
                            $month_stmt = $conn->prepare($month_sql);
                            $month_total = 0;
                            $month_collections = 0;
                            if ($month_stmt) {
                                $month_stmt->bind_param("is", $view_collector_id, $current_month);
                                $month_stmt->execute();
                                $month_result = $month_stmt->get_result()->fetch_assoc();
                                $month_total = $month_result['total'] ?? 0;
                                $month_collections = $month_result['collections'] ?? 0;
                                $month_stmt->close();
                                echo number_format($month_total, 2);
                            } else {
                                echo "0.00";
                            }
                            ?>
                    </div>
                    <div class="unit">Liters (<?php echo $month_collections; ?> collections)</div>
                </div>
            </div>

            <div class="profile-details">
                <div class="detail-item">
                    <label><i class="fas fa-user"></i> Username</label>
                    <span><?php echo htmlspecialchars($collector_profile['username'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span>
                </div>

                <div class="detail-item">
                    <label><i class="fas fa-circle"></i> Status</label>
                    <span>
                        <?php if ($collector_profile['is_active'] == 1): ?>
                        <span class="status-badge status-active"><i class="fas fa-check-circle"></i> Active</span>
                        <?php else: ?>
                        <span class="status-badge status-inactive"><i class="fas fa-times-circle"></i>
                            Inactive</span>
                        <?php endif; ?>
                    </span>
                </div>

                <div class="detail-item">
                    <label><i class="fas fa-phone"></i> Phone</label>
                    <span><?php echo htmlspecialchars($collector_profile['phone'] ?? 'Not provided', ENT_QUOTES, 'UTF-8'); ?></span>
                </div>

                <div class="detail-item">
                    <label><i class="fas fa-calendar-alt"></i> Registered Date</label>
                    <span><?php echo date('M j, Y', strtotime($collector_profile['created_at'])); ?></span>
                </div>
            </div>

            <div class="card-header">
                <div class="card-title">
                    <i class="fas fa-history"></i> Current Month Collections - Daily Totals
                    <span class="current-month-tag">
                        <i class="fas fa-calendar-alt"></i> <?php echo date('F Y'); ?>
                    </span>
                    <span class="live-indicator">LIVE</span>
                </div>
            </div>

            <div class="data-table-container">
                <div id="collectorHistoryTable">
                    <?php if ($collector_daily_history && $collector_daily_history->num_rows > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Daily Total (L)</th>
                                <th>Farmers Collected</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($daily = $collector_daily_history->fetch_assoc()): ?>
                            <tr>
                                <td>
                                    <?php
                                                $collection_date = strtotime($daily['collection_day']);
                                                if (date('Y-m-d', $collection_date) == $today) {
                                                    echo '<strong>Today</strong> (' . date('M j', $collection_date) . ')';
                                                } else {
                                                    echo date('M j, Y', $collection_date);
                                                }
                                                ?>
                                </td>
                                <td><strong><?php echo number_format($daily['daily_total'], 2); ?> L</strong></td>
                                <td><?php echo $daily['farmers_count']; ?> farmers</span></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                    <?php else: ?>
                    <div class="empty-state">
                        <div class="icon">📊</div>
                        <h3>No Collection Records This Month</h3>
                        <p>No collection records found for this collector in <?php echo date('F Y'); ?></p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <script>
        let lastCollectorUpdate = Date.now();
        let collectorRetryDelay = 60000;
        let collectorInterval;
        let collectorNotificationShown = false;

        function updateCollectorLiveData() {
            if (document.hidden) return;
            const collectorId = <?php echo $view_collector_id; ?>;
            const currentMonth = '<?php echo $current_month; ?>';
            fetch(`live_updates.php?action=get_collector_data&collector_id=${collectorId}&month=${currentMonth}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        if (data.today_milk != document.getElementById('todayCollectorMilk').innerText) {
                            document.getElementById('todayCollectorMilk').innerText = data.today_milk;
                            document.getElementById('todayCollectorMilk').parentElement.classList.add('pulse');
                            setTimeout(() => {
                                document.getElementById('todayCollectorMilk').parentElement.classList
                                    .remove('pulse');
                            }, 1000);
                        }
                        if (data.month_milk != document.getElementById('monthCollectorMilk').innerText) {
                            document.getElementById('monthCollectorMilk').innerText = data.month_milk;
                            document.getElementById('monthCollectorMilk').parentElement.classList.add('pulse');
                            setTimeout(() => {
                                document.getElementById('monthCollectorMilk').parentElement.classList
                                    .remove('pulse');
                            }, 1000);
                        }
                        if (data.last_update > lastCollectorUpdate) {
                            lastCollectorUpdate = data.last_update;
                            if (data.html && data.needs_html) {
                                document.getElementById('collectorHistoryTable').innerHTML = data.html;
                                if (!collectorNotificationShown && data.has_new_collection) {
                                    showNotification('New collection recorded by collector!');
                                    collectorNotificationShown = true;
                                    setTimeout(() => {
                                        collectorNotificationShown = false;
                                    }, 60000);
                                }
                            }
                        }
                        collectorRetryDelay = 60000;
                    }
                })
                .catch(error => {
                    console.error('Error fetching collector data:', error);
                    clearInterval(collectorInterval);
                    collectorRetryDelay = Math.min(collectorRetryDelay * 2, 300000);
                    collectorInterval = setInterval(updateCollectorLiveData, collectorRetryDelay);
                });
        }
        collectorInterval = setInterval(updateCollectorLiveData, collectorRetryDelay);
        window.addEventListener('beforeunload', function() {
            clearInterval(collectorInterval);
        });
        </script>

        <?php else: ?>
        <!-- ========== REGULAR ADMIN DASHBOARD (only shown when no profile view) ========== -->
        <div class="admin-header">
            <div class="header-content">
                <h1><i class="fas fa-tachometer-alt"></i> Admin Dashboard</h1>
                <p>Milk Collection System Management <span class="live-indicator">LIVE</span></p>
            </div>
            <div class="admin-actions">
                <button class="action-btn" onclick="openModal('downloadReportModal')">
                    <i class="fas fa-chart-bar"></i> Reports
                </button>
                <a href="sms_dashboard.php" class="action-btn"
                    style="text-decoration: none; display: inline-flex; align-items: center; gap: 8px;">
                    <i class="fas fa-sms"></i> SMS
                </a>
                <button class="action-btn" onclick="openModal('addSaleModal')">
                    <i class="fas fa-plus"></i> Record Sale
                </button>
                <button class="action-btn" onclick="location.href='collector.php'">
                    <i data-lucide="motorbike"></i>
                    <span>collector page</span>
                </button>
                <button class="action-btn"
                    onclick="switchTab('settingsTab', document.querySelector('.tab-btn[onclick*=settingsTab]'), 'settings'); document.getElementById('settingsTab').scrollIntoView({behavior: 'smooth'});">
                    <i class="fas fa-cog"></i> Settings
                </button>
                <button class="action-btn logout" onclick="location.href='logout.php'">
                    <i class="fas fa-sign-out-alt"></i> Logout
                </button>
            </div>
        </div>

        <?php if (isset($_SESSION['message'])): ?>
        <div id="sessionMessage"
            class="alert alert-<?php echo $_SESSION['message_type'] === 'success' ? 'success' : ($_SESSION['message_type'] === 'warning' ? 'warning' : 'error'); ?>"
            data-type="<?php echo $_SESSION['message_type']; ?>">
            <i
                class="fas fa-<?php echo $_SESSION['message_type'] === 'success' ? 'check-circle' : ($_SESSION['message_type'] === 'warning' ? 'exclamation-triangle' : 'exclamation-circle'); ?>"></i>
            <?php
                    echo htmlspecialchars($_SESSION['message'], ENT_QUOTES, 'UTF-8');
                    unset($_SESSION['message']);
                    unset($_SESSION['message_type']);
                    ?>
        </div>
        <?php endif; ?>
        <!-- Hardcoded admin notice -->
        <div class="alert alert-warning" style="display:flex; align-items:flex-start; gap:10px;">
            <i class="fas fa-bullhorn" style="margin-top:3px;"></i>
            <div>
                <strong>Notice:</strong> Your hosting package ends on 31st JAN please contact EMILLIO for more
                info.
            </div>
        </div>

        <div class="mobile-download-helper" id="mobileDownloadHelper" style="display: none;">
            <i class="fas fa-file-download"></i>
            <p><strong>Mobile Download Tip:</strong> Your report will download automatically. Check your device's
                Downloads folder.</p>
        </div>

        <div id="liveNotification" class="update-notification">
            <i class="fas fa-sync-alt fa-spin"></i>
            <span id="notificationMessage"></span>
        </div>

        <div class="search-container <?php echo $current_tab == 'farmers' ? 'show' : ''; ?>" id="searchContainer">
            <form method="GET" action="index.php" class="search-box" id="searchForm">
                <input type="hidden" name="tab" value="farmers">
                <input type="text" name="search" placeholder="Search farmers by name, ID, phone or national ID..."
                    value="" id="searchInput">
                <button type="submit" class="search-btn" id="searchButton">
                    <i class="fas fa-search"></i> Search Farmers
                </button>
                <?php if (!empty($search_query)): ?>
                <a href="index.php?tab=farmers" class="clear-search">
                    <i class="fas fa-times"></i> Clear
                </a>
                <?php endif; ?>
            </form>
        </div>

        <div class="tabs-section">
            <div class="tabs-header">
                <button class="tab-btn <?php echo $current_tab == 'dashboard' ? 'active' : ''; ?>"
                    onclick="switchTab('dashboardTab', this, 'dashboard')">
                    <i class="fas fa-tachometer-alt"></i> Dashboard
                </button>
                <button class="tab-btn <?php echo $current_tab == 'farmers' ? 'active' : ''; ?>"
                    onclick="switchTab('farmersTab', this, 'farmers')">
                    <i class="fas fa-users"></i> Farmers
                    <span class="badge" id="farmersCountBadge"><?php echo $total_farmers_count; ?></span>
                </button>
                <button class="tab-btn <?php echo $current_tab == 'debts' ? 'active' : ''; ?>"
                    onclick="switchTab('debtsTab', this, 'debts')">
                    <i class="fas fa-hand-holding-usd"></i> Debts
                    <span class="badge" id="debtsCountBadge"><?php echo $total_debt_farmers_count; ?></span>
                </button>
                <button class="tab-btn <?php echo $current_tab == 'pricing' ? 'active' : ''; ?>"
                    onclick="switchTab('pricingTab', this, 'pricing')">
                    <i class="fas fa-tags"></i> Pricing
                    <span class="badge" id="pricesCountBadge"><?php echo count($milk_prices); ?></span>
                </button>
                <button class="tab-btn <?php echo $current_tab == 'collectors' ? 'active' : ''; ?>"
                    onclick="switchTab('collectorsTab', this, 'collectors')">
                    <i class="fas fa-user-tie"></i> Collectors
                    <span class="badge" id="collectorsCountBadge"><?php echo count($collectors); ?></span>
                </button>
                <button class="tab-btn <?php echo $current_tab == 'routes' ? 'active' : ''; ?>"
                    onclick="switchTab('routesTab', this, 'routes')">
                    <i class="fas fa-route"></i> Routes
                    <span class="badge" id="routesCountBadge"><?php echo count($routes); ?></span>
                </button>
                <button class="tab-btn <?php echo $current_tab == 'sales' ? 'active' : ''; ?>"
                    onclick="switchTab('salesTab', this, 'sales')">
                    <i class="fas fa-industry"></i> Sales
                    <span class="badge" id="salesCountBadge"><?php echo count($sales_list); ?></span>
                </button>
                <button class="tab-btn <?php echo $current_tab == 'settings' ? 'active' : ''; ?>"
                    onclick="switchTab('settingsTab', this, 'settings')">
                    <i class="fas fa-cog"></i> Settings
                </button>
            </div>

            <!-- Dashboard Tab -->
            <div id="dashboardTab" class="tab-content <?php echo $current_tab == 'dashboard' ? 'active' : ''; ?>">
                <div class="stats-grid">
                    <div class="stat-card milk pulse" id="todayMilkCard">
                        <div class="stat-icon">
                            <i class="fas fa-wine-bottle"></i>
                        </div>
                        <div class="stat-content">
                            <h3>Today's Collection</h3>
                            <div class="value" id="todayMilk">0.00 L</div>
                            <div class="sub-value" id="monthMilk">0.00 L this month</div>
                        </div>
                    </div>

                    <div class="stat-card sales" id="salesCard">
                        <div class="stat-icon">
                            <i class="fas fa-industry"></i>
                        </div>
                        <div class="stat-content">
                            <h3>Milk Sold Today</h3>
                            <div class="value" id="todaySold">0.00 L</div>
                            <div class="sub-value" id="monthSold">0.00 L this month</div>
                        </div>
                    </div>

                    <div class="stat-card" style="border-left-color: #FF9800;" id="earningsCard">
                        <div class="stat-icon" style="background-color: #FF9800;">
                            <i class="fas fa-money-bill-wave"></i>
                        </div>
                        <div class="stat-content">
                            <h3>Total Farmer Earnings</h3>
                            <div class="value" id="totalEarnings">KES
                                <?php echo number_format($today_earnings, 2); ?>
                            </div>
                            <div class="sub-value" id="monthEarnings">KES
                                <?php echo number_format($month_earnings, 2); ?> this month</div>
                        </div>
                    </div>

                    <div class="stat-card revenue" id="revenueCard">
                        <div class="stat-icon" style="background-color: #9C27B0;">
                            <i class="fas fa-chart-line"></i>
                        </div>
                        <div class="stat-content">
                            <h3>Today's Revenue</h3>
                            <div class="value <?php echo $today_revenue < 0 ? 'revenue-negative' : ''; ?>"
                                id="todayRevenue">
                                KES <?php echo number_format($today_revenue, 2); ?>
                                <?php if ($today_revenue < 0): ?>
                                <span style="font-size: 14px; color: var(--danger);">(LOSS)</span>
                                <?php endif; ?>
                            </div>
                            <div class="sub-value <?php echo $month_revenue < 0 ? 'revenue-negative' : ''; ?>"
                                id="monthRevenue">
                                KES <?php echo number_format($month_revenue, 2); ?> this month
                                <?php if ($month_revenue < 0): ?>
                                <span style="font-size: 12px; color: var(--danger);">(LOSS)</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="sale-price-display">
                    <h4><i class="fas fa-tag"></i> Current Sale Price per Liter</h4>
                    <div class="price-item">
                        <span class="price-route">Factory Sale Price</span>
                        <span class="price-value">KES <?php echo number_format($sale_price, 2); ?></span>
                    </div>
                    <div style="text-align: center; margin-top: 10px;">
                        <button class="btn btn-view" onclick="openModal('setSalePriceModal')">
                            <i class="fas fa-edit"></i> Update Sale Price
                        </button>
                    </div>
                </div>

                <div class="price-display">
                    <h4><i class="fas fa-tags"></i> Current Milk Prices per Liter (Latest 2 per Route)</h4>
                    <?php foreach ($milk_prices as $price): ?>
                    <div class="price-item">
                        <span class="price-route">
                            <?php echo $price['route_id'] ? htmlspecialchars($price['route_name'], ENT_QUOTES, 'UTF-8') . ' Route' : 'Default (All Routes)'; ?>
                            <small style="color: var(--gray); margin-left: 10px;">
                                Since <?php echo date('M j, Y', strtotime($price['effective_date'])); ?>
                            </small>
                        </span>
                        <span class="price-value">KES
                            <?php echo number_format($price['price_per_liter'], 2); ?></span>
                    </div>
                    <?php endforeach; ?>
                    <div style="text-align: center; margin-top: 10px;">
                        <button class="btn btn-view" onclick="openModal('addMilkPriceModal')">
                            <i class="fas fa-edit"></i> Update Prices
                        </button>
                    </div>
                </div>

                <div class="quick-actions">
                    <button class="quick-action-btn" onclick="openModal('addFarmerModal')">
                        <div class="icon">
                            <i class="fas fa-user-plus"></i>
                        </div>
                        <span>Add Farmer</span>
                    </button>
                    <button class="quick-action-btn" onclick="openModal('addRouteModal')">
                        <div class="icon">
                            <i class="fas fa-road"></i>
                        </div>
                        <span>Add Route</span>
                    </button>
                    <button class="quick-action-btn" onclick="openModal('addCollectorModal')">
                        <div class="icon">
                            <i class="fas fa-user-tie"></i>
                        </div>
                        <span>Add Collector</span>
                    </button>
                    <button class="quick-action-btn" onclick="openModal('downloadReportModal')">
                        <div class="icon">
                            <i class="fas fa-file-export"></i>
                        </div>
                        <span>Generate Report</span>
                    </button>
                </div>
            </div>

            <!-- Farmers Tab -->
            <div id="farmersTab" class="tab-content <?php echo $current_tab == 'farmers' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-users"></i> Farmers Management
                        <?php if (!empty($search_query)): ?>
                        <span style="font-size: 14px; color: var(--gray); margin-left: 10px;">
                            Search results for "<?php echo htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8'); ?>"
                        </span>
                        <?php endif; ?>
                    </div>
                    <button class="btn btn-download" onclick="openModal('addFarmerModal')">
                        <i class="fas fa-plus"></i> Add Farmer
                    </button>
                </div>

                <div class="data-table-container">
                    <div id="farmersTableContent">
                        <?php if (count($farmers_list) > 0): ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th class="mobile-hide">ID</th>
                                    <th class="mobile-hide">National ID</th>
                                    <th class="mobile-hide">Route</th>
                                    <th class="mobile-hide">Phone</th>
                                    <th class="mobile-hide">Debt This Month (KES)</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($farmers_list as $farmer): ?>
                                <tr id="farmerRow_<?php echo $farmer['id']; ?>">
                                    <td>
                                        <strong><?php echo htmlspecialchars($farmer['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    </td>
                                    <td class="mobile-hide">
                                        <?php echo htmlspecialchars($farmer['farmer_id'], ENT_QUOTES, 'UTF-8'); ?>
                                    </td>
                                    <td class="mobile-hide">
                                        <?php echo htmlspecialchars(maskId($farmer['national_id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                                    </td>
                                    <td class="mobile-hide">
                                        <?php echo htmlspecialchars($farmer['route_name'], ENT_QUOTES, 'UTF-8'); ?>
                                    </td>
                                    <td class="mobile-hide">
                                        <?php echo htmlspecialchars(maskPhone($farmer['phone'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                                    </td>
                                    <td class="mobile-hide">
                                        <span
                                            class="status-badge <?php echo ($farmer['current_month_debt'] > 0) ? 'status-warning' : 'status-active'; ?>">
                                            <?php echo number_format($farmer['current_month_debt'], 2); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-view"
                                                onclick="viewFarmer(<?php echo $farmer['id']; ?>)">
                                                <i class="fas fa-eye"></i> <span class="desktop-only">View</span>
                                            </button>
                                            <button class="btn btn-edit"
                                                onclick="editFarmer(<?php echo $farmer['id']; ?>)">
                                                <i class="fas fa-edit"></i> <span class="desktop-only">Edit</span>
                                            </button>
                                            <button class="btn btn-delete"
                                                onclick="confirmDelete('farmer', <?php echo $farmer['id']; ?>, '<?php echo addslashes(htmlspecialchars($farmer['name'], ENT_QUOTES, 'UTF-8')); ?>')">
                                                <i class="fas fa-trash"></i> <span class="desktop-only">Delete</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <div class="pagination">
                            <button class="pagination-btn" onclick="goToPage(1)"
                                <?php echo $current_page <= 1 ? 'disabled' : ''; ?>>
                                <i class="fas fa-angle-double-left"></i> First
                            </button>
                            <button class="pagination-btn" onclick="goToPage(<?php echo $current_page - 1; ?>)"
                                <?php echo $current_page <= 1 ? 'disabled' : ''; ?>>
                                <i class="fas fa-angle-left"></i> Prev
                            </button>

                            <?php
                                    $start_page = max(1, $current_page - 2);
                                    $end_page = min($total_pages, $current_page + 2);

                                    if ($start_page > 1) {
                                        echo '<span class="pagination-info">...</span>';
                                    }

                                    for ($i = $start_page; $i <= $end_page; $i++):
                                    ?>
                            <button class="pagination-btn <?php echo $i == $current_page ? 'active' : ''; ?>"
                                onclick="goToPage(<?php echo $i; ?>)">
                                <?php echo $i; ?>
                            </button>
                            <?php endfor;

                                    if ($end_page < $total_pages) {
                                        echo '<span class="pagination-info">...</span>';
                                    }
                                    ?>

                            <button class="pagination-btn" onclick="goToPage(<?php echo $current_page + 1; ?>)"
                                <?php echo $current_page >= $total_pages ? 'disabled' : ''; ?>>
                                Next <i class="fas fa-angle-right"></i>
                            </button>
                            <button class="pagination-btn" onclick="goToPage(<?php echo $total_pages; ?>)"
                                <?php echo $current_page >= $total_pages ? 'disabled' : ''; ?>>
                                Last <i class="fas fa-angle-double-right"></i>
                            </button>

                            <span class="pagination-info">
                                Page <?php echo $current_page; ?> of <?php echo $total_pages; ?>
                                (<?php echo $total_farmers_count; ?> farmers)
                            </span>
                        </div>

                        <?php else: ?>
                        <div class="empty-state">
                            <div class="icon">👨‍🌾</div>
                            <h3>No Farmers Found</h3>
                            <p><?php echo !empty($search_query) ? 'No farmers match your search.' : 'Add your first farmer to get started with the milk collection system'; ?>
                            </p>
                            <button class="btn btn-download" onclick="openModal('addFarmerModal')"
                                style="margin-top: 20px;">
                                <i class="fas fa-plus"></i> Add First Farmer
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Debts Tab (Only Add Debt) - with AJAX form and container -->
            <div id="debtsTab" class="tab-content <?php echo $current_tab == 'debts' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-hand-holding-usd"></i> Farmer Debts Management
                        <span class="badge"
                            style="background-color: var(--warning);"><?php echo count($debt_farmers); ?>
                            farmers with debt (filtered)</span>
                    </div>
                    <div>
                        <form method="GET" action="index.php" style="display: inline-flex; gap: 8px;"
                            id="debtSearchForm">
                            <input type="hidden" name="tab" value="debts">
                            <input type="text" name="debt_search" class="form-control" style="width: 200px;"
                                placeholder="Search farmer..."
                                value="<?php echo htmlspecialchars($debt_search, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="btn btn-view"><i class="fas fa-search"></i> Search</button>
                            <?php if (!empty($debt_search)): ?>
                            <a href="index.php?tab=debts" class="btn btn-delete">Clear</a>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>

                <!-- Container for dynamic debt table -->
                <div id="debtsTableContainer" class="data-table-container">
                    <?php if (count($debt_farmers) > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Farmer Name</th>
                                <th>Farmer ID</th>
                                <th>Phone</th>
                                <th>Outstanding Debt (KES)</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($debt_farmers as $df): ?>
                            <tr id="debtRow_<?php echo $df['id']; ?>">
                                <td><strong><?php echo htmlspecialchars($df['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                </td>
                                <td><?php echo htmlspecialchars($df['farmer_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($df['phone'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="status-badge status-warning">KES
                                        <?php echo number_format($df['debt_amount'], 2); ?></span></td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-view" onclick="viewFarmer(<?php echo $df['id']; ?>)">
                                            <i class="fas fa-eye"></i> View
                                        </button>
                                        <button class="btn btn-warning"
                                            onclick="openDebtModalGlobal(<?php echo $df['id']; ?>)"
                                            style="background-color: #FF9800; color: white;">
                                            <i class="fas fa-plus-circle"></i> Add Debt
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php else: ?>
                    <div class="empty-state">
                        <div class="icon">💰</div>
                        <h3>No Farmers with Outstanding Debt for this month</h3>
                        <p><?php echo !empty($debt_search) ? 'No farmers match your search.' : 'All farmers have zero debt.'; ?>
                        </p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Pricing Tab -->
            <div id="pricingTab" class="tab-content <?php echo $current_tab == 'pricing' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-tags"></i> Pricing Management
                    </div>
                </div>

                <div class="sale-price-display" style="margin-bottom: 30px;">
                    <h4><i class="fas fa-industry"></i> Factory Sale Price</h4>
                    <div class="price-item">
                        <span class="price-route">Current Sale Price per Liter</span>
                        <span class="price-value">KES <?php echo number_format($sale_price, 2); ?></span>
                    </div>
                    <div style="text-align: center; margin-top: 10px;">
                        <button class="btn btn-download" onclick="openModal('setSalePriceModal')">
                            <i class="fas fa-edit"></i> Set Sale Price
                        </button>
                    </div>
                </div>

                <div class="price-display" style="margin-bottom: 30px;">
                    <h4><i class="fas fa-info-circle"></i> Current Active Milk Prices (Latest 2 per Route)</h4>
                    <?php if (count($milk_prices) > 0): ?>
                    <?php foreach ($milk_prices as $price): ?>
                    <div class="price-item">
                        <span class="price-route">
                            <?php echo $price['route_id'] ? htmlspecialchars($price['route_name'], ENT_QUOTES, 'UTF-8') . ' Route' : 'Default (All Routes)'; ?>
                            <small style="color: var(--gray); margin-left: 10px;">
                                Since <?php echo date('M j, Y', strtotime($price['effective_date'])); ?>
                            </small>
                        </span>
                        <span class="price-value">KES
                            <?php echo number_format($price['price_per_liter'], 2); ?></span>
                    </div>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <div class="empty-state" style="padding: 20px; text-align: center;">
                        <i class="fas fa-tags" style="font-size: 48px; color: #ccc; margin-bottom: 10px;"></i>
                        <h4>No Milk Prices Set</h4>
                        <p>Set milk prices for different routes to calculate farmer earnings.</p>
                    </div>
                    <?php endif; ?>
                    <div style="text-align: center; margin-top: 10px;">
                        <button class="btn btn-download" onclick="openModal('addMilkPriceModal')">
                            <i class="fas fa-plus"></i> Set Milk Price
                        </button>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div class="card-title">
                            <i class="fas fa-history"></i> Price History (Latest 2 per Route)
                        </div>
                    </div>
                    <div class="data-table-container">
                        <?php
                            $price_history_sql = "SELECT mp.*, r.name as route_name 
                                             FROM milk_prices mp 
                                             LEFT JOIN routes r ON mp.route_id = r.id 
                                             ORDER BY mp.effective_date DESC";
                            $price_history_stmt = $conn->prepare($price_history_sql);
                            $price_history_result = [];
                            if ($price_history_stmt && $price_history_stmt->execute()) {
                                $all_prices = $price_history_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                                $route_history = [];
                                foreach ($all_prices as $price) {
                                    $route_key = $price['route_id'] === null ? 'default' : $price['route_id'];
                                    if (!isset($route_history[$route_key])) {
                                        $route_history[$route_key] = [];
                                    }
                                    $route_history[$route_key][] = $price;
                                }
                                $filtered_history = [];
                                foreach ($route_history as $prices) {
                                    $filtered_history = array_merge($filtered_history, array_slice($prices, 0, 2));
                                }
                                usort($filtered_history, function ($a, $b) {
                                    return strtotime($b['effective_date']) - strtotime($a['effective_date']);
                                });
                                $price_history_result = $filtered_history;
                                $price_history_stmt->close();
                            }
                            ?>

                        <?php if (count($price_history_result) > 0): ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Route</th>
                                    <th>Price per Liter</th>
                                    <th>Effective Date</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($price_history_result as $price): ?>
                                <tr>
                                    <td><?php echo $price['route_id'] ? htmlspecialchars($price['route_name'], ENT_QUOTES, 'UTF-8') : 'All Routes'; ?>
                                    </td>
                                    <td><strong>KES
                                            <?php echo number_format($price['price_per_liter'], 2); ?></strong>
                                    </td>
                                    <td><?php echo date('M j, Y', strtotime($price['effective_date'])); ?></td>
                                    <td>
                                        <?php if ($price['is_active'] == 1): ?>
                                        <span class="status-badge status-active">
                                            <i class="fas fa-check-circle"></i> Active
                                        </span>
                                        <?php else: ?>
                                        <span class="status-badge status-inactive">
                                            <i class="fas fa-times-circle"></i> Inactive
                                        </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php else: ?>
                        <div class="empty-state">
                            <div class="icon">📊</div>
                            <h3>No Price History</h3>
                            <p>No milk price history found.</p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Collectors Tab -->
            <div id="collectorsTab" class="tab-content <?php echo $current_tab == 'collectors' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-user-tie"></i> Collectors Management
                    </div>
                    <button class="btn btn-download" onclick="openModal('addCollectorModal')">
                        <i class="fas fa-plus"></i> Add Collector
                    </button>
                </div>

                <div class="today-summary-grid">
                    <?php if (count($today_summary) > 0): ?>
                    <?php foreach ($today_summary as $summary): ?>
                    <div class="today-summary-card">
                        <div class="today-summary-header">
                            <h4><i class="fas fa-user"></i>
                                <?php echo htmlspecialchars($summary['collector_name'], ENT_QUOTES, 'UTF-8'); ?>
                            </h4>
                            <span class="status-badge status-active">
                                <i class="fas fa-check-circle"></i> Active
                            </span>
                        </div>
                        <div class="today-summary-total">
                            <?php echo number_format($summary['total_collection'], 2); ?> L
                        </div>
                        <div class="today-summary-detail">
                            <?php echo $summary['farmers_count']; ?> farmers today
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php else: ?>
                    <div class="today-summary-card">
                        <div class="today-summary-header">
                            <h4><i class="fas fa-user-tie"></i> Today's Collections</h4>
                        </div>
                        <div class="today-summary-total">
                            0.00 L
                        </div>
                        <div class="today-summary-detail">
                            No collections recorded yet today
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="data-table-container">
                    <div id="collectorsTableContent">
                        <?php if (count($collectors) > 0): ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th class="mobile-hide">Username</th>
                                    <th class="mobile-hide">Phone</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($collectors as $collector): ?>
                                <tr id="collectorRow_<?php echo $collector['id']; ?>">
                                    <td>
                                        <strong><?php echo htmlspecialchars($collector['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?></strong>
                                        <?php if ($collector['role'] === 'admin'): ?>
                                        <span class="status-badge status-warning" style="margin-left: 6px;">Admin</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="mobile-hide">
                                        <?php echo htmlspecialchars($collector['username'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                                    </td>
                                    <td class="mobile-hide">
                                        <?php echo htmlspecialchars($collector['phone'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                                    </td>
                                    <td>
                                        <?php if ($collector['is_active'] == 1): ?>
                                        <span class="status-badge status-active"><i class="fas fa-check-circle"></i>
                                            Active</span>
                                        <?php else: ?>
                                        <span class="status-badge status-inactive"><i class="fas fa-times-circle"></i>
                                            Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="btn btn-view"
                                                onclick="viewCollector(<?php echo $collector['id']; ?>)">
                                                <i class="fas fa-eye"></i> <span class="desktop-only">View</span>
                                            </button>

                                            <?php if ($collector['role'] === 'collector'): ?>
                                            <button
                                                class="btn btn-toggle <?php echo $collector['is_active'] == 1 ? 'active' : 'inactive'; ?>"
                                                onclick="toggleCollectorStatus(<?php echo $collector['id']; ?>, <?php echo $collector['is_active']; ?>)">
                                                <i class="fas fa-power-off"></i>
                                                <span
                                                    class="desktop-only"><?php echo $collector['is_active'] == 1 ? 'Deactivate' : 'Activate'; ?></span>
                                            </button>
                                            <button class="btn btn-delete"
                                                onclick="confirmDelete('collector', <?php echo $collector['id']; ?>, '<?php echo addslashes(htmlspecialchars($collector['name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8')); ?>')">
                                                <i class="fas fa-trash"></i> <span class="desktop-only">Delete</span>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php else: ?>
                        <div class="empty-state">
                            <div class="icon">👤</div>
                            <h3>No Collectors Found</h3>
                            <p>Add your first collector to manage milk collections</p>
                            <button class="btn btn-download" onclick="openModal('addCollectorModal')"
                                style="margin-top: 20px;">
                                <i class="fas fa-plus"></i> Add First Collector
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Routes Tab -->
            <div id="routesTab" class="tab-content <?php echo $current_tab == 'routes' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-route"></i> Routes Management
                    </div>
                    <button class="btn btn-download" onclick="openModal('addRouteModal')">
                        <i class="fas fa-plus"></i> Add Route
                    </button>
                </div>

                <div class="data-table-container">
                    <?php if (count($routes) > 0): ?>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Route Name</th>
                                <th>Farmers Count</th>
                                <th>Current Price/L</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($routes as $route):
                                        $route_farmers_sql = "SELECT COUNT(*) as count FROM farmers WHERE route_id = ?";
                                        $route_farmers_stmt = $conn->prepare($route_farmers_sql);
                                        $farmers_count = 0;
                                        if ($route_farmers_stmt) {
                                            $route_farmers_stmt->bind_param("i", $route['id']);
                                            $route_farmers_stmt->execute();
                                            $route_farmers_result = $route_farmers_stmt->get_result()->fetch_assoc();
                                            $farmers_count = $route_farmers_result['count'] ?? 0;
                                            $route_farmers_stmt->close();
                                        }

                                        $route_price = getMilkPrice($conn, $route['id']);
                                    ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($route['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                </td>
                                <td>
                                    <span
                                        class="status-badge <?php echo $farmers_count > 0 ? 'status-active' : 'status-inactive'; ?>">
                                        <?php echo $farmers_count; ?> farmers
                                    </span>
                                </td>
                                <td>
                                    <span class="price-value">
                                        <?php if ($route_price === null): ?>
                                        <span style="color:#999;">Not set</span>
                                        <?php else: ?>
                                        KES <?php echo number_format((float)$route_price, 2); ?>
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td>
                                    <button class="btn btn-delete"
                                        onclick="confirmDelete('route', <?php echo $route['id']; ?>, <?php echo htmlspecialchars(json_encode($route['name']), ENT_QUOTES, 'UTF-8'); ?>)">
                                        <i class="fas fa-trash"></i> Delete
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php else: ?>
                    <div class="empty-state">
                        <div class="icon">📍</div>
                        <h3>No Routes Found</h3>
                        <p>Add your first route to organize farmers by collection areas</p>
                        <button class="btn btn-download" onclick="openModal('addRouteModal')" style="margin-top: 20px;">
                            <i class="fas fa-plus"></i> Add First Route
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <!-- Sales Tab -->
            <div id="salesTab" class="tab-content <?php echo $current_tab == 'sales' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-industry"></i> Factory Sales - <?php echo date('F Y'); ?>
                    </div>
                    <button class="btn btn-download" onclick="openModal('addSaleModal')">
                        <i class="fas fa-plus"></i> Record Sale
                    </button>
                </div>

                <div class="current-month-tag" style="margin-bottom: 20px;">
                    <i class="fas fa-calendar-alt"></i> Current Month: <?php echo date('F Y'); ?>
                </div>

                <div class="data-table-container">
                    <div id="salesTableContent">
                        <?php if (count($sales_list) > 0): ?>
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Quantity (L)</th>
                                    <th>Sale Price/L</th>
                                    <th>Total Amount</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($sales_list as $sale):
                                            $collection_sql = "SELECT SUM(qty) as total FROM milk_collections WHERE collection_date = ?";
                                            $collection_stmt = $conn->prepare($collection_sql);
                                            $collected = 0;
                                            if ($collection_stmt) {
                                                $collection_stmt->bind_param("s", $sale['sale_date']);
                                                $collection_stmt->execute();
                                                $collection_result = $collection_stmt->get_result()->fetch_assoc();
                                                $collected = $collection_result['total'] ?? 0;
                                                $collection_stmt->close();
                                            }
                                            $difference = $collected - $sale['qty'];
                                            $unsold = max(0, $difference); // Only show positive unsold milk
                                            $total_amount = $sale['qty'] * $sale['sale_price_per_liter'];
                                        ?>
                                <tr>
                                    <td><strong><?php echo date('M j, Y', strtotime($sale['sale_date'])); ?></strong>
                                    </td>
                                    <td><strong><?php echo number_format($sale['qty'], 2); ?> L</strong></td>
                                    <td>KES <?php echo number_format($sale['sale_price_per_liter'], 2); ?></td>
                                    <td><strong>KES <?php echo number_format($total_amount, 2); ?></strong></td>
                                    <td>
                                        <?php if ($difference <= 0): ?>
                                        <span class="status-badge status-active">
                                            <i class="fas fa-check-circle"></i> All Sold
                                            <?php if ($difference < 0): ?>
                                            <small>(Sold <?php echo number_format(abs($difference), 2); ?>L more than
                                                collected)</small>
                                            <?php endif; ?>
                                        </span>
                                        <?php else: ?>
                                        <span class="status-badge status-warning">
                                            <i class="fas fa-exclamation-triangle"></i>
                                            <?php echo number_format($unsold, 2); ?>L Unsold
                                        </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php else: ?>
                        <div class="empty-state">
                            <div class="icon">🏭</div>
                            <h3>No Sales Records This Month</h3>
                            <p>No factory sales records found for <?php echo date('F Y'); ?>. Record your first sale
                                to
                                the factory.</p>
                            <button class="btn btn-download" onclick="openModal('addSaleModal')"
                                style="margin-top: 20px;">
                                <i class="fas fa-plus"></i> Record First Sale
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Settings Tab -->
            <div id="settingsTab" class="tab-content <?php echo $current_tab == 'settings' ? 'active' : ''; ?>">
                <div class="card-header">
                    <div class="card-title">
                        <i class="fas fa-cog"></i> System Settings
                    </div>
                </div>

                <div class="settings-grid">
                    <div class="settings-card">
                        <h3><i class="fas fa-key"></i> Reset Admin Password</h3>
                        <p class="description">Change your admin account password. Use a strong password for
                            security.
                        </p>

                        <form method="POST" id="passwordResetForm">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                            <input type="hidden" name="reset_password" value="1">

                            <div class="form-group">
                                <label><i class="fas fa-lock"></i> Current Password</label>
                                <input type="password" class="form-control" name="current_password" required
                                    placeholder="Enter your current password" id="currentPassword">
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-lock"></i> New Password</label>
                                <input type="password" class="form-control" name="new_password" required
                                    placeholder="Enter new password (min. 6 characters)" minlength="6" id="newPassword">
                                <div id="newPasswordStrength" class="password-strength"></div>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-lock"></i> Confirm New Password</label>
                                <input type="password" class="form-control" name="confirm_password" required
                                    placeholder="Confirm new password" id="confirmPassword">
                                <div id="passwordMatch" class="password-match"></div>
                            </div>

                            <button type="submit" class="submit-btn" id="passwordSubmitBtn">
                                <i class="fas fa-save"></i> Change Password
                            </button>
                        </form>
                    </div>

                    <div class="settings-card">
                        <h3><i class="fas fa-user-shield"></i> Admin Account Information</h3>
                        <p class="description">Your current admin account details and permissions.</p>

                        <div class="info-grid">
                            <div class="info-item">
                                <label><i class="fas fa-user"></i> Username</label>
                                <span><?php echo htmlspecialchars($user['username'] ?? 'Admin', ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>

                            <div class="info-item">
                                <label><i class="fas fa-id-card"></i> Name</label>
                                <span><?php echo htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>

                            <div class="info-item">
                                <label><i class="fas fa-user-tag"></i> Role</label>
                                <span><?php echo htmlspecialchars($user_role, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>

                            <div class="info-item">
                                <label><i class="fas fa-calendar-alt"></i> Login Date</label>
                                <span><?php echo date('M j, Y'); ?></span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="settings-card system-info">
                    <h3><i class="fas fa-info-circle"></i> System Information</h3>
                    <p class="description">Current system statistics and database information.</p>

                    <div class="info-grid">
                        <div class="info-item">
                            <label><i class="fas fa-users"></i> Total Farmers</label>
                            <span><?php echo $total_farmers_count; ?></span>
                        </div>

                        <div class="info-item">
                            <label><i class="fas fa-user-tie"></i> Total Collectors</label>
                            <span><?php echo count($collectors); ?></span>
                        </div>

                        <div class="info-item">
                            <label><i class="fas fa-route"></i> Total Routes</label>
                            <span><?php echo count($routes); ?></span>
                        </div>

                        <div class="info-item">
                            <label><i class="fas fa-tags"></i> Milk Prices</label>
                            <span><?php echo count($milk_prices); ?> active (latest 2 per route)</span>
                        </div>
                    </div>

                    <div class="info-grid" style="margin-top: 16px;">
                        <div class="info-item">
                            <label><i class="fas fa-calendar-day"></i> Today's Collection</label>
                            <span id="settingsTodayMilk">0.00 L</span>
                        </div>

                        <div class="info-item">
                            <label><i class="fas fa-calendar-alt"></i> This Month</label>
                            <span id="settingsMonthMilk">0.00 L</span>
                        </div>

                        <div class="info-item">
                            <label><i class="fas fa-industry"></i> Today's Sales</label>
                            <span id="settingsTodaySold">0.00 L</span>
                        </div>

                        <div class="info-item">
                            <label><i class="fas fa-server"></i> Server Time</label>
                            <span><?php echo date('H:i:s'); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Modals (all modals used in the dashboard) -->
    <div id="addFarmerModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-user-plus"></i> Add New Farmer</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <!-- Add Farmer modal -->
            <form class="modal-body" onsubmit="saveFarmer(event); return false;">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="action" value="add">

                <div class="farmer-id-display">
                    <strong>Auto-generated Farmer ID: </strong> <span
                        id="generatedFarmerId"><?php echo generateFarmerId($conn); ?></span>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-user"></i> Full Name *</label>
                    <input type="text" class="form-control" name="name" required placeholder="Enter farmer's full name"
                        maxlength="100">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-id-card"></i> National ID Number</label>
                    <input type="text" class="form-control" name="national_id"
                        placeholder="Enter national ID (optional)" maxlength="20">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-route"></i> Route *</label>
                    <select class="form-control" name="route_id" required>
                        <option value="">Select Route</option>
                        <?php foreach ($routes as $route): ?>
                        <option value="<?php echo $route['id']; ?>">
                            <?php echo htmlspecialchars($route['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-phone"></i> Phone Number</label>
                    <input type="tel" class="form-control" name="phone" placeholder="Enter phone number" maxlength="20">
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        <i class="fas fa-info-circle"></i> Phone number must be unique
                    </small>
                </div>

                <button type="submit" class="submit-btn">
                    <i class="fas fa-user-plus"></i> Add Farmer
                </button>
            </form>
        </div>
    </div>

    <div id="editFarmerModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-edit"></i> Edit Farmer</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>


            <!-- Edit Farmer modal -->
            <form class="modal-body" onsubmit="saveFarmer(event); return false;">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="farmer_id" id="editFarmerId">

                <div class="form-group">
                    <label><i class="fas fa-user"></i> Full Name *</label>
                    <input type="text" class="form-control" name="name" required placeholder="Enter farmer's full name"
                        maxlength="100" id="editFarmerName">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-id-card"></i> National ID Number</label>
                    <input type="text" class="form-control" name="national_id"
                        placeholder="Enter national ID (optional)" maxlength="20" id="editFarmerNationalId">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-route"></i> Route *</label>
                    <select class="form-control" name="route_id" required id="editFarmerRoute">
                        <option value="">Select Route</option>
                        <?php foreach ($routes as $route): ?>
                        <option value="<?php echo $route['id']; ?>">
                            <?php echo htmlspecialchars($route['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-phone"></i> Phone Number</label>
                    <input type="tel" class="form-control" name="phone" placeholder="Enter phone number" maxlength="20"
                        id="editFarmerPhone">
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        <i class="fas fa-info-circle"></i> Phone number must be unique
                    </small>
                </div>

                <button type="submit" class="submit-btn">
                    <i class="fas fa-save"></i> Update Farmer
                </button>
            </form>
        </div>
    </div>

    <!-- Global Debt Modal (AJAX) -->
    <div id="debtModalGlobal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-hand-holding-usd"></i> Add Debt</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form class="modal-body" id="debtFormAjax" onsubmit="return submitDebt(event)">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="add_debt" value="1">
                <input type="hidden" name="source" id="debtSource" value="profile">
                <input type="hidden" name="farmer_id" id="debtFarmerIdGlobal">

                <div class="form-group">
                    <label><i class="fas fa-money-bill-wave"></i> Amount (KES) *</label>
                    <input type="number" class="form-control" name="amount" required step="0.01" min="0.01"
                        placeholder="Enter amount">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-comment"></i> Reason *</label>
                    <input type="text" class="form-control" name="reason" required
                        placeholder="e.g., Advance, Feeds, Mineral salt">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Transaction Date</label>
                    <input type="date" class="form-control" name="transaction_date"
                        value="<?php echo date('Y-m-d'); ?>">
                </div>

                <button type="submit" class="submit-btn" id="debtSubmitBtn">
                    <i class="fas fa-save"></i> Add Debt
                </button>
            </form>
        </div>
    </div>

    <div id="addMilkPriceModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-tags"></i> Set Milk Price</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form method="POST" class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="add_milk_price" value="1">

                <div class="form-group">
                    <label><i class="fas fa-route"></i> Route (Optional)</label>
                    <select class="form-control" name="route_id">
                        <option value="">Default Price (All Routes)</option>
                        <?php foreach ($routes as $route): ?>
                        <option value="<?php echo $route['id']; ?>">
                            <?php echo htmlspecialchars($route['name'], ENT_QUOTES, 'UTF-8'); ?> Route</option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        Leave empty to set price for all routes. Route-specific prices override default price.
                    </small>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-money-bill-wave"></i> Price per Liter (KES) *</label>
                    <input type="number" class="form-control" name="price_per_liter" required step="0.01" min="0.01"
                        placeholder="Enter price per liter">
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        This price will be used to calculate farmer earnings
                    </small>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Effective Date *</label>
                    <input type="date" class="form-control" name="effective_date" value="<?php echo date('Y-m-d'); ?>"
                        required>
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        Date from which this price becomes effective
                    </small>
                </div>

                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle"></i>
                    Setting a new price will deactivate any previous prices for the same route.
                </div>

                <button type="submit" class="submit-btn">
                    <i class="fas fa-save"></i> Set Milk Price
                </button>
            </form>
        </div>
    </div>

    <div id="setSalePriceModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-tag"></i> Set Sale Price</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form method="POST" class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="set_sale_price" value="1">

                <div class="form-group">
                    <label><i class="fas fa-money-bill-wave"></i> Sale Price per Liter (KES) *</label>
                    <input type="number" class="form-control" name="sale_price_per_liter" required step="0.01"
                        min="0.01" placeholder="Enter sale price per liter"
                        value="<?php echo number_format($sale_price, 2); ?>">
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        This price will be used for factory sales. Revenue = Sales - Farmer Earnings
                    </small>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Effective Date *</label>
                    <input type="date" class="form-control" name="effective_date" value="<?php echo date('Y-m-d'); ?>"
                        required>
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        Date from which this sale price becomes effective
                    </small>
                </div>

                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle"></i>
                    Setting a new sale price will deactivate the previous sale price.
                </div>

                <button type="submit" class="submit-btn">
                    <i class="fas fa-save"></i> Set Sale Price
                </button>
            </form>
        </div>
    </div>

    <div id="addRouteModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-road"></i> Add New Route</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form method="POST" class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="add_route" value="1">

                <div class="form-group">
                    <label><i class="fas fa-route"></i> Route Name *</label>
                    <input type="text" class="form-control" name="route_name" required
                        placeholder="e.g., North Route, Downtown Area" maxlength="50">
                </div>

                <button type="submit" class="submit-btn">
                    <i class="fas fa-plus"></i> Add Route
                </button>
            </form>
        </div>
    </div>

    <div id="addCollectorModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-user-tie"></i> Add New Collector</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form method="POST" class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="add_collector" value="1">

                <div class="form-group">
                    <label><i class="fas fa-user"></i> Full Name *</label>
                    <input type="text" class="form-control" name="collector_name" required
                        placeholder="Enter collector's full name" maxlength="100">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-at"></i> Username *</label>
                    <input type="text" class="form-control" name="username" required
                        placeholder="Choose a username for login" maxlength="50">
                    <small style="color: var(--gray); font-size: 12px; margin-top: 5px; display: block;">
                        This will be used for login by the collector
                    </small>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-phone"></i> Phone Number</label>
                    <input type="tel" class="form-control" name="phone" placeholder="Enter phone number" maxlength="20">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-lock"></i> Password *</label>
                    <input type="password" class="form-control" name="password" required
                        placeholder="Minimum 6 characters" minlength="6" id="password">
                    <div id="password-strength" style="margin-top: 5px; font-size: 12px;"></div>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-lock"></i> Confirm Password *</label>
                    <input type="password" class="form-control" name="confirm_password" required
                        placeholder="Re-enter password" minlength="6" id="confirm-password">
                    <div id="password-match" style="margin-top: 5px; font-size: 12px;"></div>
                </div>

                <button type="submit" class="submit-btn" id="collector-submit">
                    <i class="fas fa-user-plus"></i> Add Collector
                </button>
            </form>
        </div>
    </div>

    <div id="addSaleModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-industry"></i> Record Milk Sale</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form method="POST" class="modal-body">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="add_sale" value="1">

                <div class="form-group">
                    <label><i class="fas fa-calendar"></i> Sale Date *</label>
                    <input type="date" class="form-control" name="sale_date" value="<?php echo $today; ?>" required
                        max="<?php echo date('Y-m-d'); ?>">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-weight"></i> Quantity Sold (Liters) *</label>
                    <input type="number" class="form-control" name="qty" step="0.001" min="0.001" required
                        placeholder="Enter quantity sold">
                </div>

                <div class="form-group">
                    <label><i class="fas fa-tag"></i> Current Sale Price per Liter</label>
                    <input type="text" class="form-control" value="KES <?php echo number_format($sale_price, 2); ?>"
                        readonly style="background-color: #f8f9fa;">
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        <i class="fas fa-info-circle"></i> Today's collection: <strong id="todayCollectionForSale">0.00
                            L</strong>
                        <br>Sale price can be changed in Pricing tab
                    </small>
                </div>

                <button type="submit" class="submit-btn">
                    <i class="fas fa-save"></i> Record Sale
                </button>
            </form>
        </div>
    </div>

    <div id="downloadReportModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h3><i class="fas fa-chart-bar"></i> Download Report</h3>
                <button class="close-modal" onclick="closeModal()">×</button>
            </div>
            <form method="POST" class="modal-body" id="reportForm" onsubmit="return handleReportDownload()">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <input type="hidden" name="generate_report" value="1">

                <div class="force-download-note">
                    <i class="fas fa-mobile-alt"></i>
                    <span><strong>Note:</strong> Reports will force download on all devices for better
                        compatibility.</span>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar-alt"></i> Start Date *</label>
                    <input type="date" class="form-control" name="start_date" value="<?php echo date('Y-m-01'); ?>"
                        required>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-calendar-alt"></i> End Date *</label>
                    <input type="date" class="form-control" name="end_date" value="<?php echo date('Y-m-d'); ?>"
                        required>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-file"></i> Report Content *</label>
                    <select class="form-control" name="report_content" required>
                        <option value="collections" selected>Milk Collection Report</option>
                        <option value="sales">Sales Report</option>
                    </select>
                </div>

                <div class="form-group" id="routeFilterGroup">
                    <label><i class="fas fa-route"></i> Filter by Route (Optional)</label>
                    <select class="form-control" name="report_route_id">
                        <option value="">All Routes</option>
                        <?php foreach ($routes as $route): ?>
                        <option value="<?php echo $route['id']; ?>">
                            <?php echo htmlspecialchars($route['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small style="color: var(--gray); margin-top: 5px; display: block;">
                        Select a specific route to filter the report, or leave as "All Routes" for complete report
                    </small>
                </div>

                <div class="form-group" id="earningsCheckboxGroup">
                    <label><i class="fas fa-chart-line"></i> Include Earnings Calculation</label>
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; margin-top: 8px;">
                        <input type="checkbox" name="include_earnings" value="1" checked>
                        <span>Include earnings calculation in report</span>
                    </label>
                    <small style="color: var(--gray); font-size: 12px; margin-top: 5px;">
                        This will calculate farmer earnings based on route-specific milk prices
                    </small>
                </div>

                <div class="form-group">
                    <label><i class="fas fa-file"></i> Report Format *</label>
                    <div style="display: flex; gap: 20px;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="radio" name="report_type" value="csv" checked>
                            <span><i class="fas fa-file-csv"></i> CSV (Excel)</span>
                        </label>
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="radio" name="report_type" value="pdf">
                            <span><i class="fas fa-file-pdf"></i> PDF</span>
                        </label>
                    </div>
                    <small style="color: var(--gray); font-size: 12px; margin-top: 5px;">
                        CSV is recommended for data analysis, PDF for printing
                    </small>
                </div>

                <div class="download-instructions" id="mobileInstructions" style="display: none;">
                    <h4><i class="fas fa-mobile-alt"></i> Mobile Download Instructions</h4>
                    <ol>
                        <li>Click the download button</li>
                        <li>Wait for the download to start</li>
                        <li>Check your device's Downloads folder</li>
                        <li>If prompted, choose "Save" or "Download"</li>
                    </ol>
                </div>

                <div class="card" style="margin-top: 20px; background-color: #f0f8ff;" id="reportInfo">
                    <h4 style="color: var(--primary); margin-bottom: 10px;"><i class="fas fa-info-circle"></i>
                        Report
                        Includes:</h4>
                    <ul id="reportDescription" style="color: #555; padding-left: 20px;">
                        <li><strong>Farmer Information:</strong> Name, ID, Route</li>
                        <li><strong>Daily Quantities:</strong> Milk collected each day for each farmer</li>
                        <li><strong>Route Information:</strong> Route name (can be hidden)</li>
                        <li><strong>Earnings Calculation:</strong> Total earnings for the report period</li>
                        <li><strong>Debt In Period:</strong> Total debt incurred during the report period</li>
                        <li><strong>Net Payable:</strong> Earnings minus debt in period</li>
                        <li><strong>Farmer Summary:</strong> Total collection, total earnings, average rate</li>
                        <li><strong>Report Summary:</strong> Overall totals and statistics</li>
                    </ul>
                </div>

                <button type="submit" class="submit-btn" id="reportSubmitBtn">
                    <span id="downloadBtnText"><i class="fas fa-download"></i> Generate & Download Report</span>
                    <div id="downloadLoading" class="spinner" style="display: none;"></div>
                </button>

                <button type="button" class="js-download-btn" id="jsDownloadBtn" style="display: none;">
                    <i class="fas fa-download"></i> Download Using JavaScript
                </button>
            </form>
        </div>
    </div>

    <div id="confirmModal" class="modal-overlay">
        <div class="modal-content confirm-box">
            <div class="confirm-icon" id="confirmIcon"><i class="fas fa-trash"></i></div>
            <h3 id="confirmTitle">Are you sure?</h3>
            <p id="confirmMessage"></p>
            <div class="confirm-actions">
                <button type="button" class="confirm-btn confirm-cancel" id="confirmCancel">Cancel</button>
                <button type="button" class="confirm-btn confirm-ok" id="confirmOk">Confirm</button>
            </div>
        </div>
    </div>

    <script>
    // Global CSRF token
    const csrfToken = '<?php echo $csrf_token; ?>';
    let currentDebtSearch = '<?php echo addslashes($debt_search); ?>';
    let confirmResolve = null;

    function appConfirm({
        title = 'Are you sure?',
        message = '',
        okText = 'Confirm',
        icon = 'fa-question',
        danger = false,
        hideCancel = false
    }) {
        document.getElementById('confirmTitle').textContent = title;
        document.getElementById('confirmMessage').textContent = message;
        const iconBox = document.getElementById('confirmIcon');
        iconBox.innerHTML = `<i class="fas ${icon}"></i>`;
        iconBox.classList.toggle('danger', danger);
        const okBtn = document.getElementById('confirmOk');
        okBtn.textContent = okText;
        okBtn.classList.toggle('danger', danger);
        document.getElementById('confirmCancel').style.display = hideCancel ? 'none' : '';
        openModal('confirmModal');
        return new Promise(resolve => {
            confirmResolve = resolve;
        });
    }

    function appAlert(message, title = 'Something went wrong') {
        return appConfirm({
            title,
            message,
            okText: 'OK',
            icon: 'fa-exclamation-circle',
            danger: true,
            hideCancel: true
        });
    }

    function finishConfirm(result) {
        document.getElementById('confirmModal').style.display = 'none';
        document.body.style.overflow = 'auto';
        if (confirmResolve) {
            confirmResolve(result);
            confirmResolve = null;
        }
    }

    document.getElementById('confirmOk').addEventListener('click', () => finishConfirm(true));
    document.getElementById('confirmCancel').addEventListener('click', () => finishConfirm(false));

    // ========== FIX: Define openDebtModalGlobal at the very top of the script ==========
    function openDebtModalGlobal(farmerId) {
        document.getElementById('debtFarmerIdGlobal').value = farmerId;
        // Determine if we are on farmer profile page
        const isProfile = (document.getElementById('totalOutstandingDebt') !== null);
        const sourceInput = document.querySelector('#debtFormAjax input[name="source"]');
        if (sourceInput) {
            sourceInput.value = isProfile ? 'profile' : 'debts';
        }
        openModal('debtModalGlobal');
    }

    // FIX: Clear button now also removes sessionStorage (just in case)
    document.querySelector('.clear-search')?.addEventListener('click', function(e) {
        e.preventDefault();
        sessionStorage.removeItem('searchQuery'); // <-- added to be safe
        window.location.href = 'index.php?tab=farmers';
    });

    // Also keep a legacy alias if needed
    window.openDebtModal = openDebtModalGlobal;

    // FIX: Show notification for 6 seconds (6000ms)
    function showNotification(message) {
        const notification = document.getElementById('liveNotification');
        const messageSpan = document.getElementById('notificationMessage');
        if (notification && messageSpan) {
            messageSpan.textContent = message;
            notification.classList.remove('hidden');
            setTimeout(() => {
                notification.classList.add('hidden');
            }, 6000);
        }
    }

    // ========== FIXED AJAX Debt Submission with error handling ==========
    function submitDebt(event) {
        event.preventDefault();
        const form = event.target;
        const formData = new FormData(form);
        // Determine if we are on farmer profile page
        const isProfilePage = (document.getElementById('totalOutstandingDebt') !== null);
        if (isProfilePage) {
            formData.set('source', 'profile');
        } else {
            formData.set('source', 'debts');
        }
        const submitBtn = document.getElementById('debtSubmitBtn');
        const originalText = submitBtn.innerHTML;

        submitBtn.innerHTML = '<div class="spinner"></div> Adding...';
        submitBtn.disabled = true;

        fetch('ajax_debt.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                // Check if response is OK (status 200-299)
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                // Check content type to ensure JSON
                const contentType = response.headers.get('content-type');
                if (!contentType || !contentType.includes('application/json')) {
                    // If not JSON, read as text and show error
                    return response.text().then(text => {
                        console.error('Non-JSON response:', text.substring(0, 500));
                        throw new Error(
                            'Server returned an invalid response. Please check server logs.');
                    });
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    showNotification(data.message);
                    closeModal();

                    if (isProfilePage) {
                        // Update farmer profile fields
                        if (data.farmer_data) {
                            const fd = data.farmer_data;
                            // Update outstanding debt
                            const debtSpan = document.getElementById('totalOutstandingDebt');
                            if (debtSpan) {
                                debtSpan.innerHTML = 'KES ' + parseFloat(fd.balance).toFixed(2);
                                if (fd.balance > 0) {
                                    debtSpan.className = 'status-badge status-warning';
                                } else {
                                    debtSpan.className = 'status-badge status-active';
                                }
                            }
                            // Update debt this month
                            const monthDebtSpan = document.getElementById('debtThisMonth');
                            if (monthDebtSpan) {
                                monthDebtSpan.innerHTML = 'KES ' + parseFloat(fd.month_debt).toFixed(2);
                                if (fd.month_debt > 0) {
                                    monthDebtSpan.className = 'status-badge status-warning';
                                } else {
                                    monthDebtSpan.className = 'status-badge status-active';
                                }
                            }
                            // Update net payable
                            const netSpan = document.getElementById('netPayable');
                            if (netSpan && fd.net_payable !== undefined) {
                                netSpan.innerHTML = 'KES ' + parseFloat(fd.net_payable).toFixed(2);
                                const netVal = parseFloat(fd.net_payable);
                                const unitDiv = netSpan.parentElement.querySelector('.unit');
                                if (unitDiv) {
                                    if (netVal < 0) {
                                        unitDiv.innerHTML =
                                            '<span class="status-badge status-inactive">Farmer owes you</span>';
                                    } else {
                                        unitDiv.innerHTML =
                                            '<span class="status-badge status-active">Payable to farmer</span>';
                                    }
                                }
                            }
                            // Update transaction history HTML
                            const transContainer = document.getElementById('debtTransactionsContainer');
                            if (transContainer && fd.transactions_html) {
                                transContainer.innerHTML = fd.transactions_html;
                            }
                        }
                    } else {
                        // Refresh debts tab content
                        const container = document.getElementById('debtsTableContainer');
                        if (container && data.html) {
                            container.innerHTML = data.html;
                            const badge = document.getElementById('debtsCountBadge');
                            if (badge) badge.textContent = data.total_count + '';
                            const mobileDebtBadge = document.querySelector(
                                '.mobile-nav-item[href="#debts"] .mobile-nav-badge');
                            if (mobileDebtBadge) mobileDebtBadge.textContent = data.total_count;
                        } else {
                            // Fallback reload
                            location.reload();
                        }
                    }
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('An error occurred: ' + error.message + '\nPlease try again or contact support.');
            })
            .finally(() => {
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
            });
        return false;
    }

    function refreshDebtsTab() {
        const container = document.getElementById('debtsTableContainer');
        if (!container) return;
        fetch(`ajax_debts_list.php?debt_search=${encodeURIComponent(currentDebtSearch)}`)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    container.innerHTML = data.html;
                    const badge = document.getElementById('debtsCountBadge');
                    if (badge) badge.textContent = data.count || '0';
                    const mobileDebtBadge = document.querySelector(
                        '.mobile-nav-item[href="#debts"] .mobile-nav-badge');
                    if (mobileDebtBadge) mobileDebtBadge.textContent = data.count || '0';
                    //  THIS LINE – updates the header badge
                    const headerBadge = document.querySelector('#debtsTab .card-header .badge');
                    if (headerBadge) {
                        headerBadge.textContent = data.count + ' farmers with debt (filtered)';
                    }
                }
            })
            .catch(error => console.error('Error refreshing debts tab:', error));
    }

    const debtSearchForm = document.getElementById('debtSearchForm');
    if (debtSearchForm) {
        debtSearchForm.addEventListener('submit', function(e) {
            const searchInput = this.querySelector('input[name="debt_search"]');
            if (searchInput) {
                currentDebtSearch = searchInput.value;
            }
        });
    }

    const clearDebtSearch = document.querySelector('#debtsTab .btn-delete');
    if (clearDebtSearch) {
        clearDebtSearch.addEventListener('click', function() {
            currentDebtSearch = '';
        });
    }


    //this functions is for loading edit form
    async function editFarmer(farmerId) {
        try {
            const response = await fetch('ajax_farmer.php?action=view&farmer_id=' + farmerId);
            const data = await response.json();

            if (!data.success) {
                await appAlert(data.message, 'Could not load farmer');
                return;
            }

            const farmer = data.farmer;
            document.getElementById('editFarmerId').value = farmer.id;
            document.getElementById('editFarmerName').value = farmer.name;
            document.getElementById('editFarmerNationalId').value = farmer.national_id || '';
            document.getElementById('editFarmerRoute').value = farmer.route_id;
            document.getElementById('editFarmerPhone').value = farmer.phone || '';
            openModal('editFarmerModal');
        } catch (error) {
            console.error('Error:', error);
            await appAlert('Please check your connection and try again.', 'Could not load farmer');
        }
    }


    //this function is used by both add and update a farmer
    async function saveFarmer(event) {
        event.preventDefault();
        const formData = new FormData(event.target);
        const isEdit = formData.get('action') === 'edit';

        try {
            const response = await fetch('ajax_farmer.php', {
                method: 'POST',
                body: formData
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = await response.json();

            if (data.success) {
                showNotification(data.message);
                closeModal();
                setTimeout(() => location.reload(), 1000);
            } else {
                await appAlert(data.message, isEdit ? 'Could not update farmer' : 'Could not add farmer');
            }
        } catch (error) {
            console.error('Save failed:', error);
            await appAlert('Please check your connection and try again.', 'Request failed');
        }
    }
    async function confirmDelete(itemType, itemId, itemName) {
        const isFarmer = itemType === 'farmer';

        const ok = await appConfirm({
            title: `Delete ${itemType}?`,
            message: isFarmer ?
                `"${itemName}" will be permanently deleted. A farmer can only be deleted if they have no milk collections in the last 3 months.` :
                `"${itemName}" will be permanently deleted.`,
            okText: 'Delete',
            icon: 'fa-trash',
            danger: true
        });
        if (!ok) return;

        // Routes and collectors: normal form post (page reloads with a message)
        if (!isFarmer) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.style.display = 'none';
            form.innerHTML = `
            <input type="hidden" name="csrf_token" value="${csrfToken}">
            <input type="hidden" name="delete_item" value="1">
            <input type="hidden" name="item_type" value="${itemType}">
            <input type="hidden" name="item_id" value="${itemId}">`;
            document.body.appendChild(form);
            form.submit();
            return;
        }

        // Farmers: AJAX
        try {
            const formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('action', 'delete');
            formData.append('farmer_id', itemId);

            const response = await fetch('ajax_farmer.php', {
                method: 'POST',
                body: formData
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = await response.json();

            if (data.success) {
                showNotification(data.message);
                document.getElementById(`farmerRow_${itemId}`)?.remove();
                setTimeout(() => location.reload(), 1000);
            } else {
                await appAlert(data.message, 'Could not delete farmer');
            }
        } catch (error) {
            console.error('Delete failed:', error);
            await appAlert('Please check your connection and try again.', 'Request failed');
        }
    }

    function viewFarmer(farmerId) {
        window.location.href = `index.php?view_farmer=${farmerId}`;
    }

    function viewCollector(collectorId) {
        window.location.href = `index.php?view_collector=${collectorId}`;
    }
    async function toggleCollectorStatus(collectorId, currentStatus) {
        const deactivating = currentStatus == 1;

        const ok = await appConfirm({
            title: deactivating ? 'Deactivate collector?' : 'Activate collector?',
            message: deactivating ?
                'They will no longer be able to log in.' : 'They will be able to log in again.',
            okText: deactivating ? 'Deactivate' : 'Activate',
            icon: 'fa-power-off',
            danger: deactivating
        });
        if (!ok) return;

        const form = document.createElement('form');
        form.method = 'POST';
        form.style.display = 'none';
        form.innerHTML = `
        <input type="hidden" name="csrf_token" value="${csrfToken}">
        <input type="hidden" name="toggle_collector_status" value="1">
        <input type="hidden" name="collector_id" value="${collectorId}">
        <input type="hidden" name="current_status" value="${currentStatus}">`;
        document.body.appendChild(form);
        form.submit();
    }

    function goToPage(page) {
        const url = new URL(window.location.href);
        url.searchParams.set('page', page);
        window.location.href = url.toString();
    }

    function switchTab(tabId, element, tabName) {
        document.querySelectorAll('.tab-content').forEach(tab => {
            tab.classList.remove('active');
        });
        document.querySelectorAll('.tab-btn').forEach(btn => {
            btn.classList.remove('active');
        });
        document.getElementById(tabId).classList.add('active');
        if (element) element.classList.add('active');
        document.querySelectorAll('.mobile-nav-item').forEach(item => {
            item.classList.remove('active');
            if (item.getAttribute('href') === '#' + tabName) {
                item.classList.add('active');
            }
        });
        const searchContainer = document.getElementById('searchContainer');
        if (tabName === 'farmers') {
            searchContainer.classList.add('show');
        } else {
            searchContainer.classList.remove('show');
        }
        if (tabName === 'debts') {
            refreshDebtsTab(); // refresh the debt list every time you open the tab
        }
        const url = new URL(window.location);
        url.searchParams.set('tab', tabName);
        window.history.pushState({
            tab: tabName
        }, '', url);
    }

    function openModal(modalId) {
        document.getElementById(modalId).style.display = 'flex';
        document.body.style.overflow = 'hidden';
        if (modalId === 'downloadReportModal' && isMobileDevice()) {
            document.querySelector('.download-instructions').style.display = 'block';
            document.getElementById('mobileDownloadHelper').style.display = 'block';
        }
    }

    function closeModal() {
        if (confirmResolve) {
            confirmResolve(false);
            confirmResolve = null;
        }
        document.querySelectorAll('.modal-overlay').forEach(modal => {
            modal.style.display = 'none';
        });
        document.body.style.overflow = 'auto';
        const downloadBtn = document.getElementById('downloadBtnText');
        const loadingSpinner = document.getElementById('downloadLoading');
        const reportSubmitBtn = document.getElementById('reportSubmitBtn');
        if (downloadBtn && loadingSpinner && reportSubmitBtn) {
            downloadBtn.style.display = 'block';
            loadingSpinner.style.display = 'none';
            reportSubmitBtn.disabled = false;
        }
        const mobileInstructions = document.querySelector('.download-instructions');
        if (mobileInstructions) mobileInstructions.style.display = 'none';
    }

    document.querySelectorAll('.modal-overlay').forEach(modal => {
        modal.addEventListener('click', function(e) {
            if (e.target === this) closeModal();
        });
    });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeModal();
    });

    function isMobileDevice() {
        return /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
    }

    const passwordInput = document.getElementById('password');
    const confirmPasswordInput = document.getElementById('confirm-password');
    const passwordStrength = document.getElementById('password-strength');
    const passwordMatch = document.getElementById('password-match');
    const collectorSubmit = document.getElementById('collector-submit');
    if (passwordInput && confirmPasswordInput) {
        passwordInput.addEventListener('input', function() {
            const password = this.value;
            let strength = 'Weak';
            let color = '#F44336';
            if (password.length >= 8 && /[A-Z]/.test(password) && /[0-9]/.test(password) && /[!@#$%^&*]/
                .test(
                    password)) {
                strength = 'Strong';
                color = '#4CAF50';
            } else if (password.length >= 6) {
                strength = 'Medium';
                color = '#FF9800';
            }
            if (passwordStrength) {
                passwordStrength.innerHTML =
                    `<i class="fas fa-shield-alt"></i> Password strength: <span style="color: ${color}; font-weight: bold;">${strength}</span>`;
                passwordStrength.style.color = color;
            }
        });
        confirmPasswordInput.addEventListener('input', function() {
            if (passwordMatch) {
                if (this.value !== passwordInput.value) {
                    passwordMatch.innerHTML = '<i class="fas fa-times-circle"></i> Passwords do not match';
                    passwordMatch.style.color = '#F44336';
                    if (collectorSubmit) collectorSubmit.disabled = true;
                } else {
                    passwordMatch.innerHTML = '<i class="fas fa-check-circle"></i> Passwords match';
                    passwordMatch.style.color = '#4CAF50';
                    if (collectorSubmit) collectorSubmit.disabled = false;
                }
            }
        });
    }

    const newPasswordInput = document.getElementById('newPassword');
    const confirmNewPasswordInput = document.getElementById('confirmPassword');
    const newPasswordStrength = document.getElementById('newPasswordStrength');
    const passwordMatchElement = document.getElementById('passwordMatch');
    const passwordSubmitBtn = document.getElementById('passwordSubmitBtn');
    if (newPasswordInput && confirmNewPasswordInput) {
        newPasswordInput.addEventListener('input', function() {
            const password = this.value;
            let strength = 'Weak';
            let strengthClass = 'strength-weak';
            if (password.length >= 8 && /[A-Z]/.test(password) && /[0-9]/.test(password) && /[!@#$%^&*]/
                .test(
                    password)) {
                strength = 'Strong';
                strengthClass = 'strength-strong';
            } else if (password.length >= 6) {
                strength = 'Medium';
                strengthClass = 'strength-medium';
            }
            if (newPasswordStrength) {
                newPasswordStrength.innerHTML =
                    `<i class="fas fa-shield-alt"></i> Password strength: <span class="${strengthClass}">${strength}</span>`;
            }
        });
        confirmNewPasswordInput.addEventListener('input', function() {
            if (passwordMatchElement) {
                if (this.value !== newPasswordInput.value) {
                    passwordMatchElement.innerHTML =
                        '<i class="fas fa-times-circle"></i> Passwords do not match';
                    passwordMatchElement.className = 'password-match match-error';
                    if (passwordSubmitBtn) passwordSubmitBtn.disabled = true;
                } else {
                    passwordMatchElement.innerHTML = '<i class="fas fa-check-circle"></i> Passwords match';
                    passwordMatchElement.className = 'password-match match-success';
                    if (passwordSubmitBtn) passwordSubmitBtn.disabled = false;
                }
            }
        });
    }

    let lastUpdate = Date.now();
    let statsData = {
        today_total: 0,
        month_total: 0,
        today_sold: 0,
        month_sold: 0,
        today_earnings: <?php echo $today_earnings; ?>,
        month_earnings: <?php echo $month_earnings; ?>,
        today_revenue: <?php echo $today_revenue; ?>,
        month_revenue: <?php echo $month_revenue; ?>
    };

    function fetchLiveUpdates() {
        if (document.hidden) return;
        const today = '<?php echo $today; ?>';
        const currentMonth = '<?php echo $current_month; ?>';
        fetch(`live_updates.php?action=get_stats&today=${today}&month=${currentMonth}&last_update=${lastUpdate}`)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    if (document.getElementById('dashboardTab') && document.getElementById('dashboardTab')
                        .classList
                        .contains('active')) {
                        updateStats(data.stats);
                    }
                    if (data.last_update > lastUpdate) {
                        lastUpdate = data.last_update;
                    }
                }
            })
            .catch(error => console.error('Live update error:', error));
    }

    function updateStats(newStats) {
        const todayMilk = document.getElementById('todayMilk');
        const monthMilk = document.getElementById('monthMilk');
        const todaySold = document.getElementById('todaySold');
        const monthSold = document.getElementById('monthSold');
        const totalEarnings = document.getElementById('totalEarnings');
        const monthEarnings = document.getElementById('monthEarnings');
        const todayRevenue = document.getElementById('todayRevenue');
        const monthRevenue = document.getElementById('monthRevenue');
        const settingsTodayMilk = document.getElementById('settingsTodayMilk');
        const settingsMonthMilk = document.getElementById('settingsMonthMilk');
        const settingsTodaySold = document.getElementById('settingsTodaySold');
        const todayCollectionForSale = document.getElementById('todayCollectionForSale');
        if (todayMilk) todayMilk.textContent = parseFloat(newStats.today_total).toFixed(2) + ' L';
        if (monthMilk) monthMilk.textContent = parseFloat(newStats.month_total).toFixed(2) + ' L this month';
        if (todaySold) todaySold.textContent = parseFloat(newStats.today_sold).toFixed(2) + ' L';
        if (monthSold) monthSold.textContent = parseFloat(newStats.month_sold).toFixed(2) + ' L this month';
        if (totalEarnings) totalEarnings.textContent = 'KES ' + parseFloat(newStats.today_earnings).toFixed(2);
        if (monthEarnings) monthEarnings.textContent = 'KES ' + parseFloat(newStats.month_earnings).toFixed(2) +
            ' this month';
        if (todayRevenue) {
            const rev = parseFloat(newStats.today_revenue).toFixed(2);
            todayRevenue.textContent = 'KES ' + rev;
            if (newStats.today_revenue < 0) {
                todayRevenue.classList.add('revenue-negative');
                if (!todayRevenue.innerHTML.includes('(LOSS)')) todayRevenue.innerHTML +=
                    ' <span style="font-size:14px;color:var(--danger);">(LOSS)</span>';
            } else {
                todayRevenue.classList.remove('revenue-negative');
            }
        }
        if (monthRevenue) {
            const rev = parseFloat(newStats.month_revenue).toFixed(2);
            monthRevenue.textContent = 'KES ' + rev + ' this month';
            if (newStats.month_revenue < 0) {
                monthRevenue.classList.add('revenue-negative');
                if (!monthRevenue.innerHTML.includes('(LOSS)')) monthRevenue.innerHTML +=
                    ' <span style="font-size:12px;color:var(--danger);">(LOSS)</span>';
            } else {
                monthRevenue.classList.remove('revenue-negative');
            }
        }
        if (settingsTodayMilk) settingsTodayMilk.textContent = parseFloat(newStats.today_total).toFixed(2) + ' L';
        if (settingsMonthMilk) settingsMonthMilk.textContent = parseFloat(newStats.month_total).toFixed(2) + ' L';
        if (settingsTodaySold) settingsTodaySold.textContent = parseFloat(newStats.today_sold).toFixed(2) + ' L';
        if (todayCollectionForSale) todayCollectionForSale.textContent = parseFloat(newStats.today_total).toFixed(
                2) +
            ' L';
    }

    window.addEventListener('load', function() {
        updateStats(statsData);
        const sessionMsg = document.getElementById('sessionMessage');
        if (sessionMsg && sessionMsg.dataset.type === 'success') {
            setTimeout(() => {
                sessionMsg.style.transition = 'opacity 0.5s';
                sessionMsg.style.opacity = '0';
                setTimeout(() => {
                    sessionMsg.style.display = 'none';
                }, 500);
            }, 5000);
        }
        setInterval(fetchLiveUpdates, 30000);

        function adjustTableForMobile() {
            const isMobile = window.innerWidth < 768;
            document.querySelectorAll('.mobile-hide').forEach(el => {
                el.style.display = isMobile ? 'none' : 'table-cell';
            });
            document.querySelectorAll('.desktop-only').forEach(el => {
                el.style.display = isMobile ? 'none' : 'inline';
            });
        }
        adjustTableForMobile();
        window.addEventListener('resize', adjustTableForMobile);
        // ====== REMOVED sessionStorage restore block ======
        // ====== REMOVED sessionStorage save block ======
        const reportContentSelect = document.querySelector('select[name="report_content"]');
        const routeFilterGroup = document.getElementById('routeFilterGroup');
        const earningsCheckboxGroup = document.getElementById('earningsCheckboxGroup');
        const reportInfo = document.getElementById('reportInfo');
        const reportDescription = document.getElementById('reportDescription');

        function updateReportOptions() {
            if (reportContentSelect.value === 'sales') {
                routeFilterGroup.style.display = 'none';
                earningsCheckboxGroup.style.display = 'none';
                reportDescription.innerHTML = `
                        <li><strong>Daily Sales:</strong> Date, Quantity, Price/L, Total Amount, Farmer Earnings, Revenue</li>
                        <li><strong>Summary:</strong> Total quantity, total sales amount, total farmer earnings, total revenue for the period</li>
                    `;
            } else {
                routeFilterGroup.style.display = 'block';
                earningsCheckboxGroup.style.display = 'block';
                reportDescription.innerHTML = `
                        <li><strong>Farmer Information:</strong> Name, ID, Route</li>
                        <li><strong>Daily Quantities:</strong> Milk collected each day for each farmer</li>
                        <li><strong>Route Information:</strong> Route name (can be hidden)</li>
                        <li><strong>Earnings Calculation:</strong> Total earnings for the report period</li>
                        <li><strong>Debt In Period:</strong> Total debt incurred during the report period</li>
                        <li><strong>Net Payable:</strong> Earnings minus debt in period</li>
                        <li><strong>Farmer Summary:</strong> Total collection, total earnings, average rate</li>
                        <li><strong>Report Summary:</strong> Overall totals and statistics</li>
                    `;
            }
        }
        if (reportContentSelect) {
            updateReportOptions();
            reportContentSelect.addEventListener('change', updateReportOptions);
        }
    });

    // ====== REMOVED sessionStorage saving on submit ======
    // (The event listener that saved searchQuery is gone)

    function handleReportDownload() {
        const downloadBtn = document.getElementById('downloadBtnText');
        const loadingSpinner = document.getElementById('downloadLoading');
        const reportSubmitBtn = document.getElementById('reportSubmitBtn');
        if (downloadBtn && loadingSpinner && reportSubmitBtn) {
            downloadBtn.style.display = 'none';
            loadingSpinner.style.display = 'block';
            reportSubmitBtn.disabled = true;
        }
        if (isMobileDevice()) {
            const form = document.getElementById('reportForm');
            const iframe = document.createElement('iframe');
            iframe.style.display = 'none';
            iframe.name = 'downloadFrame';
            document.body.appendChild(iframe);
            form.target = 'downloadFrame';
            setTimeout(() => {
                form.submit();
                setTimeout(() => {
                    if (downloadBtn && loadingSpinner && reportSubmitBtn) {
                        downloadBtn.style.display = 'block';
                        loadingSpinner.style.display = 'none';
                        reportSubmitBtn.disabled = false;
                    }
                    closeModal();
                    document.body.removeChild(iframe);
                }, 3000);
            }, 100);
            return false;
        }
        return true;
    }
    document.addEventListener('DOMContentLoaded', () => {
        lucide.createIcons();
    });
    </script>
    <script>
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js');
    }
    </script>
</body>

</html>
<?php $conn->close(); ?>