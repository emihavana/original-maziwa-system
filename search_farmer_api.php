<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: https://agrovet.emitechsolutions.co.ke');
header('Access-Control-Allow-Methods: GET, POST');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key'); 
require_once __DIR__ . '/includes/db.php';   // loads $env and $conn

// ---------- API key (from .env) ----------
$valid_api_key = $env['SEARCH_API_KEY'] ?? '';
if ($valid_api_key === '') {
    // Never run with an empty key: an empty request key would match it
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server not configured']);
    exit;
}

// First try the query parameter, then fall back to the header
$api_key = $_GET['api_key'] ?? '';
if (!$api_key) {
    $api_key = $_SERVER['HTTP_X_API_KEY'] ?? '';
}

if (!hash_equals($valid_api_key, (string)$api_key)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// ---------- Search ----------
$query = trim($_GET['query'] ?? '');
if (strlen($query) < 2) {
    echo json_encode(['success' => true, 'farmers' => []]);
    exit;
}

$search = "%{$query}%";
$sql = "SELECT id, farmer_id, name, phone, account_balance,
               (SELECT name FROM routes WHERE routes.id = farmers.route_id) AS route_name
        FROM farmers
        WHERE name LIKE ? OR farmer_id LIKE ? OR phone LIKE ?
        ORDER BY name LIMIT 20";
$stmt = $conn->prepare($sql);
$stmt->bind_param('sss', $search, $search, $search);
$stmt->execute();
$result = $stmt->get_result();

$farmers = [];
while ($row = $result->fetch_assoc()) {
    $farmers[] = [
        'id'           => $row['id'],
        'farmer_id'    => $row['farmer_id'],
        'name'         => $row['name'],
        'phone'        => $row['phone'],
        'route'        => $row['route_name'],
        'current_debt' => (float)$row['account_balance']
    ];
}
$stmt->close();
$conn->close();

echo json_encode(['success' => true, 'farmers' => $farmers]);