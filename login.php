<?php
/** Milk Collection System - Login with Lockout Timer */
session_start(['cookie_httponly'=>true, 'cookie_samesite'=>'Strict', 'use_strict_mode'=>true]);
ini_set('display_errors', 0);
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: strict-origin-when-cross-origin");
require_once __DIR__ . '/includes/db.php';

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
if (empty($_SESSION['csrf_token_time'])) $_SESSION['csrf_token_time'] = time();

function redirectByRole($role) {
    header("Location: " . ($role === 'admin' ? 'index.php' : 'collector.php'));
    exit;
}
if (isset($_SESSION['user_id'])) redirectByRole($_SESSION['role']);

function validateCsrfToken($token, $maxAge = 3600) {
    if (empty($_SESSION['csrf_token']) || empty($token)) return false;
    if (!hash_equals($_SESSION['csrf_token'], $token)) return false;
    if (isset($_SESSION['csrf_token_time']) && time() - $_SESSION['csrf_token_time'] > $maxAge) {
        unset($_SESSION['csrf_token'], $_SESSION['csrf_token_time']);
        return false;
    }
    return true;
}
function regenerateCsrfToken() {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['csrf_token_time'] = time();
}
function attempt_login($username, $password, $conn) {
    $lower = strtolower($username);
    $stmt = $conn->prepare("SELECT id, username, email, password_hash, role, name
        FROM users WHERE LOWER(username) = ? OR LOWER(email) = ? LIMIT 1");
    if (!$stmt) return ['success'=>false];
    $stmt->bind_param("ss", $lower, $lower);
    if (!$stmt->execute()) { $stmt->close(); return ['success'=>false]; }
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user || !password_verify($password, $user['password_hash'])) return ['success'=>false];
    return ['success'=>true, 'user'=>$user];
}

$error = '';
$username_value = '';
$attempts_display = '';
$is_locked = false;
$lock_time_remaining = 0;

// Christmas: 1 Dec to 5 Jan (?xmas=1 previews)
$m = (int) date('n');
$show_xmas = $m === 12 || ($m === 1 && (int) date('j') <= 5) || isset($_GET['xmas']);

