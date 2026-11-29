<?php
// sms_dashboard.php - Manual SMS dashboard aligned with sms_cron.php v5 rules
// Single-phone option removed; use "Custom Message" + a route/today bulk for ad-hoc sends.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit();
}

date_default_timezone_set('Africa/Nairobi');
require_once __DIR__ . '/includes/db.php';
$conn->query("SET time_zone = '+03:00'");
set_time_limit(0);


define('HP_API_URL',  $env['HP_API_URL']  ?? 'https://smsportal.hostpinnacle.co.ke/SMSApi/send');
define('HP_API_KEY',  $env['HP_API_KEY']  ?? '');
define('HP_USERID',   $env['HP_USERID']   ?? '');
define('HP_PASSWORD', $env['HP_PASSWORD'] ?? '');
define('HP_SENDERID', $env['HP_SENDERID'] ?? 'DAIRY');
define('BATCH_SIZE',  (int)($env['BATCH_SIZE'] ?? 10));
define('BATCH_DELAY_MICROSEC', (int)($env['BATCH_DELAY_MICROSEC'] ?? 300000));
define('MAX_ATTEMPTS_PER_DAY', (int)($env['MAX_ATTEMPTS_PER_DAY'] ?? 3));
// ---------- CSRF ----------
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ---------- Helpers ----------
function buildSmsHandle($mobile, $message) {
    $payload = ['userid' => HP_USERID, 'password' => HP_PASSWORD, 'mobile' => $mobile, 'msg' => $message, 'senderid' => HP_SENDERID, 'msgType' => 'text', 'duplicatecheck' => 'true', 'output' => 'json', 'sendMethod' => 'quick'];
    $ch = curl_init();
    curl_setopt_array($ch, [CURLOPT_URL => HP_API_URL, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => http_build_query($payload), CURLOPT_HTTPHEADER => ['apikey: ' . HP_API_KEY, 'content-type: application/x-www-form-urlencoded']]);
    return $ch;
}
function parseSmsResponse($response, $curl_error) {
    if ($curl_error) return ['success' => false, 'message' => 'CURL Error: ' . $curl_error, 'raw' => null, 'msgid' => null];
    $result = json_decode($response, true);
    if (isset($result['status']) && strtolower($result['status']) == 'success') return ['success' => true, 'message' => 'Sent successfully', 'msgid' => $result['msgid'] ?? '', 'raw' => $response];
    return ['success' => false, 'message' => $result['message'] ?? $response, 'raw' => $response, 'msgid' => null];
}
function sendSmsBatchConcurrent(array $items) {
    $mh = curl_multi_init(); $handles = [];
    foreach ($items as $i => $item) { $ch = buildSmsHandle($item['mobile'], $item['message']); curl_multi_add_handle($mh, $ch); $handles[$i] = $ch; }
    $running = null;
    do { $status = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $status == CURLM_OK);
    $results = [];
    foreach ($handles as $i => $ch) { $response = curl_multi_getcontent($ch); $error = curl_error($ch); $results[$i] = parseSmsResponse($response, $error); curl_multi_remove_handle($mh, $ch); curl_close($ch); }
    curl_multi_close($mh); return $results;
}
function formatPhone($phone) {
    $phone = preg_replace('/[^0-9]/', '', (string)$phone);
    if (strlen($phone) == 9) return '254' . $phone;
    if (substr($phone, 0, 1) == '0' && strlen($phone) == 10) return '254' . substr($phone, 1);
    if (substr($phone, 0, 3) == '254' && strlen($phone) == 12) return $phone;
    return false;
}
function logSMS($conn, $farmer_id, $farmer_name, $phone, $message, $status, $response, $msg_id, $batch_id) {
    $stmt = $conn->prepare("INSERT INTO sms_logs (farmer_id, farmer_name, phone, message, status, response, api_message_id, batch_id, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param("isssssss", $farmer_id, $farmer_name, $phone, $message, $status, $response, $msg_id, $batch_id);
    $stmt->execute(); $stmt->close();
}
// Returns null when no price is found (same as sms_cron.php v5).
function getMilkPrice($conn, $route_id, $date) {
    static $cache = [];
    $key = $route_id . '|' . $date;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $stmt = $conn->prepare("SELECT price_per_liter FROM milk_prices WHERE (route_id = ? OR route_id IS NULL) AND effective_date <= ? AND is_active = 1 ORDER BY (route_id = ?) DESC, effective_date DESC LIMIT 1");
    $stmt->bind_param("isi", $route_id, $date, $route_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $cache[$key] = ($row ? (float)$row['price_per_liter'] : null);
}
function buildMessage($template, $data) {
    $replacements = ['{farmerName}' => $data['name'], '{today_total}' => number_format($data['today_total'], 2), '{collector}' => $data['collector'], '{route}' => $data['route'], '{rate}' => number_format($data['rate'], 2), '{month_total}' => number_format($data['month_total'], 2), '{month_earn}' => 'KES ' . number_format($data['month_earn'], 2), '{farmer_id}' => $data['farmer_id'], '{date}' => date('d/m/Y')];
    return str_replace(array_keys($replacements), array_values($replacements), $template);
}
function getAlreadySentFarmerIds($conn, $today) {
    $ids = []; $stmt = $conn->prepare("SELECT DISTINCT farmer_id FROM sms_logs WHERE status = 'Sent' AND DATE(sent_at) = ?"); $stmt->bind_param("s", $today); $stmt->execute(); $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) { $ids[(int)$row['farmer_id']] = true; } $stmt->close(); return $ids;
}
// Same failure-history rule the cron uses, so a farmer the cron already gave up
// on today is not retried by a manual bulk send either.
function getTodayFailureInfo($conn, $today) {
    $info = [];
    $sql = "SELECT farmer_id, COUNT(*) AS attempts,
                   COALESCE(SUM(response LIKE 'PERMANENT:%' OR response LIKE 'UNKNOWN:%'), 0) AS blocked
            FROM sms_logs WHERE status = 'Failed' AND DATE(sent_at) = ?
            GROUP BY farmer_id";
    $stmt = $conn->prepare($sql); $stmt->bind_param("s", $today); $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $info[(int)$row['farmer_id']] = ['attempts' => (int)$row['attempts'], 'blocked' => (int)$row['blocked'] > 0];
    }
    $stmt->close();
    return $info;
}

