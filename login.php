<?php
/**
 * Milk Collection System - Login with Lockout Timer
 * Production-ready version (Sizing optimized)
 */

// ====================
// 1. SECURITY SETUP
// ====================
session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'use_strict_mode' => true
]);

// Hide errors in production
ini_set('display_errors', 0);

// Security headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: strict-origin-when-cross-origin");

// Database connection
require_once __DIR__ . '/includes/db.php';

// Generate CSRF token if not exists
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Store token generation time
if (empty($_SESSION['csrf_token_time'])) {
    $_SESSION['csrf_token_time'] = time();
}

// ====================
// 2. REDIRECT LOGGED-IN USERS
// ====================
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'superadmin') {
        header("Location: superadmin.php");
        exit;
    } elseif ($_SESSION['role'] === 'admin') {
         header("Location: index.php");
        exit;
    }else {
       header("Location: collector.php");
        exit;
    }
}

// ====================
// 3. CSRF VALIDATION FUNCTIONS
// ====================
function validateCsrfToken($token, $maxAge = 3600) {
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        return false;
    }
    if (isset($_SESSION['csrf_token_time'])) {
        $tokenAge = time() - $_SESSION['csrf_token_time'];
        if ($tokenAge > $maxAge) {
            unset($_SESSION['csrf_token'], $_SESSION['csrf_token_time']);
            return false;
        }
    }
    return true;
}

function regenerateCsrfToken() {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['csrf_token_time'] = time();
    return $_SESSION['csrf_token'];
}

// ====================
// 4. INITIALIZE VARIABLES
// ====================
$error = '';
$username_value = '';
$attempts_display = '';
$is_locked = false;
$lock_time_remaining = 0;
$lock_end_time = 0;

// Christmas decorations: shown 1 Dec to 5 Jan (add ?xmas=1 to the URL to preview any time)
$xmas_month = (int) date('n');
$xmas_day = (int) date('j');
$show_xmas = $xmas_month === 12 || ($xmas_month === 1 && $xmas_day <= 5) || isset($_GET['xmas']);

// ====================
// 5. CHECK LOCKOUT STATUS
// ====================
$ip = $_SERVER['REMOTE_ADDR'];
$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
$lockout_identifier = hash('sha256', $ip . $user_agent);
$attempts_key = 'login_attempts_' . $lockout_identifier;

if (!isset($_SESSION[$attempts_key])) {
    $_SESSION[$attempts_key] = ['count' => 0, 'time' => time()];
}

if ($_SESSION[$attempts_key]['count'] >= 5) {
    $lock_duration = 300;
    $time_since_lock = time() - $_SESSION[$attempts_key]['time'];
    if ($time_since_lock < $lock_duration) {
        $is_locked = true;
        $lock_time_remaining = $lock_duration - $time_since_lock;
        $lock_end_time = $_SESSION[$attempts_key]['time'] + $lock_duration;
    } else {
        $_SESSION[$attempts_key] = ['count' => 0, 'time' => time()];
    }
}