$attempts_key = 'login_attempts_' . hash('sha256', $_SERVER['REMOTE_ADDR'] . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
if (!isset($_SESSION[$attempts_key])) $_SESSION[$attempts_key] = ['count'=>0, 'time'=>time()];
if ($_SESSION[$attempts_key]['count'] >= 5) {
    $since = time() - $_SESSION[$attempts_key]['time'];
    if ($since < 300) { $is_locked = true; $lock_time_remaining = 300 - $since; }
    else $_SESSION[$attempts_key] = ['count'=>0, 'time'=>time()];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_locked) {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = "Security token invalid or expired. Please refresh the page and try again.";
        regenerateCsrfToken();
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $username_value = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
        if (empty($username) || empty($password)) {
            $error = "Please enter both username and password";
        } else {
            $result = attempt_login($username, $password, $conn);
            if ($result['success']) {
                $user = $result['user'];
                $_SESSION[$attempts_key] = ['count'=>0, 'time'=>time()];
                regenerateCsrfToken();
                $_SESSION['user_id'] = $user['id'];
                foreach (['name', 'username', 'email', 'role'] as $f) {
                    $_SESSION[$f] = htmlspecialchars($user[$f] ?? '', ENT_QUOTES, 'UTF-8');
                }
                $_SESSION['login_time'] = time();
                session_regenerate_id(true);
                if ($stmt = $conn->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")) {
                    $stmt->bind_param("i", $user['id']);
                    $stmt->execute();
                    $stmt->close();
                }
                redirectByRole($user['role']);
            }
            $_SESSION[$attempts_key]['count']++;
            $_SESSION[$attempts_key]['time'] = time();
            regenerateCsrfToken();
            if ($_SESSION[$attempts_key]['count'] >= 5) { $is_locked = true; $lock_time_remaining = 300; }
            $error = "Invalid username or password";
            usleep(rand(500000, 1500000));
        }
    }
}
if (!$is_locked && $_SESSION[$attempts_key]['count'] > 0) {
    $attempts_display = "Attempts remaining: " . (5 - $_SESSION[$attempts_key]['count']);
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#2c3e50">
    <title>Milk Collection System - Login</title>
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

    .login-container {
        background: #fff;
        border-radius: 1rem;
        box-shadow: 0 20px 35px rgba(0, 0, 0, .2);
        width: 100%;
        max-width: 450px;
        overflow: hidden;
        position: relative;
        z-index: 1;
    }

    .login-header {
        background: linear-gradient(135deg, #2c3e50, #3498db);
        color: #fff;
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
        background: radial-gradient(circle, rgba(255, 255, 255, .1) 1px, transparent 1px);
        background-size: 20px 20px;
        opacity: .1;
    }

    .login-header h1 {
        font-size: 1.75rem;
        margin-bottom: .5rem;
        font-weight: 600;
        position: relative;
    }

    .login-header p {
        opacity: .9;
        font-size: .9rem;
        font-weight: 300;
    }

    .login-body {
        padding: 2rem;
    }

    .lockout-message {
        background: linear-gradient(135deg, #ff6b6b, #ee5a52);
        color: #fff;
        padding: 1.5rem;
        border-radius: .75rem;
        text-align: center;
        margin-bottom: 1.5rem;
    }

    .lockout-message h3 {
        margin-bottom: .75rem;
        font-size: 1.4rem;
    }

    .lockout-message p {
        margin-bottom: 1rem;
        opacity: .9;
        font-size: .9rem;
    }

    .timer {
        font-family: 'Courier New', monospace;
        font-size: 2.5rem;
        font-weight: bold;
        background: rgba(0, 0, 0, .2);
        padding: .5rem 1rem;
        border-radius: .5rem;
        display: inline-block;
    }

    .timer-label {
        font-size: .75rem;
        margin-top: .25rem;
        opacity: .8;
    }

    .form-group {
        margin-bottom: 1.25rem;
    }

    .form-group label {
        display: block;
        margin-bottom: .5rem;
        color: #2c3e50;
        font-weight: 500;
        font-size: .9rem;
    }

    .form-group input {
        width: 100%;
        padding: .75rem 2.5rem .75rem 1rem;
        border: 1px solid #ced4da;
        border-radius: .5rem;
        font-size: .95rem;
        transition: all .2s;
        background: #fff;
    }

    .form-group input:focus {
        outline: none;
        border-color: #3498db;
        box-shadow: 0 0 0 .2rem rgba(52, 152, 219, .25);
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
    }

    .password-toggle:hover {
        color: #3498db;
    }

    .login-btn,
    .green-theme-btn {
        color: #fff;
        border: none;
        padding: .75rem;
        border-radius: .5rem;
        font-size: 1rem;
        font-weight: 600;
        cursor: pointer;
        width: 100%;
        transition: all .2s;
        display: flex;
        justify-content: center;
        align-items: center;
        gap: .5rem;
    }

    .login-btn {
        background: linear-gradient(135deg, #2c3e50, #3498db);
    }

    .login-btn:hover:not(:disabled) {
        transform: translateY(-2px);
        box-shadow: 0 5px 10px rgba(52, 152, 219, .3);
    }

    .green-theme-btn {
        background: linear-gradient(135deg, #2ecc71, #27ae60);
    }

    .green-theme-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(46, 204, 113, .4);
    }

    .error-message {
        background: linear-gradient(135deg, #ffeaa7, #fab1a0);
        color: #d63031;
        padding: .75rem;
        border-radius: .5rem;
        margin-bottom: 1.5rem;
        font-size: .9rem;
        border-left: 4px solid #d63031;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: .5rem;
    }

    .attempts-info {
        font-size: .85rem;
        color: #e17055;
        text-align: center;
        margin-top: 1rem;
        padding: .5rem;
        background: #ffeaa7;
        border-radius: .5rem;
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
        font-size: .8rem;
        margin: .5rem 0;
    }

    .copyright {
        font-size: .7rem;
        color: #adb5bd;
    }

    @media (max-width:576px) {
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
        border-bottom: 2px solid rgba(34, 120, 60, .75);
        border-radius: 0 0 50% 50% / 0 0 100% 100%;
    }

    .xmas-bulb {
        position: absolute;
        width: 7px;
        height: 10px;
        border-radius: 50% 50% 50% 50% / 60% 60% 40% 40%;
        box-shadow: 0 0 8px 1px currentColor;
        background: currentColor;
        transform: translateX(-50%);
        animation: xmas-twinkle 1.8s ease-in-out infinite;
    }

    .xmas-bulb-l {
        left: 18%;
        bottom: calc(var(--swag-h) * .232 - 7px);
    }

    .xmas-bulb-m {
        left: 50%;
        bottom: -8px;
    }

    .xmas-bulb-r {
        left: 82%;
        bottom: calc(var(--swag-h) * .232 - 7px);
    }

    .c0 {
        color: #ef4444;
    }

    .c1 {
        color: #fbbf24;
    }

    .c2 {
        color: #22c55e;
    }

    .c3 {
        color: #3b82f6;
    }

    .xmas-swag:nth-child(4n+2) .xmas-bulb {
        animation-delay: .45s;
    }

    .xmas-swag:nth-child(4n+3) .xmas-bulb {
        animation-delay: .9s;
    }

    .xmas-swag:nth-child(4n+4) .xmas-bulb {
        animation-delay: 1.35s;
    }

    @keyframes xmas-twinkle {
        50% {
            opacity: .35;
        }
    }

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

    .xmas-bubble i {
        position: absolute;
        inset: 0;
        display: grid;
        place-items: center;
        border-radius: 50%;
        border: 1.5px solid rgba(var(--c), .85);
        background: radial-gradient(circle at 30% 28%, rgba(255, 255, 255, .95) 0 7%, rgba(var(--c), .35) 30%, rgba(var(--c), .3) 62%, rgba(var(--c), .6) 100%);
        box-shadow: inset 0 0 10px rgba(var(--c), .5), 0 0 10px rgba(var(--c), .35);
    }

    .xmas-bubble svg {
        width: 52%;
        height: 52%;
        opacity: .9;
    }

    .xmas-ring {
        position: absolute;
        inset: 0;
        border-radius: 50%;
        border: 2px solid rgba(255, 255, 255, .85);
    }

    .xmas-drop {
        position: absolute;
        left: 50%;
        top: 50%;
        width: 4px;
        height: 4px;
        margin: -2px 0 0 -2px;
        border-radius: 50%;
        background: rgba(255, 255, 255, .9);
    }

    .xmas-drop.gold {
        background: #fde68a;
        box-shadow: 0 0 4px #fde68a;
    }

    #install-pwa-btn {
        position: fixed;
        bottom: 24px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 9999;
        min-width: 170px;
        padding: 12px 22px;
        border: none;
        border-radius: 999px;
        background: #0f766e;
        color: #fff;
        font-size: .95rem;
        font-weight: 600;
        cursor: pointer;
        box-shadow: 0 8px 20px rgba(0, 0, 0, .25);
    }

    #install-pwa-btn[hidden] {
        display: none !important;
    }

    @media (prefers-reduced-motion:reduce) {
        .xmas-bulb {
            animation: none;
        }

        .xmas-bubbles {
            display: none;
        }
    }

    /* App look for phones. Load AFTER the page's <style> block. */
    @media (max-width: 576px) {
        body {
            padding: 0;
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
            align-items: stretch;
            justify-content: flex-start;
            background: #2c3e50;
            -webkit-tap-highlight-color: transparent;
        }

        .login-container {
            flex: 1;
            display: flex;
            flex-direction: column;
            max-width: none;
            border-radius: 0;
            box-shadow: none;
            background: transparent;
        }

        .login-header {
            background: #2c3e50;
            padding: calc(56px + env(safe-area-inset-top)) 24px 36px;
            text-align: left;
        }

        .login-header::before {
            display: none;
        }

        .login-header h1 {
            font-size: 1.6rem;
        }

        .login-header h1 svg {
            display: block;
            width: 44px;
            height: 44px;
            margin-bottom: 12px;
        }

        .login-body {
            flex: 1;
            display: flex;
            flex-direction: column;
            background: #fff;
            border-radius: 28px 28px 0 0;
            padding: 32px 24px calc(20px + env(safe-area-inset-bottom));
        }



        .form-group input {
            height: 56px;
            font-size: 16px;
            /* stops zoom on focus */
            border: 2px solid transparent;
            border-radius: 14px;
            background: #f1f4f7;
        }

        .form-group input:focus {
            background: #fff;
            box-shadow: none;
        }

        .password-toggle {
            width: 44px;
            height: 44px;
            right: 6px;
        }

        .login-btn,
        .green-theme-btn {
            min-height: 54px;
            border-radius: 14px;
        }

        .login-btn {
            background: #2472a4;
        }

        .login-btn:active,
        .green-theme-btn:active {
            transform: scale(0.97);
        }

        .login-footer {
            margin-top: auto;
            /* pins to the bottom */
            padding-top: 24px;
            border-top: none;
        }

        .green-theme-btn {
            background: #fff;
            color: #1e8449;
            border: 2px solid #27ae60;
            text-decoration: none;
            margin-bottom: 16px;
        }

        .green-theme-btn:hover {
            background: #eafaf1;
            box-shadow: none;
        }


        body:has(#install-pwa-btn:not([hidden])) .login-body {
            padding-bottom: 90px;
        }
    }
    </style>
</head>

<body>
    <?php if ($show_xmas): ?>
    <div class="xmas-bubbles" id="xmasBubbles" aria-hidden="true"></div>
    <div class="xmas-garland" aria-hidden="true">
        <?php for ($i = 0; $i < 18; $i++): ?>
        <div class="xmas-swag">
            <span class="xmas-bulb xmas-bulb-l c<?php echo ($i*3)%4; ?>"></span>
            <span class="xmas-bulb xmas-bulb-m c<?php echo ($i*3+1)%4; ?>"></span>
            <span class="xmas-bulb xmas-bulb-r c<?php echo ($i*3+2)%4; ?>"></span>
        </div>
        <?php endfor; ?>
    </div>
    <?php endif; ?>

    <div class="login-container">
        <div class="login-header">
            <h1><i data-lucide="milk"></i> <span>Milk Collection System</span></h1>
            <p>Secure Login Portal</p>
        </div>
        <div class="login-body">
            <?php if ($is_locked): ?>
            <div class="lockout-message">
                <h3><i data-lucide="shield-alert"></i> <span>Account Temporarily Locked</span></h3>
                <p>Too many failed login attempts. Please wait:</p>
                <div class="timer" id="countdown-timer">05:00</div>
                <div class="timer-label">minutes : seconds</div>
                <p style="margin-top:1rem">You'll be able to try again when the timer reaches zero.</p>
            </div>
            <?php else: ?>
            <?php if ($error): ?>
            <div class="error-message"><i data-lucide="alert-triangle"></i>
                <span><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <?php endif; ?>
            <form method="POST" action="" id="loginForm" novalidate>
                <input type="hidden" name="csrf_token"
                    value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <div class="form-group">
                    <label for="username"><i data-lucide="user"></i> <span>Username</span></label>
                    <input type="text" id="username" name="username" placeholder="Enter your username or email" required
                        value="<?php echo $username_value; ?>" autocomplete="username">
                </div>
                <div class="form-group">
                    <label for="password"><i data-lucide="lock"></i> <span>Password</span></label>
                    <div class="password-wrapper">
                        <input type="password" id="password" name="password" placeholder="Enter your password" required
                            autocomplete="current-password">
                        <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password"><i
                                data-lucide="eye"></i></button>
                    </div>
                </div>
                <button type="submit" class="login-btn" id="submitBtn">Login</button>
            </form>
            <?php if ($attempts_display): ?>
            <div class="attempts-info"><i data-lucide="clock"></i> <span><?php echo $attempts_display; ?></span></div>
            <?php endif; ?>
            <?php endif; ?>
            <div class="login-footer">
                <a href="https://agrovet.emitechsolutions.co.ke/login.php" class="green-theme-btn" target="_blank"
                    rel="noopener noreferrer">Access Agrovet</a>
                <p class="help-text">Need assistance? Contact your system administrator</p>
                <p class="copyright">© <?php echo date('Y'); ?> <a href="https://emilliosoftwares.co.ke" target="_blank"
                        rel="noopener noreferrer" style="color:inherit">Emillio softwares</a>. All rights reserved.</p>
            </div>
        </div>
    </div>
    <button type="button" id="install-pwa-btn" hidden>Install App</button>

    <script src="https://unpkg.com/lucide@0.469.0/dist/umd/lucide.min.js"></script>
    <script>
    <?php if ($is_locked): ?>
    var left = <?php echo (int) $lock_time_remaining; ?>;
    var timer = document.getElementById('countdown-timer');
    (function tick() {
        if (left <= 0) {
            timer.textContent = '00:00';
            setTimeout(function() {
                location.replace(location.href);
            }, 1000);
            return;
        }
        timer.textContent = String(Math.floor(left / 60)).padStart(2, '0') + ':' + String(left % 60).padStart(2,
            '0');
        if (left <= 60) timer.style.color = '#ffe3e3';
        left--;
        setTimeout(tick, 1000);
    })();
    <?php else: ?>
    document.getElementById('togglePassword').addEventListener('click', function() {
        const input = document.getElementById('password');
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        this.innerHTML = `<i data-lucide="${show ? 'eye-off' : 'eye'}"></i>`;
        window.lucide?.createIcons();
    });
    document.getElementById('loginForm').addEventListener('submit', function(e) {
        if (!document.getElementById('username').value.trim() || !document.getElementById('password').value
            .trim()) {
            e.preventDefault();
            alert('Please fill in all required fields');
        }
    });
    <?php endif; ?>
    if (window.history.replaceState) history.replaceState(null, null, location.href);
    window.lucide?.createIcons();

    // Bubbles: float up, then burst with a ring and droplets
    (function() {
        const box = document.getElementById('xmasBubbles');
        if (!box || !box.animate || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const THEMES = ['239,68,68', '251,191,36', '34,197,94', '96,165,250', '244,114,182'];
        let arms = '';
        for (let a = 0; a < 360; a += 60) arms +=
            `<g transform="rotate(${a} 12 12)"><path d="M12 12V2M9.6 4.4L12 6.8L14.4 4.4"/></g>`;
        const GLYPHS = [
            `<svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round">${arms}</svg>`,
            '<svg viewBox="0 0 24 24" fill="#fff"><polygon points="12,2 14.47,8.6 21.5,8.9 16,13.3 17.9,20.1 12,16.2 6.1,20.1 8,13.3 2.5,8.9 9.53,8.6"/></svg>',
            ''
        ];
        const once = (duration) => ({
            duration,
            easing: 'ease-out',
            fill: 'forwards'
        });

        function spawn() {
            if (document.hidden || box.children.length >= 14) return;
            const size = 18 + Math.random() * 34;
            const rise = innerHeight * (0.35 + Math.random() * 0.55);
            const drift = Math.random() * 80 - 40;
            const b = document.createElement('span');
            b.className = 'xmas-bubble';
            b.style.cssText = `width:${size}px;height:${size}px;left:${Math.random()*100}%;top:100%`;
            b.style.setProperty('--c', THEMES[Math.floor(Math.random() * THEMES.length)]);
            b.innerHTML = '<i>' + (size > 26 ? GLYPHS[Math.floor(Math.random() * 3)] : '') + '</i>';
            box.appendChild(b);
            b.animate([{
                    transform: 'translate(0,0)'
                }, {
                    transform: `translate(${drift}px,${-rise}px)`
                }], once(4000 + Math.random() * 4000))
                .onfinish = () => burst(b, size);
        }

        function burst(b, size) {
            const body = b.firstChild;
            const ring = document.createElement('b');
            ring.className = 'xmas-ring';
            b.appendChild(ring);
            body.animate([{
                transform: 'scale(1)',
                opacity: 1
            }, {
                transform: 'scale(1.35)',
                opacity: 0
            }], once(220));
            ring.animate([{
                transform: 'scale(.9)',
                opacity: .9
            }, {
                transform: 'scale(1.9)',
                opacity: 0
            }], once(380));
            for (let k = 0; k < 10; k++) {
                const angle = k / 10 * Math.PI * 2 + Math.random() * 0.5;
                const d = size * (0.8 + Math.random() * 0.7);
                const drop = document.createElement('b');
                drop.className = 'xmas-drop' + (k % 3 === 0 ? ' gold' : '');
                b.appendChild(drop);
                drop.animate([{
                        transform: 'translate(0,0) scale(1)',
                        opacity: 1
                    },
                    {
                        transform: `translate(${Math.cos(angle)*d}px,${Math.sin(angle)*d}px) scale(.3)`,
                        opacity: 0
                    }
                ], once(460));
            }
            setTimeout(() => b.remove(), 500);
        }
        for (let i = 0; i < 5; i++) setTimeout(spawn, i * 350);
        setInterval(spawn, 650);
    })();

    // Install app
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js');
    let deferredPrompt = null;
    const installBtn = document.getElementById('install-pwa-btn');
    window.addEventListener('beforeinstallprompt', e => {
        e.preventDefault();
        deferredPrompt = e;
        installBtn.hidden = false;
    });
    installBtn.addEventListener('click', async () => {
        if (!deferredPrompt) return;
        installBtn.hidden = true;
        deferredPrompt.prompt();
        await deferredPrompt.userChoice;
        deferredPrompt = null;
    });
    window.addEventListener('appinstalled', () => {
        deferredPrompt = null;
        installBtn.hidden = true;
    });
    </script>
</body>

</html>
<?php if (!empty($conn)) $conn->close(); ?>