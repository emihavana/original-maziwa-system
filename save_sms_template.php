<?php
// save_sms_template.php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

require_once __DIR__ . '/includes/db.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $template = $_POST['template'] ?? '';
    
    // Check if setting exists
    $check = $conn->query("SELECT id FROM sms_settings WHERE setting_key = 'daily_sms_template'");
    
    if ($check->num_rows > 0) {
        $stmt = $conn->prepare("UPDATE sms_settings SET setting_value = ? WHERE setting_key = 'daily_sms_template'");
        $stmt->bind_param("s", $template);
    } else {
        $stmt = $conn->prepare("INSERT INTO sms_settings (setting_key, setting_value) VALUES ('daily_sms_template', ?)");
        $stmt->bind_param("s", $template);
    }
    
    $stmt->execute();
    $stmt->close();
    
    $_SESSION['success'] = "SMS template saved successfully!";
}

header('Location: sms_dashboard.php');
exit();
?>