// ---------- POST Actions ----------

// 1. Send SMS (Bulk: today or route only)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['send_sms'])) {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) { $_SESSION['flash_error'] = 'Security check failed.'; header('Location: sms_dashboard.php'); exit(); }

    $send_type = $_POST['send_type'] ?? 'today_farmers';
    $route_id = isset($_POST['route_id']) ? intval($_POST['route_id']) : 0;
    $message_type = $_POST['message_type'] ?? 'template';
    $custom_message = isset($_POST['custom_message']) ? trim($_POST['custom_message']) : '';
    $include_no_milk = isset($_POST['include_no_milk']);
    $resend_anyway = isset($_POST['resend_anyway']);

    if ($send_type === 'route' && $route_id <= 0) { $_SESSION['flash_error'] = 'Please select a route.'; header('Location: sms_dashboard.php'); exit(); }
    if ($message_type === 'custom' && $custom_message === '') { $_SESSION['flash_error'] = 'Custom message cannot be empty.'; header('Location: sms_dashboard.php'); exit(); }

    $template_query = $conn->query("SELECT setting_value FROM sms_settings WHERE setting_key = 'daily_sms_template'");
    $template_row = $template_query ? $template_query->fetch_assoc() : null;
    $default_template = $template_row ? $template_row['setting_value'] : 'Dear {farmerName}, your milk today ({date}): {today_total}L @ KES {rate}/L. Month total: {month_total}L = {month_earn}. Thank you.';
    $template_to_use = ($message_type === 'template') ? $default_template : $custom_message;

    $today = date('Y-m-d'); $current_month = date('Y-m'); $queue = [];

    $sql = "SELECT f.id, f.farmer_id, f.name, f.phone, f.route_id, r.name AS route_name, COALESCE(SUM(mc.qty), 0) AS today_total, MAX(u.name) AS collector_name FROM farmers f LEFT JOIN routes r ON f.route_id = r.id LEFT JOIN milk_collections mc ON mc.farmer_id = f.id AND mc.collection_date = ? LEFT JOIN users u ON mc.collector_id = u.id";
    $types = "s"; $params = [$today];
    if ($send_type === 'route') { $sql .= " WHERE f.route_id = ?"; $types .= "i"; $params[] = $route_id; }
    $sql .= " GROUP BY f.id, f.farmer_id, f.name, f.phone, f.route_id, r.name";
    if ($send_type !== 'route' || !$include_no_milk) { $sql .= " HAVING today_total > 0"; }

    $stmt = $conn->prepare($sql); $stmt->bind_param($types, ...$params); $stmt->execute(); $farmers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    $already_sent = ($message_type === 'template' && !$resend_anyway) ? getAlreadySentFarmerIds($conn, $today) : [];
    $failure_info = getTodayFailureInfo($conn, $today);

    foreach ($farmers as $farmer) {
        if (isset($already_sent[(int)$farmer['id']])) continue;

        $fid = (int)$farmer['id'];
        if (isset($failure_info[$fid]) &&
            ($failure_info[$fid]['blocked'] || $failure_info[$fid]['attempts'] >= MAX_ATTEMPTS_PER_DAY)) {
            continue; // cron gave up on this farmer today; manual bulk respects that
        }

        $phone = formatPhone($farmer['phone'] ?? '');
        if (!$phone) {
            $batch_id = 'manual_' . date('Ymd_His');
            logSMS($conn, $fid, $farmer['name'], $farmer['phone'] ?? '', '', 'Failed',
                   'PERMANENT: Invalid phone number format', null, $batch_id);
            continue;
        }

        $rate = getMilkPrice($conn, $farmer['route_id'], $today);
        if ($rate === null) {
            $batch_id = 'manual_' . date('Ymd_His');
            logSMS($conn, $fid, $farmer['name'], $phone, '', 'Failed',
                   'PERMANENT: No milk price found for route', null, $batch_id);
            continue;
        }

        $ms = $conn->prepare("SELECT COALESCE(SUM(qty),0) AS total FROM milk_collections WHERE farmer_id = ? AND DATE_FORMAT(collection_date,'%Y-%m') = ?"); $ms->bind_param("is", $fid, $current_month); $ms->execute(); $month_total = (float)$ms->get_result()->fetch_assoc()['total']; $ms->close();
        $message = buildMessage($template_to_use, ['name' => $farmer['name'], 'today_total' => (float)$farmer['today_total'], 'collector' => $farmer['collector_name'] ?? 'N/A', 'route' => $farmer['route_name'] ?? '', 'rate' => $rate, 'month_total' => $month_total, 'month_earn' => $month_total * $rate, 'farmer_id' => $farmer['farmer_id']]);
        $queue[] = ['farmer' => $farmer, 'phone' => $phone, 'message' => $message];
    }

    $sent_count = 0; $failed_count = 0; $failed_farmers = []; $batch_id = 'manual_' . date('Ymd_His'); $batches = array_chunk($queue, BATCH_SIZE);
    foreach ($batches as $batch_num => $batch) {
        $items = array_map(function ($q) { return ['mobile' => $q['phone'], 'message' => $q['message']]; }, $batch);
        $results = sendSmsBatchConcurrent($items);
        foreach ($batch as $i => $q) {
            $farmer = $q['farmer']; $result = $results[$i]; $status = $result['success'] ? 'Sent' : 'Failed'; $resp = $result['raw'] ?? $result['message']; $msg_id = $result['msgid'] ?? null;
            logSMS($conn, $farmer['id'], $farmer['name'], $q['phone'], $q['message'], $status, $resp, $msg_id, $batch_id);
            if ($result['success']) $sent_count++; else { $failed_count++; $failed_farmers[] = ['name' => $farmer['name'], 'reason' => $result['message']]; }
        }
        if ($batch_num < count($batches) - 1) usleep(BATCH_DELAY_MICROSEC);
    }

    $details = json_encode(['sent' => $sent_count, 'failed' => $failed_count, 'failed_list' => $failed_farmers, 'batch' => $batch_id]);
    $log_notify = $conn->prepare("INSERT INTO notification_logs (sent_date, notification_type, total_sent, total_failed, details) VALUES (NOW(), 'manual_sms', ?, ?, ?)");
    $log_notify->bind_param("iis", $sent_count, $failed_count, $details); $log_notify->execute(); $log_notify->close();

    $_SESSION['flash_success'] = "SMS done. Sent: $sent_count, Failed: $failed_count";
    if ($failed_count > 0) $_SESSION['flash_error'] = "Failed: " . implode(', ', array_column(array_slice($failed_farmers, 0, 3), 'name'));
    header('Location: sms_dashboard.php'); exit();
}

