<?php
$envPath = __DIR__ . '/.env';   // change if your .env is elsewhere, e.g. '/home/yourusername/.env'
if (!is_readable($envPath)) {
    die("Configuration file not found.");
}

$env = [];
foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') continue;
    $pos = strpos($line, '=');
    if ($pos === false) continue;
    $key   = trim(substr($line, 0, $pos));
    $value = trim(substr($line, $pos + 1));
    if (strlen($value) >= 2 && $value[0] === $value[strlen($value) - 1]
        && ($value[0] === '"' || $value[0] === "'")) {
        $value = substr($value, 1, -1);
    }
    $env[$key] = $value;
}

$servername = $env['DB_HOST'] ?? 'localhost';
$username   = $env['DB_USER'] ?? '';
$password   = $env['DB_PASS'] ?? '';
$dbname     = $env['DB_NAME'] ?? '';
$port       = (int)($env['DB_PORT'] ?? 3306);
$dbTimezone = $env['DB_TIMEZONE'] ?? '+03:00';

date_default_timezone_set($env['APP_TIMEZONE'] ?? 'Africa/Nairobi');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function connect(): mysqli {
    global $servername, $username, $password, $dbname, $port, $dbTimezone;
    $c = new mysqli($servername, $username, $password, $dbname, $port);
    $c->set_charset("utf8mb4");
    $c->query("SET time_zone = '$dbTimezone'");
    return $c;
}

$conn = connect();

// Auto-reconnect wrappers
function query($sql) {
    global $conn;
    if (!$conn->ping()) {
        $conn = connect();
    }
    return $conn->query($sql);
}

function prepare($sql) {
    global $conn;
    if (!$conn->ping()) {
        $conn = connect();
    }
    return $conn->prepare($sql);
}