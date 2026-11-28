<?php
// auth.php - Authentication and Authorization Module

// Set basic session security (but don't break existing sessions)
ini_set('session.cookie_httponly', 1);
ini_set('session.use_strict_mode', 1);
ini_set('session.use_only_cookies', 1);

// Security Headers Function
function setSecurityHeaders()
{
    header("X-Frame-Options: DENY");
    header("X-XSS-Protection: 1; mode=block");
    header("X-Content-Type-Options: nosniff");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; font-src 'self' https://cdnjs.cloudflare.com;");
}

// Configure secure session
function configureSecureSession()
{
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.cookie_httponly', 1);
        ini_set('session.cookie_secure', 1); // Use only if using HTTPS
        ini_set('session.use_strict_mode', 1);
        session_start();
    }
}

// Initialize session with security
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Function to check if user is logged in
function isLoggedIn()
{
    return isset($_SESSION['user_id']);
}

// Function to check if user has a specific role
function hasRole($role)
{
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

// Function to check if user is admin
function isAdmin()
{
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

// Function to require authentication
function requireAuth($role = null)
{
    if (!isLoggedIn()) {
        header("Location: login.php");
        exit();
    }

    if ($role !== null && !hasRole($role)) {
        $_SESSION['message'] = "Access denied. Insufficient permissions.";
        $_SESSION['message_type'] = "error";
        header("Location: " . ($_SESSION['role'] === 'collector' ? 'collector.php' : 'index.php'));
        exit();
    }
}

// Function to generate CSRF token
function generateCsrfToken()
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// Function to validate CSRF token
function validateCsrfToken($token)
{
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['message'] = "Security token invalid. Please try again.";
        $_SESSION['message_type'] = "error";
        return false;
    }
    return true;
}

// Function to refresh CSRF token
function refreshCsrfToken()
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Function to login user
function loginUser($user_id, $username, $name, $role, $conn = null)
{
    $_SESSION['user_id'] = $user_id;
    $_SESSION['username'] = $username;
    $_SESSION['name'] = $name;
    $_SESSION['role'] = $role;
    $_SESSION['login_time'] = time();

    // Generate CSRF token on login
    generateCsrfToken();

    return true;
}

// Function to logout user
function logoutUser()
{
    session_unset();
    session_destroy();
}

// Function to get current user info
function getCurrentUser()
{
    return [
        'id' => $_SESSION['user_id'] ?? null,
        'username' => $_SESSION['username'] ?? null,
        'name' => $_SESSION['name'] ?? null,
        'role' => $_SESSION['role'] ?? null
    ];
}

// Function to validate password reset request
function validatePasswordReset($current_password, $new_password, $confirm_password, $conn, $user_id)
{
    $errors = [];

    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
        $errors[] = "All password fields are required!";
    } elseif (strlen($new_password) < 6) {
        $errors[] = "New password must be at least 6 characters!";
    } elseif ($new_password !== $confirm_password) {
        $errors[] = "New passwords do not match!";
    } else {
        // Verify current password
        $user_sql = "SELECT password_hash FROM users WHERE id = ?";
        $user_stmt = $conn->prepare($user_sql);
        if ($user_stmt) {
            $user_stmt->bind_param("i", $user_id);
            $user_stmt->execute();
            $user_result = $user_stmt->get_result();

            if ($user_result->num_rows > 0) {
                $user = $user_result->fetch_assoc();
                if (!password_verify($current_password, $user['password_hash'])) {
                    $errors[] = "Current password is incorrect!";
                }
            } else {
                $errors[] = "User not found!";
            }
            $user_stmt->close();
        } else {
            $errors[] = "Error preparing user query!";
        }
    }

    return $errors;
}

// Function to change password
function changePassword($user_id, $new_password, $conn)
{
    $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT);

    $update_sql = "UPDATE users SET password_hash = ? WHERE id = ?";
    $update_stmt = $conn->prepare($update_sql);

    if ($update_stmt) {
        $update_stmt->bind_param("si", $new_password_hash, $user_id);

        if ($update_stmt->execute()) {
            $update_stmt->close();
            return true;
        } else {
            $update_stmt->close();
            return false;
        }
    }

    return false;
}

// Function to check session timeout (optional)
function checkSessionTimeout($timeout_minutes = 60)
{
    if (isset($_SESSION['login_time'])) {
        $elapsed_time = time() - $_SESSION['login_time'];
        if ($elapsed_time > ($timeout_minutes * 60)) {
            logoutUser();
            header("Location: login.php?timeout=1");
            exit();
        }
    }
}

// Input sanitization function
function sanitizeInput($data)
{
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

// Rate limiting for password reset attempts
function checkPasswordResetRateLimit($user_id, $conn)
{
    // Create table if not exists (run this once)
    $create_table = "CREATE TABLE IF NOT EXISTS password_reset_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        attempt_time DATETIME NOT NULL,
        ip_address VARCHAR(45)
    )";
    $conn->query($create_table);

    $sql = "SELECT COUNT(*) as attempts FROM password_reset_attempts 
            WHERE user_id = ? AND attempt_time > DATE_SUB(NOW(), INTERVAL 1 HOUR)";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $result['attempts'] < 5; // Max 5 attempts per hour
    }
    return true;
}

// Log security events
function logSecurityEvent($user_id, $event_type, $details, $conn)
{
    // Create table if not exists (run this once)
    $create_table = "CREATE TABLE IF NOT EXISTS security_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT,
        event_type VARCHAR(50),
        details TEXT,
        ip_address VARCHAR(45),
        user_agent TEXT,
        created_at DATETIME
    )";
    $conn->query($create_table);

    $sql = "INSERT INTO security_logs (user_id, event_type, details, ip_address, user_agent, created_at) 
            VALUES (?, ?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $stmt->bind_param("issss", $user_id, $event_type, $details, $ip, $user_agent);
        $stmt->execute();
        $stmt->close();
    }
}

// Record password reset attempt
function recordPasswordResetAttempt($user_id, $conn)
{
    $sql = "INSERT INTO password_reset_attempts (user_id, attempt_time, ip_address) 
            VALUES (?, NOW(), ?)";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $stmt->bind_param("is", $user_id, $ip);
        $stmt->execute();
        $stmt->close();
    }
}