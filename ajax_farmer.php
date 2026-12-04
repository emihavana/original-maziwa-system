<?php
/**
 * AJAX endpoint for Farmer Operations
 * Handles add, edit, delete, view actions and returns JSON.
 */

require_once __DIR__ . '/includes/db.php';
require_once 'auth.php';



// Authentication check
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// CSRF validation (token must be sent in POST data)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!validateCsrfToken($csrf_token)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'CSRF token validation failed']);
        exit;
    }
}

// Helper function to generate farmer ID (copied from index.php)
function generateFarmerId($conn) {
    $sql = "SELECT farmer_id FROM farmers WHERE farmer_id REGEXP '^F[0-9]+$' ORDER BY CAST(SUBSTRING(farmer_id, 2) AS UNSIGNED) DESC LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 'F0001';
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $last_id = $row['farmer_id'];
        preg_match('/F(\d+)/', $last_id, $matches);
        $next_number = isset($matches[1]) ? intval($matches[1]) + 1 : 1;
    } else {
        $next_number = 1;
    }
    $stmt->close();
    return 'F' . str_pad($next_number, 4, '0', STR_PAD_LEFT);
}
// Convert 07XXXXXXXX, 01XXXXXXXX, 7XXXXXXXX, +2547XXXXXXXX etc. to 2547XXXXXXXX.
// Returns false if it is not a valid Kenyan mobile number.
function normalizePhone($phone) {
    $d = preg_replace('/\D/', '', (string) $phone);
    if (preg_match('/^0([71]\d{8})$/', $d, $m)) return '254' . $m[1];
    if (preg_match('/^([71]\d{8})$/', $d, $m))  return '254' . $m[1];
    if (preg_match('/^254[71]\d{8}$/', $d))     return $d;
    return false;
}

// Determine action
$action = $_REQUEST['action'] ?? '';