// 2. Test Email
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['test_email'])) {
$cfg_file = __DIR__ . '/includes/mail_config.php';
$lib      = __DIR__ . '/lib/PHPMailer/src/';
    if (file_exists($cfg_file) && file_exists($lib . 'PHPMailer.php')) {
        try {
            $cfg = require $cfg_file;
            require_once $lib . 'Exception.php';
            require_once $lib . 'PHPMailer.php';
            require_once $lib . 'SMTP.php';

            $to = defined('ADMIN_EMAIL') ? ADMIN_EMAIL : ($env['ADMIN_EMAIL'] ?? '');
            if ($to === '') {
                throw new RuntimeException('ADMIN_EMAIL is not set in .env');
            }

            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $cfg['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $cfg['username'];
            $mail->Password   = $cfg['password'];
            $mail->Port       = (int)$cfg['port'];
            $mail->SMTPSecure = ((int)$cfg['port'] === 465) ? 'ssl' : 'tls';
            $mail->setFrom($cfg['from_address'], $cfg['from_name']);
            $mail->addAddress($to);
            $mail->Subject = 'SMS Dashboard Test Email';
            $mail->Body    = 'HI Emillio!!.';
            $mail->send();

            $_SESSION['flash_success'] = "Test email sent successfully!";
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = "Email failed: " . $e->getMessage();
        }
    } else {
        $_SESSION['flash_error'] = "mail_config.php or PHPMailer missing.";
    }
    header('Location: sms_dashboard.php');
    exit();
}

// Fetch Data for UI
$cron_logs = [];
$log_file = __DIR__ . '/logs/sms_cron.log';
if (!file_exists($log_file) || filesize($log_file) === 0) {
    $alt = __DIR__ . '/logs/sms_cron_out.log';
    if (file_exists($alt) && filesize($alt) > 0) $log_file = $alt;
}
if (file_exists($log_file)) {
    $lines = file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $cron_logs = array_reverse(array_slice($lines, -50));
}
$today = date('Y-m-d');
$stmt = $conn->prepare("SELECT COUNT(DISTINCT farmer_id) AS count FROM milk_collections WHERE collection_date = ?"); $stmt->bind_param("s", $today); $stmt->execute(); $today_milk = $stmt->get_result()->fetch_assoc()['count'] ?? 0; $stmt->close();
$today_sent = $conn->query("SELECT COUNT(*) AS count FROM sms_logs WHERE DATE(sent_at) = CURDATE() AND status = 'Sent'")->fetch_assoc()['count'];
$today_failed = $conn->query("SELECT COUNT(*) AS count FROM sms_logs WHERE DATE(sent_at) = CURDATE() AND status = 'Failed'")->fetch_assoc()['count'];
$total_farmers = $conn->query("SELECT COUNT(*) AS count FROM farmers")->fetch_assoc()['count'];
$routes = $conn->query("SELECT id, name FROM routes ORDER BY name");
$template_res = $conn->query("SELECT setting_value FROM sms_settings WHERE setting_key = 'daily_sms_template'"); $current_template = $template_res ? ($template_res->fetch_assoc()['setting_value'] ?? '') : '';
$recent_logs = $conn->query("SELECT * FROM sms_logs ORDER BY sent_at DESC LIMIT 50");
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SMS Dashboard</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
    }

    body {
        font-family: 'Segoe UI', sans-serif;
        background: #f5f7fb;
        padding: 15px;
        color: #333;
    }

    .container {
        width: 100%;
        max-width: 1600px;
        margin: 0 auto;
    }

    .header {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        padding: 20px;
        border-radius: 12px;
        margin-bottom: 20px;
    }

    .header h1 {
        font-size: 22px;
        margin-bottom: 5px;
    }

    .header p {
        opacity: 0.9;
        font-size: 13px;
        margin-bottom: 15px;
    }

    .btn-home {
        background: white;
        color: #764ba2;
        text-decoration: none;
        display: inline-block;
        padding: 8px 15px;
        border-radius: 8px;
        font-weight: bold;
        font-size: 14px;
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 10px;
        margin-bottom: 20px;
    }

    .stat-card {
        background: white;
        border-radius: 10px;
        padding: 15px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
        text-align: center;
    }

    .stat-card i {
        font-size: 24px;
        margin-bottom: 8px;
    }

    .stat-card .value {
        font-size: 22px;
        font-weight: bold;
        margin: 5px 0;
    }

    .stat-card .label {
        color: #666;
        font-size: 12px;
    }

    .card {
        background: white;
        border-radius: 12px;
        box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        margin-bottom: 20px;
        overflow: hidden;
    }

    .card-header {
        background: #f8f9fa;
        padding: 15px;
        border-bottom: 1px solid #e9ecef;
        font-weight: 600;
        font-size: 16px;
    }

    .card-header i {
        margin-right: 8px;
        color: #667eea;
    }

    .card-body {
        padding: 15px;
    }

    .form-group {
        margin-bottom: 15px;
    }

    label {
        display: block;
        margin-bottom: 6px;
        font-weight: 500;
        font-size: 14px;
    }

    select,
    input[type="text"],
    textarea {
        width: 100%;
        padding: 12px;
        border: 1px solid #ddd;
        border-radius: 8px;
        font-size: 14px;
    }

    select:focus,
    input:focus,
    textarea:focus {
        outline: none;
        border-color: #667eea;
    }

    textarea {
        resize: vertical;
        min-height: 100px;
    }

    .btn {
        display: block;
        width: 100%;
        padding: 14px;
        border: none;
        border-radius: 8px;
        cursor: pointer;
        font-size: 15px;
        font-weight: bold;
        text-align: center;
        transition: 0.3s;
        margin-top: 10px;
    }

    .btn-primary {
        background: #667eea;
        color: white;
    }

    .btn-dark {
        background: #1e293b;
        color: white;
    }

    .btn:hover {
        opacity: 0.9;
    }

    .radio-group {
        display: flex;
        flex-direction: column;
        gap: 10px;
        margin-top: 5px;
    }

    .radio-group label,
    .check-label {
        display: flex;
        align-items: center;
        gap: 10px;
        font-weight: normal;
        cursor: pointer;
        font-size: 14px;
    }

    .alert {
        padding: 12px 15px;
        border-radius: 8px;
        margin-bottom: 20px;
        font-size: 14px;
    }

    .alert-success {
        background: #d1fae5;
        color: #065f46;
    }

    .alert-danger {
        background: #fee2e2;
        color: #991b1b;
    }

    .table-container {
        overflow-x: auto;
        width: 100%;
    }

    .table {
        width: 100%;
        border-collapse: collapse;
        min-width: 600px;
    }

    .table th,
    .table td {
        padding: 12px 10px;
        text-align: left;
        border-bottom: 1px solid #e9ecef;
        font-size: 13px;
    }

    .table th {
        background: #f8f9fa;
        font-weight: 600;
    }

    .badge {
        display: inline-block;
        padding: 4px 8px;
        border-radius: 12px;
        font-size: 11px;
        font-weight: bold;
    }

    .badge-success {
        background: #d1fae5;
        color: #065f46;
    }

    .badge-danger {
        background: #fee2e2;
        color: #991b1b;
    }

    .log-box {
        background: #0f172a;
        color: #38bdf8;
        font-family: monospace;
        padding: 15px;
        border-radius: 8px;
        max-height: 250px;
        overflow-y: auto;
        font-size: 12px;
        line-height: 1.5;
    }

    .log-line {
        white-space: pre-wrap;
        word-wrap: break-word;
        border-bottom: 1px solid #1e293b;
        padding: 2px 0;
    }

    .log-empty {
        color: #94a3b8;
        font-style: italic;
    }

    .flex-tools {
        display: flex;
        flex-direction: column;
        gap: 20px;
    }

    @media (min-width: 768px) {
        .stats-grid {
            grid-template-columns: repeat(4, 1fr);
        }

        .radio-group {
            flex-direction: row;
            gap: 20px;
        }

        .btn {
            display: inline-block;
            width: auto;
            padding: 12px 24px;
        }

        .flex-tools {
            flex-direction: row;
        }

        .flex-tools>div {
            flex: 1;
        }

        .header h1 {
            font-size: 26px;
        }

        .table th,
        .table td {
            font-size: 14px;
            padding: 12px;
        }
    }
    </style>