// ====================
// 6. HANDLE LOGIN FORM
// ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_locked) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!validateCsrfToken($csrf_token)) {
        $error = "Security token invalid or expired. Please refresh the page and try again.";
        regenerateCsrfToken();
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $username_value = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
        
        if (empty($username) || empty($password)) {
            $error = "Please enter both username and password";
        } else {
            $login_result = attempt_login($username, $password, $conn);
            if ($login_result['success']) {
                $_SESSION[$attempts_key] = ['count' => 0, 'time' => time()];
                regenerateCsrfToken();
                $_SESSION['user_id'] = $login_result['user']['id'];
                $_SESSION['name'] = htmlspecialchars($login_result['user']['name'], ENT_QUOTES, 'UTF-8');
                $_SESSION['username'] = htmlspecialchars($login_result['user']['username'], ENT_QUOTES, 'UTF-8');
                $_SESSION['email'] = htmlspecialchars($login_result['user']['email'], ENT_QUOTES, 'UTF-8');
                $_SESSION['role'] = htmlspecialchars($login_result['user']['role'], ENT_QUOTES, 'UTF-8');
                $_SESSION['login_time'] = time();
                session_regenerate_id(true);
                
                $update_sql = "UPDATE users SET last_login = NOW() WHERE id = ?";
                $update_stmt = $conn->prepare($update_sql);
                if ($update_stmt) {
                    $update_stmt->bind_param("i", $login_result['user']['id']);
                    $update_stmt->execute();
                    $update_stmt->close();
                }
                
                if ($login_result['user']['role'] === 'superadmin') {
                    header("Location: superadmin.php");
                } elseif ($login_result['user']['role'] === 'admin') {
                    header("Location: index.php");
                } else {
                   header("Location: collector.php");
                }
                exit;
            } else {
                $_SESSION[$attempts_key]['count']++;
                $_SESSION[$attempts_key]['time'] = time();
                regenerateCsrfToken();
                if ($_SESSION[$attempts_key]['count'] >= 5) {
                    $is_locked = true;
                    $lock_time_remaining = 300;
                    $lock_end_time = time() + 300;
                }
                $error = "Invalid username or password";
                usleep(rand(500000, 1500000));
                $attempts_left = 5 - $_SESSION[$attempts_key]['count'];
                if ($attempts_left > 0) {
                    $attempts_display = "Attempts remaining: $attempts_left";
                }
            }
        }
    }
}

function attempt_login($username, $password, $conn) {
    $username_lower = strtolower($username);
    $sql = "SELECT id, username, email, password_hash, role, name 
            FROM users WHERE LOWER(username) = ? OR LOWER(email) = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    if (!$stmt) return ['success' => false];
    $stmt->bind_param("ss", $username_lower, $username_lower);
    if (!$stmt->execute()) {
        $stmt->close();
        return ['success' => false];
    }
    $result = $stmt->get_result();
    if ($result->num_rows !== 1) {
        $stmt->close();
        return ['success' => false];
    }
    $user = $result->fetch_assoc();
    $stmt->close();
    if (!password_verify($password, $user['password_hash'])) {
        return ['success' => false];
    }
    return ['success' => true, 'user' => $user];
}

