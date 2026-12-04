<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key');

require_once __DIR__ . '/includes/db.php';
$valid_api_key = $env['SEARCH_API_KEY'] ?? '';


// FIRST: try to get API key from query parameter (new method, works even if headers are stripped)
$api_key = $_GET['api_key'] ?? '';

// SECOND: fallback to header (for backward compatibility)
if (!$api_key) {
    $headers = getallheaders();
    $api_key = $headers['X-API-Key'] ?? '';
}

if ($api_key !== $valid_api_key) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON']);
    exit;
}

$farmer_id = (int)($input['farmer_id'] ?? 0);
$amount = (float)($input['amount'] ?? 0);
$reason = trim($input['reason'] ?? '');
$transaction_date = $input['transaction_date'] ?? date('Y-m-d');

if ($farmer_id <= 0 || $amount <= 0 || empty($reason)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Farmer ID, positive amount, and reason are required']);
    exit;
}

$conn->begin_transaction();
try {
    $sql = "INSERT INTO farmer_debt_transactions 
            (farmer_id, amount, transaction_type, reason, transaction_date) 
            VALUES (?, ?, 'debt', ?, ?)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('idss', $farmer_id, $amount, $reason, $transaction_date);
    $stmt->execute();
    $stmt->close();

    $update = "UPDATE farmers SET account_balance = account_balance + ? WHERE id = ?";
    $upd_stmt = $conn->prepare($update);
    $upd_stmt->bind_param('di', $amount, $farmer_id);
    $upd_stmt->execute();
    $upd_stmt->close();

    $conn->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Debt of KES ' . number_format($amount, 2) . ' added to farmer.'
    ]);
} catch (Exception $e) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
$conn->close();
?>