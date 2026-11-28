<?php
// Start session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Set headers for JSON response
header('Content-Type: application/json');

// Check if user is logged in and is a collector
if (!isset($_SESSION['user_id']) || empty($_SESSION['user_id']) || $_SESSION['role'] !== 'collector') {
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized access. Please log in.'
    ]);
    exit();
}

// Database connection
require_once __DIR__ . '/includes/db.php';

$user_id = $_SESSION['user_id'];
$collector_id = $user_id;

// Get today's date
$today = date('Y-m-d');

// Get selected route from session
$selected_route_id = $_SESSION['selected_route'] ?? 0;

// Get POST data
$farmer_id = isset($_POST['farmer_id']) ? intval($_POST['farmer_id']) : 0;
$qty = isset($_POST['qty']) ? floatval($_POST['qty']) : 0;
$route_id = isset($_POST['route_id']) ? intval($_POST['route_id']) : 0;
$correction_note = isset($_POST['correction_note']) ? trim($_POST['correction_note']) : '';

// VALIDATION CHANGED: Allow 0.0 liters
if ($farmer_id <= 0 || $qty < 0 || $qty > 5000) {
    echo json_encode([
        'success' => false,
        'message' => 'Invalid quantity. Must be between 0 and 5000 liters'
    ]);
    exit();
}

// IMPORTANT: If quantity is 0.0, require a correction note
if ($qty == 0 && empty($correction_note)) {
    echo json_encode([
        'success' => false,
        'message' => 'Please provide a reason when setting quantity to 0 liters (e.g., "Entered by mistake", "Farmer absent", etc.)'
    ]);
    exit();
}

// Check if farmer exists and belongs to selected route
$check_farmer_sql = "SELECT id, name FROM farmers WHERE id = ? AND route_id = ?";
$check_farmer_stmt = $conn->prepare($check_farmer_sql);
$check_farmer_stmt->bind_param("ii", $farmer_id, $route_id);
$check_farmer_stmt->execute();
$farmer_result = $check_farmer_stmt->get_result();

if ($farmer_result->num_rows === 0) {
    echo json_encode([
        'success' => false,
        'message' => 'Farmer not found in selected route'
    ]);
    exit();
}

$farmer = $farmer_result->fetch_assoc();

// Check if milk already collected today by ANY collector
$check_sql = "SELECT id, qty, collector_id FROM milk_collections 
             WHERE farmer_id = ? AND collection_date = ?";
$check_stmt = $conn->prepare($check_sql);
$check_stmt->bind_param("is", $farmer_id, $today);
$check_stmt->execute();
$check_result = $check_stmt->get_result();

$response_data = [
    'success' => false,
    'message' => '',
    'message_type' => 'error',
    'data' => [],
    'stats' => []
];

