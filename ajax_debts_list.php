<?php
// ajax_debts_list.php - Show CURRENT MONTH debt only
require_once __DIR__ . '/includes/db.php';
require_once 'auth.php';

header('Content-Type: application/json');

if (!isLoggedIn() || !isAdmin()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$debt_search = isset($_GET['debt_search']) ? trim($_GET['debt_search']) : '';
$first_day_of_month = date('Y-m-01');
$last_day_of_month = date('Y-m-t');

// Calculate debt added ONLY in current month
$debt_sql = "SELECT f.id, f.name, f.farmer_id, f.phone,
                    COALESCE(SUM(fdt.amount), 0) as month_debt
             FROM farmers f
             LEFT JOIN farmer_debt_transactions fdt 
                 ON f.id = fdt.farmer_id 
                 AND fdt.transaction_type = 'debt'
                 AND fdt.transaction_date BETWEEN ? AND ?
             GROUP BY f.id
             HAVING month_debt > 0";

$stmt = $conn->prepare($debt_sql);
$stmt->bind_param("ss", $first_day_of_month, $last_day_of_month);
$stmt->execute();
$result = $stmt->get_result();

$debt_farmers = [];
while ($row = $result->fetch_assoc()) {
    // Apply search filter if needed
    if (!empty($debt_search)) {
        if (stripos($row['name'], $debt_search) !== false || 
            stripos($row['farmer_id'], $debt_search) !== false ||
            stripos($row['phone'], $debt_search) !== false) {
            $debt_farmers[] = $row;
        }
    } else {
        $debt_farmers[] = $row;
    }
}
$stmt->close();

// Generate HTML (same as before, but showing month_debt)
ob_start();
if (count($debt_farmers) > 0): ?>
<table class="data-table">
    <thead>
        <tr>
            <th>Farmer Name</th>
            <th>Farmer ID</th>
            <th>Phone</th>
            <th>Debt This Month (KES)</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($debt_farmers as $df): ?>
        <tr id="debtRow_<?php echo $df['id']; ?>">
            <td><strong><?php echo htmlspecialchars($df['name'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
            <td><?php echo htmlspecialchars($df['farmer_id'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($df['phone'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><span class="status-badge status-warning">KES <?php echo number_format($df['month_debt'], 2); ?></span>
            </td>
            <td>
                <div class="action-buttons">
                    <button class="btn btn-view" onclick="viewFarmer(<?php echo $df['id']; ?>)">
                        <i class="fas fa-eye"></i> View
                    </button>
                    <button class="btn btn-warning" onclick="openDebtModalGlobal(<?php echo $df['id']; ?>)"
                        style="background-color:#FF9800;color:white;">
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
    <h3>No Debt Added This Month</h3>
    <p><?php echo !empty($debt_search) ? 'No farmers match your search.' : 'No debt records for ' . date('F Y'); ?></p>
</div>
<?php endif;
$html = ob_get_clean();

echo json_encode([
    'success' => true,
    'html' => $html,
    'count' => count($debt_farmers),
    'debt_search' => $debt_search,
    'month' => date('F Y')
]);
$conn->close();
?>