switch ($action) {
    case 'add':
        // Add new farmer
        $farmer_id = generateFarmerId($conn);
        $name = trim($_POST['name'] ?? '');
        $national_id = trim($_POST['national_id'] ?? '');
        $route_id = intval($_POST['route_id'] ?? 0);
        $phone = trim($_POST['phone'] ?? '');
        $national_id = $national_id === '' ? null : $national_id;
        $phone = $phone === '' ? null : $phone;


if (empty($name) || $route_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Farmer Name and Route are required']);
    exit;
}

// Phone is optional, but if given it must be a valid Kenyan mobile number.
if ($phone !== null) {
    $phone = normalizePhone($phone);
    if ($phone === false) {
        echo json_encode(['success' => false, 'message' => 'Enter a valid Kenyan mobile number, e.g. 0712345678']);
        exit;
    }
}
 // Check duplicate phone
        if (!empty($phone)) {
            $check_sql = "SELECT id FROM farmers WHERE phone = ?";
            $check_stmt = $conn->prepare($check_sql);
            if ($check_stmt) {
                $check_stmt->bind_param("s", $phone);
                $check_stmt->execute();
                if ($check_stmt->get_result()->num_rows > 0) {
                    echo json_encode(['success' => false, 'message' => 'Phone number already exists']);
                    $check_stmt->close();
                    exit;
                }
                $check_stmt->close();
            }
        }

        // Check duplicate national ID if provided
        if (!empty($national_id)) {
            $check_sql = "SELECT id FROM farmers WHERE national_id = ?";
            $check_stmt = $conn->prepare($check_sql);
            if ($check_stmt) {
                $check_stmt->bind_param("s", $national_id);
                $check_stmt->execute();
                if ($check_stmt->get_result()->num_rows > 0) {
                    echo json_encode(['success' => false, 'message' => 'National ID already exists']);
                    $check_stmt->close();
                    exit;
                }
                $check_stmt->close();
            }
        }

        // Insert farmer
        $sql = "INSERT INTO farmers (farmer_id, name, national_id, route_id, phone) VALUES (?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Database error']);
            exit;
        }
        $stmt->bind_param("sssis", $farmer_id, $name, $national_id, $route_id, $phone);
        if ($stmt->execute()) {
            echo json_encode([
                'success' => true,
                'message' => 'Farmer added successfully with ID: ' . htmlspecialchars($farmer_id),
                'farmer_id' => $farmer_id,
                'id' => $stmt->insert_id
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error adding farmer']);
        }
        $stmt->close();
        break;

    case 'edit':
        // Edit existing farmer
        $farmer_id = intval($_POST['farmer_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $national_id = trim($_POST['national_id'] ?? '');
        $route_id = intval($_POST['route_id'] ?? 0);
        $phone = trim($_POST['phone'] ?? '');
        $national_id = $national_id === '' ? null : $national_id;
        $phone = $phone === '' ? null : $phone;

    if ($phone !== null) {
    $phone = normalizePhone($phone);
    if ($phone === false) {
        echo json_encode(['success' => false, 'message' => 'Enter a valid Kenyan mobile number, e.g. 0712345678']);
        exit;
    }
}

        if (empty($name) || $route_id <= 0 || $farmer_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Farmer Name, Route, and ID are required']);
            exit;
        }

        // Check duplicate phone (excluding current farmer)
        if (!empty($phone)) {
            $check_sql = "SELECT id FROM farmers WHERE phone = ? AND id != ?";
            $check_stmt = $conn->prepare($check_sql);
            if ($check_stmt) {
                $check_stmt->bind_param("si", $phone, $farmer_id);
                $check_stmt->execute();
                if ($check_stmt->get_result()->num_rows > 0) {
                    echo json_encode(['success' => false, 'message' => 'Phone number already exists']);
                    $check_stmt->close();
                    exit;
                }
                $check_stmt->close();
            }
        }

        // Check duplicate national ID (excluding current farmer)
        if (!empty($national_id)) {
            $check_sql = "SELECT id FROM farmers WHERE national_id = ? AND id != ?";
            $check_stmt = $conn->prepare($check_sql);
            if ($check_stmt) {
                $check_stmt->bind_param("si", $national_id, $farmer_id);
                $check_stmt->execute();
                if ($check_stmt->get_result()->num_rows > 0) {
                    echo json_encode(['success' => false, 'message' => 'National ID already exists']);
                    $check_stmt->close();
                    exit;
                }
                $check_stmt->close();
            }
        }

        $sql = "UPDATE farmers SET name = ?, national_id = ?, route_id = ?, phone = ? WHERE id = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Database error']);
            exit;
        }
        $stmt->bind_param("ssisi", $name, $national_id, $route_id, $phone, $farmer_id);
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Farmer updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Error updating farmer']);
        }
        $stmt->close();
        break;
case 'delete':
    // Delete a farmer only if they have no milk in the last 2 months
    $farmer_id = intval($_POST['farmer_id'] ?? 0);
    if ($farmer_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid farmer ID']);
        exit;
    }

    $months_back = 2;
    $cutoff_date = date('Y-m-01', strtotime("-{$months_back} months"));
    $today = date('Y-m-d');

    try {
        // 1. Block if there is recent milk
        $stmt = $conn->prepare("SELECT COUNT(*) AS count FROM milk_collections
                                WHERE farmer_id = ? AND collection_date BETWEEN ? AND ?");
        $stmt->bind_param("iss", $farmer_id, $cutoff_date, $today);
        $stmt->execute();
        $recent = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($recent['count'] > 0) {
            echo json_encode([
                'success' => false,
                'message' => "Cannot delete farmer with milk collections in the last {$months_back} months"
            ]);
            exit;
        }

        // 2. Delete the farmer and their old records together (all or nothing)
        $conn->begin_transaction();

        foreach (['farmer_debt_transactions', 'milk_collections'] as $table) {
            $stmt = $conn->prepare("DELETE FROM `{$table}` WHERE farmer_id = ?");
            $stmt->bind_param("i", $farmer_id);
            $stmt->execute();
            $stmt->close();
        }

        $stmt = $conn->prepare("DELETE FROM farmers WHERE id = ?");
        $stmt->bind_param("i", $farmer_id);
        $stmt->execute();
        $deleted = $stmt->affected_rows;
        $stmt->close();

        $conn->commit();

        echo json_encode($deleted > 0
            ? ['success' => true, 'message' => 'Farmer deleted successfully']
            : ['success' => false, 'message' => 'Farmer not found']);
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Farmer delete failed: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not delete farmer. Please try again.']);
    }
    break;

    case 'view':
        // Get farmer details for editing (or viewing in modal)
        $farmer_id = intval($_GET['farmer_id'] ?? $_POST['farmer_id'] ?? 0);
        if ($farmer_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid farmer ID']);
            exit;
        }

        $sql = "SELECT f.*, r.name as route_name FROM farmers f LEFT JOIN routes r ON f.route_id = r.id WHERE f.id = ?";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Database error']);
            exit;
        }
        $stmt->bind_param("i", $farmer_id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'Farmer not found']);
            $stmt->close();
            exit;
        }
        $farmer = $result->fetch_assoc();
        $stmt->close();

        // Sanitize output
        $farmer['name'] = htmlspecialchars($farmer['name']);
        $farmer['farmer_id'] = htmlspecialchars($farmer['farmer_id']);
        $farmer['national_id'] = htmlspecialchars($farmer['national_id'] ?? '');
        $farmer['phone'] = htmlspecialchars($farmer['phone'] ?? '');
        $farmer['route_name'] = htmlspecialchars($farmer['route_name'] ?? '');

        echo json_encode(['success' => true, 'farmer' => $farmer]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}

$conn->close();