if (!$is_locked && isset($_SESSION[$attempts_key]) && $_SESSION[$attempts_key]['count'] > 0) {
    $attempts_left = 5 - $_SESSION[$attempts_key]['count'];
    $attempts_display = "Attempts remaining: $attempts_left";
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <title>Milk Collection System - Login</title>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/png" sizes="192x192" href="favicon.ico/ICON SG.png">
    <link rel="apple-touch-icon" href="favicon.ico/ICON SG.png">
    <style>
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    body {
        background: linear-gradient(135deg, #1a2980, #26d0ce);
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    /* Card sizing - matches reference (max-width 450px, border-radius 1rem) */
    .login-container {
        background: white;
        border-radius: 1rem;
        box-shadow: 0 20px 35px rgba(0, 0, 0, 0.2);
        width: 100%;
        max-width: 450px;
        overflow: hidden;
    }

    /* Header - reduced padding, same gradient colors */
    .login-header {
        background: linear-gradient(135deg, #2c3e50, #3498db);
        color: white;
        padding: 1.5rem;
        text-align: center;
        position: relative;
        overflow: hidden;
    }

    .login-header::before {
        content: '';
        position: absolute;
        top: -50%;
        left: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 1px, transparent 1px);
        background-size: 20px 20px;
        opacity: 0.1;
    }

    .login-header h1 {
        font-size: 1.75rem;
        margin-bottom: 0.5rem;
        font-weight: 600;
        position: relative;
    }

    .login-header p {
        opacity: 0.9;
        font-size: 0.9rem;
        font-weight: 300;
    }

    /* Body padding reduced */
    .login-body {
        padding: 2rem;
    }

    /* Lockout message styling */
    .lockout-message {
        background: linear-gradient(135deg, #ff6b6b, #ee5a52);
        color: white;
        padding: 1.5rem;
        border-radius: 0.75rem;
        text-align: center;
        margin-bottom: 1.5rem;
    }

    .lockout-message h3 {
        margin-bottom: 0.75rem;
        font-size: 1.4rem;
    }

    .lockout-message p {
        margin-bottom: 1rem;
        opacity: 0.9;
        font-size: 0.9rem;
    }

    .timer-container {
        display: flex;
        justify-content: center;
        align-items: center;
        margin: 1rem 0;
    }

    .timer {
        font-family: 'Courier New', monospace;
        font-size: 2.5rem;
        font-weight: bold;
        color: #fff;
        background: rgba(0, 0, 0, 0.2);
        padding: 0.5rem 1rem;
        border-radius: 0.5rem;
        display: inline-block;
    }

    .timer-label {
        color: rgba(255, 255, 255, 0.8);
        font-size: 0.75rem;
        margin-top: 0.25rem;
    }

    /* Form groups - more compact */
    .form-group {
        margin-bottom: 1.25rem;
    }

    .form-group label {
        display: block;
        margin-bottom: 0.5rem;
        color: #2c3e50;
        font-weight: 500;
        font-size: 0.9rem;
    }

    .form-group input {
        width: 100%;
        padding: 0.75rem 2.5rem 0.75rem 1rem;
        border: 1px solid #ced4da;
        border-radius: 0.5rem;
        font-size: 0.95rem;
        transition: all 0.2s;
        background: #fff;
    }

    .form-group input:focus {
        outline: none;
        border-color: #3498db;
        box-shadow: 0 0 0 0.2rem rgba(52, 152, 219, 0.25);
    }

    .password-wrapper {
        position: relative;
    }

    .password-toggle {
        position: absolute;
        right: 12px;
        top: 50%;
        transform: translateY(-50%);
        background: none;
        border: none;
        color: #6c757d;
        cursor: pointer;
        font-size: 1.2rem;
        padding: 0;
        transition: color 0.2s;
    }

    .password-toggle:hover {
        color: #3498db;
    }

    /* Login button - consistent sizing */
    .login-btn {
        background: linear-gradient(135deg, #2c3e50, #3498db);
        color: white;
        border: none;
        padding: 0.75rem;
        border-radius: 0.5rem;
        font-size: 1rem;
        font-weight: 600;
        cursor: pointer;
        width: 100%;
        transition: all 0.2s ease;
        display: flex;
        justify-content: center;
        align-items: center;
        gap: 0.5rem;
    }

    .login-btn:hover:not(:disabled) {
        transform: translateY(-2px);
        box-shadow: 0 5px 10px rgba(52, 152, 219, 0.3);
    }

    .login-btn:disabled {
        opacity: 0.6;
        cursor: not-allowed;
    }

    /* Error message styling */
    .error-message {
        background: linear-gradient(135deg, #ffeaa7, #fab1a0);
        color: #d63031;
        padding: 0.75rem;
        border-radius: 0.5rem;
        margin-bottom: 1.5rem;
        text-align: center;
        font-size: 0.9rem;
        border-left: 4px solid #d63031;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
    }

    .attempts-info {
        font-size: 0.85rem;
        color: #e17055;
        text-align: center;
        margin-top: 1rem;
        padding: 0.5rem;
        background: #ffeaa7;
        border-radius: 0.5rem;
        font-weight: 500;
    }

    .login-footer {
        text-align: center;
        margin-top: 1.5rem;
        padding-top: 1.25rem;
        border-top: 1px solid #eee;
    }

    .help-text {
        color: #636e72;
        font-size: 0.8rem;
        margin-bottom: 0.5rem;
    }

    /* Green Theme Button - matches reference but green */
    .green-theme-btn {
        background: linear-gradient(135deg, #2ecc71, #27ae60);
        color: white;
        border: none;
        padding: 0.75rem;
        border-radius: 0.5rem;
        font-size: 1rem;
        font-weight: 600;
        cursor: pointer;
        width: 100%;
        transition: all 0.2s ease;
        display: flex;
        justify-content: center;
        align-items: center;
        gap: 0.5rem;
    }

    .green-theme-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(46, 204, 113, 0.4);
        background: linear-gradient(135deg, #27ae60, #219a52);
    }

    .system-info {
        font-size: 0.7rem;
        color: #b2bec3;
    }

    .copyright {
        font-size: 0.7rem;
        color: #adb5bd;
    }

    /* Responsive adjustments */
    @media (max-width: 576px) {
        .login-body {
            padding: 1.5rem;
        }

        .login-header {
            padding: 1.25rem;
        }

        .login-header h1 {
            font-size: 1.5rem;
        }

        .timer {
            font-size: 2rem;
        }
    }

    /* ====================
       Christmas decorations
       ==================== */

    /* Keeps the login card above the bubbles */
    .login-container {
        position: relative;
        z-index: 1;
    }

    /* Draped string lights across the top (never blocks clicks) */
    .xmas-garland {
        --swag-h: clamp(12px, 1.1vw, 22px);
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        display: flex;
        z-index: 5;
        pointer-events: none;
    }

    .xmas-swag {
        position: relative;
        flex: 1;
        height: var(--swag-h);
        border-bottom: 2px solid rgba(34, 120, 60, 0.75);
        border-radius: 0 0 50% 50% / 0 0 100% 100%;
    }

    .xmas-bulb {
        position: absolute;
        width: 7px;
        height: 10px;
        border-radius: 50% 50% 50% 50% / 60% 60% 40% 40%;
        box-shadow: 0 0 8px 1px currentColor;
        transform: translateX(-50%);
        animation: xmas-twinkle 1.8s ease-in-out infinite;
    }

    .xmas-bulb-l {
        left: 18%;
        bottom: calc(var(--swag-h) * 0.232 - 7px);
    }

    .xmas-bulb-m {
        left: 50%;
        bottom: -8px;
    }

    .xmas-bulb-r {
        left: 82%;
        bottom: calc(var(--swag-h) * 0.232 - 7px);
    }

    .xmas-bulb.c0 {
        color: #ef4444;
        background: #ef4444;
    }

    .xmas-bulb.c1 {
        color: #fbbf24;
        background: #fbbf24;
    }

    .xmas-bulb.c2 {
        color: #22c55e;
        background: #22c55e;
    }

    .xmas-bulb.c3 {
        color: #3b82f6;
        background: #3b82f6;
    }

    .xmas-swag:nth-child(4n + 2) .xmas-bulb {
        animation-delay: 0.45s;
    }

    .xmas-swag:nth-child(4n + 3) .xmas-bulb {
        animation-delay: 0.9s;
    }

    .xmas-swag:nth-child(4n + 4) .xmas-bulb {
        animation-delay: 1.35s;
    }

    @keyframes xmas-twinkle {

        0%,
        100% {
            opacity: 1;
        }

        50% {
            opacity: 0.35;
        }
    }

    /* Bubbles: float up, then burst (behind the login card) */
    .xmas-bubbles {
        position: fixed;
        inset: 0;
        overflow: hidden;
        z-index: 0;
        pointer-events: none;
    }

    .xmas-bubble {
        position: absolute;
    }

    /* Each bubble gets a festive colour through --c (r, g, b) */
    .xmas-bubble i {
        position: absolute;
        inset: 0;
        display: grid;
        place-items: center;
        border-radius: 50%;
        border: 1.5px solid rgba(var(--c), 0.85);
        background: radial-gradient(circle at 30% 28%,
                rgba(255, 255, 255, 0.95) 0 7%,
                rgba(var(--c), 0.35) 30%,
                rgba(var(--c), 0.3) 62%,
                rgba(var(--c), 0.6) 100%);
        box-shadow: inset 0 0 10px rgba(var(--c), 0.5), 0 0 10px rgba(var(--c), 0.35);
    }

    /* Snowflake or star inside the bubble */
    .xmas-bubble svg {
        width: 52%;
        height: 52%;
        opacity: 0.9;
    }

    .xmas-ring,
    .xmas-drop {
        position: absolute;
        pointer-events: none;
    }

    .xmas-ring {
        inset: 0;
        border-radius: 50%;
        border: 2px solid rgba(var(--c), 0.95);
    }

    #install-pwa-btn {
        position: fixed;
        bottom: 24px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 9999;

        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;

        min-width: 170px;
        padding: 12px 22px;
        border: none;
        border-radius: 999px;

        background: #0f766e;
        color: #ffffff;
        font-size: 0.95rem;
        font-weight: 600;
        letter-spacing: 0.01em;

        cursor: pointer;
        box-shadow: 0 8px 20px rgba(0, 0, 0, 0.25);
        transition: background 0.2s ease, transform 0.15s ease, box-shadow 0.2s ease;
    }

    #install-pwa-btn:hover {
        background: #0d625b;
        box-shadow: 0 10px 24px rgba(0, 0, 0, 0.3);
    }

    #install-pwa-btn:active {
        transform: translateX(-50%) scale(0.96);
    }

    #install-pwa-btn[hidden] {
        display: none !important;
    }

    .xmas-drop {
        left: 50%;
        top: 50%;
        width: 4px;
        height: 4px;
        margin: -2px 0 0 -2px;
        border-radius: 50%;
        background: rgba(var(--c), 0.95);
    }

    .xmas-drop.gold {
        background: #fde68a;
        box-shadow: 0 0 4px #fde68a;
    }

    .xmas-ring {
        inset: 0;
        border-radius: 50%;
        border: 2px solid rgba(255, 255, 255, 0.85);
    }

    .xmas-drop {
        left: 50%;
        top: 50%;
        width: 4px;
        height: 4px;
        margin: -2px 0 0 -2px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.9);
    }

    @media (prefers-reduced-motion: reduce) {
        .xmas-bulb {
            animation: none;
        }

        .xmas-bubbles {
            display: none;
        }
    }
    </style>
</head>

<body>
    <?php if ($show_xmas): ?>
    <!-- Christmas: bursting bubbles (behind the card) and draped lights (top edge) -->
    <div class="xmas-bubbles" id="xmasBubbles" aria-hidden="true"></div>
    <div class="xmas-garland" aria-hidden="true">
        <?php for ($i = 0; $i < 18; $i++): ?>
        <div class="xmas-swag">
            <span class="xmas-bulb xmas-bulb-l c<?php echo ($i * 3) % 4; ?>"></span>
            <span class="xmas-bulb xmas-bulb-m c<?php echo ($i * 3 + 1) % 4; ?>"></span>
            <span class="xmas-bulb xmas-bulb-r c<?php echo ($i * 3 + 2) % 4; ?>"></span>
        </div>
        <?php endfor; ?>
    </div>
    <?php endif; ?>

    <div class="login-container">
        <div class="login-header">
            <h1 class="heading-with-icon">
                <i data-lucide="milk"></i>
                <span>Milk Collection System</span>
            </h1>
            <p>Secure Login Portal</p>
        </div>

        <div class="login-body">
            <?php if ($is_locked): ?>
            <div class="lockout-message">
                <h3 class="heading-with-icon">
                    <i data-lucide="shield-alert"></i>
                    <span>Account Temporarily Locked</span>
                </h3>
                <p>Too many failed login attempts. Please wait:</p>
                <div class="timer-container">
                    <div>
                        <div class="timer" id="countdown-timer">05:00</div>
                        <div class="timer-label">minutes : seconds</div>
                    </div>
                </div>
                <p style="margin-top: 1rem; font-size: 0.85rem;">
                    You'll be able to try again when the timer reaches zero.
                </p>
            </div>
            <div class="login-footer">
                <a href="https://agrovet.emitechsolutions.co.ke/login.php" class="green-theme-btn" target="_blank"
                    rel="noopener noreferrer">
                    Access Agrovet
                </a>
                <p class="help-text">Need assistance? Contact your system administrator</p>
                <p class="copyright">© <?php echo date('Y'); ?> Emitech Solutions. All rights reserved.</p>
            </div>
            <?php else: ?>
            <?php if ($error): ?>
            <div class="error-message message-with-icon">
                <i data-lucide="alert-triangle"></i>
                <span><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <?php endif; ?>

            <form method="POST" action="" id="loginForm" novalidate>
                <input type="hidden" name="csrf_token"
                    value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

                <div class="form-group">
                    <label for="username" class="label-with-icon">
                        <i data-lucide="user"></i>
                        <span>Username</span>
                    </label>
                    <input type="text" id="username" name="username" placeholder="Enter your username or email" required
                        autofocus value="<?php echo $username_value; ?>" autocomplete="username">
                </div>

                <div class="form-group">
                    <label for="password" class="label-with-icon">
                        <i data-lucide="lock"></i>
                        <span>Password</span>
                    </label>
                    <div class="password-wrapper">
                        <input type="password" id="password" name="password" placeholder="Enter your password" required
                            autocomplete="current-password">
                        <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password">
                            <i data-lucide="eye"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="login-btn" id="submitBtn">
                    Login
                </button>
            </form>

            <?php if ($attempts_display): ?>
            <div class="attempts-info message-with-icon">
                <i data-lucide="clock"></i>
                <span><?php echo htmlspecialchars($attempts_display, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <?php endif; ?>

            <div class="login-footer">
                <a href="https://agrovet.emitechsolutions.co.ke/login.php" class="green-theme-btn" target="_blank"
                    rel="noopener noreferrer">
                    Access Agrovet
                </a>
                <p class="help-text">Need assistance? Contact your system administrator</p>
                <p class="copyright">© <?php echo date('Y'); ?> Emitech Solutions. All rights reserved.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Load Lucide before inline scripts that call lucide.createIcons() -->
    <script src="https://unpkg.com/lucide@latest"></script>
    <script>
    <?php if ($is_locked): ?>
    var lockTimeRemaining = <?php echo $lock_time_remaining; ?>;
    var timerElement = document.getElementById('countdown-timer');

    function updateTimer() {
        if (lockTimeRemaining <= 0) {
            timerElement.textContent = "00:00";
            setTimeout(function() {
                window.location.reload();
            }, 1000);
            return;
        }
        var minutes = Math.floor(lockTimeRemaining / 60);
        var seconds = lockTimeRemaining % 60;
        var display = minutes.toString().padStart(2, '0') + ':' + seconds.toString().padStart(2, '0');
        timerElement.textContent = display;
        if (lockTimeRemaining <= 60) {
            timerElement.style.color = '#ff7675';
        }
        lockTimeRemaining--;
        setTimeout(updateTimer, 1000);
    }
    updateTimer();
    <?php else: ?>
    document.getElementById('togglePassword').addEventListener('click', function() {
        const passwordInput = document.getElementById('password');
        const isPassword = passwordInput.type === 'password';
        const nextType = isPassword ? 'text' : 'password';
        const nextIcon = isPassword ? 'eye-off' : 'eye';

        passwordInput.setAttribute('type', nextType);
        this.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        this.innerHTML = `<i data-lucide="${nextIcon}"></i>`;

        lucide.createIcons({
            nodes: [this.querySelector('[data-lucide]')]
        });
    });

    document.getElementById('loginForm').addEventListener('submit', function(e) {
        const username = document.getElementById('username').value.trim();
        const password = document.getElementById('password').value.trim();
        if (!username || !password) {
            e.preventDefault();
            alert('Please fill in all required fields');
            return false;
        }
        return true;
    });
    document.getElementById('username').focus();
    <?php endif; ?>

    if (window.history.replaceState) {
        window.history.replaceState(null, null, window.location.href);
    }

    lucide.createIcons();
    </script>

    <?php if ($show_xmas): ?>
    <!-- Christmas: bubbles float up, then burst with a ring and tiny droplets -->
    <script>
    (function() {
        var box = document.getElementById('xmasBubbles');
        if (!box || !box.animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

        var MAX_BUBBLES = 14;

        // red, gold, green, blue, pink
        var THEMES = ['239,68,68', '251,191,36', '34,197,94', '96,165,250', '244,114,182'];

        var snowflakeArms = '';
        for (var a = 0; a < 360; a += 60) {
            snowflakeArms += '<g transform="rotate(' + a +
                ' 12 12)"><path d="M12 12V2M9.6 4.4L12 6.8L14.4 4.4"/></g>';
        }
        var SNOWFLAKE =
            '<svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' +
            snowflakeArms + '</svg>';
        var STAR =
            '<svg viewBox="0 0 24 24" fill="#fff"><polygon points="12,2 14.47,8.6 21.5,8.9 16,13.3 17.9,20.1 12,16.2 6.1,20.1 8,13.3 2.5,8.9 9.53,8.6"/></svg>';
        var GLYPHS = [SNOWFLAKE, STAR, ''];

        function spawn() {
            if (document.hidden || box.children.length >= MAX_BUBBLES) return;

            var size = 18 + Math.random() * 34;
            var rise = window.innerHeight * (0.35 + Math.random() * 0.55);
            var drift = Math.random() * 80 - 40;

            var bubble = document.createElement('span');
            bubble.className = 'xmas-bubble';
            bubble.style.width = size + 'px';
            bubble.style.height = size + 'px';
            bubble.style.left = (Math.random() * 100) + '%';
            bubble.style.top = '100%';
            bubble.style.setProperty('--c', THEMES[Math.floor(Math.random() * THEMES.length)]);
            bubble.innerHTML = '<i>' + (size > 26 ? GLYPHS[Math.floor(Math.random() * GLYPHS.length)] : '') +
                '</i>';
            box.appendChild(bubble);

            var floating = bubble.animate([{
                    transform: 'translate(0, 0)'
                },
                {
                    transform: 'translate(' + drift + 'px, -' + rise + 'px)'
                }
            ], {
                duration: 4000 + Math.random() * 4000,
                easing: 'ease-out',
                fill: 'forwards'
            });

            floating.onfinish = function() {
                burst(bubble, size);
            };
        }

        function burst(bubble, size) {
            var body = bubble.firstChild;
            var ring = document.createElement('b');
            ring.className = 'xmas-ring';
            bubble.appendChild(ring);

            body.animate([{
                    transform: 'scale(1)',
                    opacity: 1
                },
                {
                    transform: 'scale(1.35)',
                    opacity: 0
                }
            ], {
                duration: 220,
                easing: 'ease-out',
                fill: 'forwards'
            });

            ring.animate([{
                    transform: 'scale(0.9)',
                    opacity: 0.9
                },
                {
                    transform: 'scale(1.9)',
                    opacity: 0
                }
            ], {
                duration: 380,
                easing: 'ease-out',
                fill: 'forwards'
            });

            // Coloured droplets, with a few gold sparkles mixed in
            for (var k = 0; k < 10; k++) {
                var angle = (k / 10) * Math.PI * 2 + Math.random() * 0.5;
                var distance = size * (0.8 + Math.random() * 0.7);
                var drop = document.createElement('b');
                drop.className = 'xmas-drop' + (k % 3 === 0 ? ' gold' : '');
                bubble.appendChild(drop);
                drop.animate([{
                        transform: 'translate(0, 0) scale(1)',
                        opacity: 1
                    },
                    {
                        transform: 'translate(' + Math.cos(angle) * distance + 'px, ' + Math.sin(angle) *
                            distance + 'px) scale(0.3)',
                        opacity: 0
                    }
                ], {
                    duration: 460,
                    easing: 'ease-out',
                    fill: 'forwards'
                });
            }

            setTimeout(function() {
                bubble.remove();
            }, 500);
        }

        for (var i = 0; i < 5; i++) setTimeout(spawn, i * 350);
        setInterval(spawn, 650);
    })();
    </script>
    <?php endif; ?>
    <button type="button" id="install-pwa-btn" hidden>Install App</button>

    <script>
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js');
    }

    let deferredPrompt = null;
    const installBtn = document.getElementById('install-pwa-btn');

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferredPrompt = event;
        if (installBtn) installBtn.hidden = false;
    });

    installBtn?.addEventListener('click', async () => {
        if (!deferredPrompt) return;
        installBtn.hidden = true;
        deferredPrompt.prompt();
        await deferredPrompt.userChoice;
        deferredPrompt = null;
    });

    window.addEventListener('appinstalled', () => {
        deferredPrompt = null;
        if (installBtn) installBtn.hidden = true;
    });
    </script>
</body>

</html>
<?php
if (isset($conn) && $conn) {
    $conn->close();
}
?>