</head>

<body>
    <div class="container">
        <div class="header">
            <h1><i class="fas fa-sms"></i> SMS Dashboard</h1>
            <p>Manage bulk SMS, monitor cron tasks, and track delivery status.</p>
            <a href="index.php" class="btn-home"><i class="fas fa-home"></i> Back to Home</a>
        </div>

        <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success">
            <?php echo htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div>
        <?php endif; ?>
        <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger">
            <?php echo htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card"><i class="fas fa-tint" style="color:#3b82f6;"></i>
                <div class="value"><?php echo (int)$today_milk; ?></div>
                <div class="label">With Milk Today</div>
            </div>
            <div class="stat-card"><i class="fas fa-check-circle" style="color:#10b981;"></i>
                <div class="value"><?php echo (int)$today_sent; ?></div>
                <div class="label">Sent Today</div>
            </div>
            <div class="stat-card"><i class="fas fa-times-circle" style="color:#ef4444;"></i>
                <div class="value"><?php echo (int)$today_failed; ?></div>
                <div class="label">Failed Today</div>
            </div>
            <div class="stat-card"><i class="fas fa-users" style="color:#f59e0b;"></i>
                <div class="value"><?php echo (int)$total_farmers; ?></div>
                <div class="label">Total Farmers</div>
            </div>
        </div>

        <!-- Send SMS Card -->
        <div class="card">
            <div class="card-header"><i class="fas fa-paper-plane"></i> Send Bulk SMS</div>
            <div class="card-body">
                <form method="POST" action="" id="smsForm">
                    <input type="hidden" name="csrf_token"
                        value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                    <div class="form-group">
                        <label>Send To:</label>
                        <div class="radio-group">
                            <label><input type="radio" name="send_type" value="today_farmers" checked
                                    onchange="toggleForm()"> Farmers with Today's Milk</label>
                            <label><input type="radio" name="send_type" value="route" onchange="toggleForm()"> Farmers
                                by Route</label>
                        </div>
                    </div>

                    <div class="form-group" id="routeGroup" style="display: none;">
                        <label>Select Route:</label>
                        <select name="route_id" id="route_id">
                            <option value="">-- Select Route --</option>
                            <?php while ($route = $routes->fetch_assoc()): ?>
                            <option value="<?php echo (int)$route['id']; ?>">
                                <?php echo htmlspecialchars($route['name']); ?></option>
                            <?php endwhile; ?>
                        </select>
                        <label class="check-label" style="margin-top: 10px;">
                            <input type="checkbox" name="include_no_milk" value="1"> Include farmers with no milk today
                        </label>
                    </div>

                    <div class="form-group">
                        <label>Message Type:</label>
                        <div class="radio-group">
                            <label><input type="radio" name="message_type" value="template" checked
                                    onchange="toggleMessageType()"> Use Template</label>
                            <label><input type="radio" name="message_type" value="custom"
                                    onchange="toggleMessageType()"> Custom Message</label>
                        </div>
                    </div>

                    <div class="form-group" id="customMessageGroup" style="display: none;">
                        <label>Custom Message:</label>
                        <textarea name="custom_message" rows="4" placeholder="Type message here..."></textarea>
                    </div>

                    <div class="form-group" id="resendGroup">
                        <label class="check-label">
                            <input type="checkbox" name="resend_anyway" value="1"> Resend to farmers already texted
                            today
                        </label>
                    </div>

                    <button type="submit" name="send_sms" class="btn btn-primary"
                        onclick="return confirm('Send SMS? This uses credits.')">
                        <i class="fas fa-paper-plane"></i> Send SMS Now
                    </button>
                </form>
            </div>
        </div>

        <!-- System & Email Tools -->
        <div class="card">
            <div class="card-header"><i class="fas fa-envelope"></i> System Tools</div>
            <div class="card-body flex-tools">
                <div>
                    <h3 style="font-size: 16px; margin-bottom: 10px;">Test Email (SMTP)</h3>
                    <p style="color: #666; font-size: 13px; margin-bottom: 10px;">Send a test email to ensure the cron
                        reports are working.</p>
                    <form method="POST" action="">
                        <button type="submit" name="test_email" class="btn btn-dark" style="margin-top: 0;"><i
                                class="fas fa-paper-plane"></i> Send Test Email</button>
                    </form>
                </div>

                <div>
                    <h3 style="font-size: 16px; margin-bottom: 10px;">Cron Log Viewer</h3>
                    <div class="log-box">
                        <?php
                    if (empty($cron_logs)) {
                        echo '<div class="log-empty">No logs found in logs/sms_cron.log or logs/sms_cron_out.log.</div>';
                    } else {
                        foreach ($cron_logs as $line) {
                            echo '<div class="log-line">' . htmlspecialchars($line) . '</div>';
                        }
                    }
                    ?>
                    </div>
                    <p style="color:#666; font-size:12px; margin-top:8px;">
                        Reading: <code><?php echo htmlspecialchars(basename($log_file)); ?></code>
                    </p>
                </div>
            </div>
        </div>

        <!-- SMS Template Settings -->
        <div class="card">
            <div class="card-header"><i class="fas fa-edit"></i> SMS Template Settings</div>
            <div class="card-body">
                <form method="POST" action="save_sms_template.php">
                    <div class="form-group">
                        <label>Daily Template (used by cron):</label>
                        <textarea name="template" rows="4"
                            style="font-family: monospace;"><?php echo htmlspecialchars($current_template); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Template</button>
                </form>
            </div>
        </div>

        <!-- Recent SMS Logs -->
        <div class="card">
            <div class="card-header"><i class="fas fa-history"></i> Recent SMS Logs</div>
            <div class="card-body">
                <div class="table-container">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Farmer</th>
                                <th>Phone</th>
                                <th>Status</th>
                                <th>Message</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($recent_logs && $recent_logs->num_rows > 0): ?>
                            <?php while ($log = $recent_logs->fetch_assoc()): ?>
                            <tr>
                                <td><?php echo date('d/m H:i', strtotime($log['sent_at'])); ?></td>
                                <td><?php echo htmlspecialchars($log['farmer_name']); ?></td>
                                <td><?php echo htmlspecialchars($log['phone']); ?></td>
                                <td><span
                                        class="badge <?php echo $log['status'] == 'Sent' ? 'badge-success' : 'badge-danger'; ?>"><?php echo htmlspecialchars($log['status']); ?></span>
                                </td>
                                <td><?php echo htmlspecialchars(substr($log['message'], 0, 30)); ?>...</td>
                            </tr>
                            <?php endwhile; ?>
                            <?php else: ?>
                            <tr>
                                <td colspan="5" style="text-align: center;">No logs found</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script>
    function toggleForm() {
        var type = document.querySelector('input[name="send_type"]:checked').value;
        document.getElementById('routeGroup').style.display = (type === 'route') ? 'block' : 'none';
    }

    function toggleMessageType() {
        var isCustom = document.querySelector('input[name="message_type"]:checked').value === 'custom';
        document.getElementById('customMessageGroup').style.display = isCustom ? 'block' : 'none';
        document.getElementById('resendGroup').style.display = isCustom ? 'none' : 'block';
    }
    </script>
</body>

</html>