if ($check_result->num_rows === 0) {
    // No collection yet - insert normally
    $sql = "INSERT INTO milk_collections (farmer_id, collector_id, qty, collection_date, correction_reason) 
            VALUES (?, ?, ?, ?, ?)";
    $stmt = $conn->prepare($sql);
    
    // Add correction reason even for new collections if quantity is 0
    $reason = ($qty == 0) ? $correction_note : '';
    $stmt->bind_param("iidss", $farmer_id, $collector_id, $qty, $today, $reason);
    
    if ($stmt->execute()) {
        // Get collector name
        $collector_sql = "SELECT name FROM users WHERE id = ?";
        $collector_stmt = $conn->prepare($collector_sql);
        $collector_stmt->bind_param("i", $collector_id);
        $collector_stmt->execute();
        $collector_result = $collector_stmt->get_result()->fetch_assoc();
        $collector_name = $collector_result['name'] ?? 'Unknown';
        
        $response_data = [
            'success' => true,
            'message' => "Milk collected successfully! Quantity: " . number_format($qty, 2) . " L",
            'message_type' => 'success',
            'data' => [
                'farmer_id' => $farmer_id,
                'farmer_name' => $farmer['name'],
                'quantity' => $qty,
                'route_id' => $route_id,
                'is_correction' => false,
                'collected_by_name' => $collector_name,
                'is_collected_by_you' => true
            ]
        ];
        
        // Special message for 0.0 liters
        if ($qty == 0) {
            $response_data['message'] = "Record updated: No milk collected. Note: " . htmlspecialchars($correction_note);
            $response_data['message_type'] = 'warning';
        }
        
        error_log("Milk collection inserted successfully for farmer ID: $farmer_id, Qty: $qty");
    } else {
        $response_data['message'] = "Error collecting milk. Please try again.";
        error_log("Error inserting milk collection: " . $stmt->error);
    }
} else {
    // Already collected - check who collected it
    $existing = $check_result->fetch_assoc();
    $existing_collector_id = $existing['collector_id'];
    $existing_qty = $existing['qty'];
    
    // SPECIAL CASE: If both old and new quantities are 0, no need to update
    if ($existing_qty == 0 && $qty == 0) {
        $response_data = [
            'success' => false,
            'message' => "This farmer already has 0 liters recorded for today. No change needed.",
            'message_type' => 'warning'
        ];
        echo json_encode($response_data);
        exit();
    }
    
    if ($existing_collector_id == $collector_id) {
        // Same collector - update quantity
        $update_sql = "UPDATE milk_collections SET qty = ?, corrected_by = ?, 
                      is_correction = TRUE, correction_reason = ? 
                      WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        
        // Build appropriate reason
        if (!empty($correction_note)) {
            $reason = $correction_note;
        } else {
            if ($qty == 0) {
                $reason = "Quantity set to 0 (mistake correction)";
            } elseif ($existing_qty == 0 && $qty > 0) {
                $reason = "Corrected from 0 to " . number_format($qty, 2) . " L";
            } else {
                $reason = "Quantity adjustment from " . number_format($existing_qty, 2) . 
                         " L to " . number_format($qty, 2) . " L";
            }
        }
        
        $update_stmt->bind_param("disi", $qty, $collector_id, $reason, $existing['id']);
        
        if ($update_stmt->execute()) {
            // Get collector name
            $collector_sql = "SELECT name FROM users WHERE id = ?";
            $collector_stmt = $conn->prepare($collector_sql);
            $collector_stmt->bind_param("i", $collector_id);
            $collector_stmt->execute();
            $collector_result = $collector_stmt->get_result()->fetch_assoc();
            $collector_name = $collector_result['name'] ?? 'Unknown';
            
            $response_data = [
                'success' => true,
                'message' => "Milk quantity updated! Previous: " . 
                           number_format($existing_qty, 2) . " L, New: " . 
                           number_format($qty, 2) . " L",
                'message_type' => 'success',
                'data' => [
                    'farmer_id' => $farmer_id,
                    'farmer_name' => $farmer['name'],
                    'quantity' => $qty,
                    'route_id' => $route_id,
                    'is_correction' => true,
                    'corrected_by_name' => $collector_name,
                    'is_collected_by_you' => true
                ]
            ];
            
            // Special message for 0.0 liters
            if ($qty == 0) {
                $response_data['message'] = "Record corrected to 0 liters. Previous: " . 
                                          number_format($existing_qty, 2) . " L. Reason: " . 
                                          htmlspecialchars($reason);
                $response_data['message_type'] = 'warning';
            }
            
            error_log("Milk quantity updated by same collector from $existing_qty to $qty");
        } else {
            $response_data['message'] = "Error updating milk quantity.";
            error_log("Error updating milk collection: " . $update_stmt->error);
        }
    } else {
        // Different collector - create correction entry
        // First, get the other collector's name
        $other_collector_sql = "SELECT name FROM users WHERE id = ?";
        $other_collector_stmt = $conn->prepare($other_collector_sql);
        $other_collector_stmt->bind_param("i", $existing_collector_id);
        $other_collector_stmt->execute();
        $other_collector_result = $other_collector_stmt->get_result();
        $other_collector = $other_collector_result->fetch_assoc();
        
        // Get current collector name
        $current_collector_sql = "SELECT name FROM users WHERE id = ?";
        $current_collector_stmt = $conn->prepare($current_collector_sql);
        $current_collector_stmt->bind_param("i", $collector_id);
        $current_collector_stmt->execute();
        $current_collector_result = $current_collector_stmt->get_result();
        $current_collector = $current_collector_result->fetch_assoc();
        
        // Update the existing record with correction info
        $update_sql = "UPDATE milk_collections 
                      SET qty = ?, corrected_by = ?, original_collector_id = ?,
                      is_correction = TRUE, 
                      correction_reason = ?
                      WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        
        $current_collector_name = $current_collector['name'] ?? 'Unknown';
        $other_collector_name = $other_collector['name'] ?? 'Unknown';
        
        // Build appropriate reason
        if (!empty($correction_note)) {
            $reason = $correction_note;
        } else {
            if ($qty == 0) {
                $reason = "Corrected to 0 by " . $current_collector_name . 
                         " (was " . number_format($existing_qty, 2) . 
                         " L by " . $other_collector_name . ")";
            } else {
                $reason = "Corrected by " . $current_collector_name . 
                         " from " . number_format($existing_qty, 2) . 
                         " L (collected by " . $other_collector_name . 
                         ") to " . number_format($qty, 2) . " L";
            }
        }
        
        $update_stmt->bind_param("diiss", 
            $qty, 
            $collector_id, 
            $existing_collector_id,
            $reason,
            $existing['id']
        );
        
        if ($update_stmt->execute()) {
            $response_data = [
                'success' => true,
                'message' => "Milk collection corrected by " . $current_collector_name . 
                           "! Previous: " . number_format($existing_qty, 2) . 
                           " L by " . $other_collector_name,
                'message_type' => 'warning',
                'data' => [
                    'farmer_id' => $farmer_id,
                    'farmer_name' => $farmer['name'],
                    'quantity' => $qty,
                    'route_id' => $route_id,
                    'is_correction' => true,
                    'collected_by_name' => $other_collector_name,
                    'corrected_by_name' => $current_collector_name,
                    'is_collected_by_you' => false
                ]
            ];
            
            // Special message for 0.0 liters
            if ($qty == 0) {
                $response_data['message'] = "Record corrected to 0 liters by " . 
                                          $current_collector_name . ". Previous: " . 
                                          number_format($existing_qty, 2) . " L by " . 
                                          $other_collector_name;
            }
            
            error_log("Milk collection corrected by different collector from $existing_qty to $qty");
        } else {
            $response_data['message'] = "Error correcting milk collection.";
            error_log("Error correcting milk collection: " . $update_stmt->error);
        }
    }
}

// If successful, get updated stats for the dashboard
if ($response_data['success'] && $selected_route_id > 0) {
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
    
    // Count total farmers in route
    $total_farmers_sql = "SELECT COUNT(*) as total FROM farmers WHERE route_id = ?";
    $total_farmers_stmt = $conn->prepare($total_farmers_sql);
    $total_farmers_stmt->bind_param("i", $selected_route_id);
    $total_farmers_stmt->execute();
    $total_farmers_result = $total_farmers_stmt->get_result()->fetch_assoc();
    
    $today_farmers_route = $today_route_result['farmers'] ?? 0;
    $today_total = $today_route_result['total'] ?? 0;
    $total_farmers_route = $total_farmers_result['total'] ?? 0;
    $remaining_farmers = max(0, $total_farmers_route - $today_farmers_route);
    
    $response_data['stats'] = [
        'today_total' => $today_total,
        'today_farmers_route' => $today_farmers_route,
        'total_farmers_route' => $total_farmers_route,
        'remaining_farmers' => $remaining_farmers
    ];
}

// Close database connection
$conn->close();

// Send JSON response
echo json_encode($response_data);
?>