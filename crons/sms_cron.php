<?php
// sms_cron.php - Automated daily SMS script (v5)
//
// WHAT CHANGED IN v5 (search this file for "CHANGED v5" to find each spot):
//   1. COST_PER_SMS is now 0.20: HostPinnacle charges KES 0.20 per SMS of 160 characters.
//   2. The message ID is read from "transactionId", the real field name in HostPinnacle's reply.
//   3. Error text is read from "reason" first, the real field in HostPinnacle's reply.
//   4. A "success" reply that lists a number under "invalidMobile" now counts as FAILED.
//   5. New --api-test mode: calls HostPinnacle with testMessage=true, to ADMIN_PHONE only.
//   6. Comments corrected: duplicatecheck only removes duplicate numbers inside ONE request.
//
// SCHEDULE (cPanel Cron Jobs): four runs between 22:00 and 23:30.
//   0,30 22-23 * * * /usr/local/bin/php /home/USERNAME/sms_cron.php >> /home/USERNAME/logs/sms_cron_out.log 2>&1
//   - Run the script through php (CLI), never through a URL.
//   - Cron uses the SERVER clock. Run `date` and shift the hours if it is not Kenyan time.
//   - Keep this file ABOVE public_html so the credentials below can never be served as text.
//
// HOW THE RUNS WORK TOGETHER
//   - Every run only sends to farmers with milk today who have no 'Sent' row yet.
//   - The first run sends to everyone; later runs only retry the ones that are left.
//   - The admin summary is sent ONCE per day: as soon as everyone has been sent,
//     or on the first run at/after FINAL_RUN_TIME, whichever comes first.
//
// TEST FIRST (nothing is sent or logged in dry-run mode):
//   php sms_cron.php --dry-run --limit=5     show the first 5 messages
//   php sms_cron.php --limit=3               really send to only 3 farmers
//   php sms_cron.php --test-email            send a test email through your mailbox
//   php sms_cron.php --api-test              call HostPinnacle in TEST mode (nothing delivered), to ADMIN_PHONE only

// ---------- Safety guards ----------

// 1. CLI only: block anyone opening this file in a browser.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// 2. Kenyan time for "today", the SMS date and the monthly totals.
date_default_timezone_set('Africa/Nairobi');

// 3. Lock file: prevents two runs overlapping (double SMS).
$lock = fopen(__DIR__ . '/cron.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Already running\n");
}

define('CRON_RUN', true);
require_once dirname(__DIR__). '/includes/db.php';

// 4. MySQL errors become exceptions, so one bad query is logged instead of silently ignored.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// 5. Make MySQL use Nairobi time too, so NOW() in sms_logs matches $today.
$conn->query("SET time_zone = '+03:00'");

set_time_limit(0);

// ---------- Config ----------
// Loads $env (adjust to wherever your loader lives; db.php already does this)


define('HP_API_URL',  $env['HP_API_URL']  ?? 'https://smsportal.hostpinnacle.co.ke/SMSApi/send');
define('HP_API_KEY',  $env['HP_API_KEY']  ?? '');
define('HP_USERID',   $env['HP_USERID']   ?? '');
define('HP_PASSWORD', $env['HP_PASSWORD'] ?? '');
// Use the sender ID EXACTLY as approved (max 11 characters; letters, numbers and underscore).
// Sender IDs are network specific: it only reaches the networks it was registered with.
define('HP_SENDERID', $env['HP_SENDERID'] ?? 'DAIRY');
define('ADMIN_PHONE', $env['ADMIN_PHONE'] ?? '');   // Admin number for the daily summary SMS
define('ADMIN_EMAIL', $env['ADMIN_EMAIL'] ?? '');   // Email for alerts and the daily report. Empty = off.
// HostPinnacle charges KES 0.20 per SMS of 160 characters (spaces count).
define('COST_PER_SMS', (float)($env['COST_PER_SMS'] ?? 0.20));   // Used only for cost estimates in reports.

// Sending speed
define('BATCH_SIZE', (int)($env['BATCH_SIZE'] ?? 10));                          // requests sent at the same time
define('BATCH_DELAY_MICROSEC', (int)($env['BATCH_DELAY_MICROSEC'] ?? 300000));  // pause between batches (0.3s)

// Retry rules
define('MAX_SEND_TRIES', (int)($env['MAX_SEND_TRIES'] ?? 3));                   // tries per farmer inside ONE run
define('MAX_ATTEMPTS_PER_DAY', (int)($env['MAX_ATTEMPTS_PER_DAY'] ?? 3));       // failed rows per farmer per day
define('RUN_MAX_SECONDS', (int)($env['RUN_MAX_SECONDS'] ?? 25 * 60));           // stop cleanly after this long

// Admin summary
define('FINAL_RUN_TIME', $env['FINAL_RUN_TIME'] ?? '23:15');                    // first run at/after this time sends the summary
define('SEND_NO_MILK_SUMMARY', filter_var($env['SEND_NO_MILK_SUMMARY'] ?? 'false', FILTER_VALIDATE_BOOLEAN));

// Responses matching this are account-level problems (credits/credentials):
// every remaining request would fail too, so the run stops at once.
// ASSUMPTION: HostPinnacle's docs show only a SUCCESS reply, so the real error wording is unknown.
define('HP_FATAL_PATTERN', '/credit|balance|insufficient|authenticat|invalid\s*(user|password|api)|unauthori[sz]ed|forbidden/i');

// ---------- CLI options ----------

$opts = getopt('', ['dry-run', 'limit:', 'test-email', 'api-test']);
$dry_run = isset($opts['dry-run']);
$test_email = isset($opts['test-email']);
// CHANGED v5: new --api-test option (it takes effect in the dry-run block further down).
$api_test = isset($opts['api-test']);
if ($api_test) $dry_run = true;   // API test mode never writes to the database
$limit = isset($opts['limit']) ? max(1, (int)$opts['limit']) : 0;

// ---------- Logging ----------

$log_dir = __DIR__ . '/logs';
if (!file_exists($log_dir)) mkdir($log_dir, 0755, true);
// Stop the web server from serving the logs (Apache/cPanel).
if (!file_exists($log_dir . '/.htaccess')) {
    file_put_contents($log_dir . '/.htaccess', "Require all denied\n");
}
$log_file = $log_dir . '/sms_cron.log';

function logLine($log_file, $msg) {
    file_put_contents($log_file, date('Y-m-d H:i:s') . " - {$msg}\n", FILE_APPEND);
}

$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$month_start = date('Y-m-01');
$batch_id = 'cron_' . date('Ymd_His');

logLine($log_file, "Cron started" . ($dry_run ? ' (DRY RUN)' : '') . ($limit ? " (limit {$limit})" : ''));

// --test-email: prove the mailbox settings work, then stop (no SMS, no database work).
if ($test_email) {
    if (ADMIN_EMAIL === '') {
        exit("Set ADMIN_EMAIL in the config section first.\n");
    }
    notifyAdmin('SMS cron test email', 'If you can read this, email alerts from the SMS cron work.');
    exit("Test email attempted to " . ADMIN_EMAIL . ". Check your inbox AND spam, and logs/sms_cron.log for errors.\n");
}

// ---------- SMS sending helpers ----------

// Build a cURL handle (not executed yet) for one SMS send.
// CHANGED v5: new $test_mode argument. When true, HostPinnacle only checks the request
// (testMessage=true) and does NOT deliver it.
function buildSmsHandle($mobile, $message, $test_mode = false) {
    $payload = [
        'userid' => HP_USERID,
        'password' => HP_PASSWORD,
        'mobile' => $mobile,
        'msg' => $message,
        'senderid' => HP_SENDERID,
        'msgType' => 'text',          // 'text' = English/plain. Regional or special characters need 'unicode' (about 70 chars per part).
        'duplicatecheck' => 'true',   // CHANGED v5 (comment fixed): only removes duplicate NUMBERS inside one request.
                                      // It does NOT stop the same farmer being texted again by a later run;
                                      // that protection is the sms_logs check plus the UNKNOWN rule.
        'output' => 'json',
        'sendMethod' => 'quick'
    ];
    // HostPinnacle's own test switch: the request is checked but NOT delivered.
    if ($test_mode) {
        $payload['testMessage'] = 'true';
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => HP_API_URL,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => "",
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => "POST",
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_HTTPHEADER => [
            'apikey: ' . HP_API_KEY,
            'cache-control: no-cache',
            'content-type: application/x-www-form-urlencoded'
        ],
    ]);
    return $ch;
}

// Turn a raw response into a result with a "class" that decides what to do next:
//   sent       - provider accepted it
//   retryable  - request never got processed (cannot connect, HTTP 429/503): safe to retry
//   unknown    - may or may not have been sent (timeout, other 5xx): do NOT auto-retry (duplicate risk)
//   fatal      - credits/credentials problem: stop the whole run
//   rejected   - provider refused this one message (bad number, etc.)
// CHANGED v5: the SUCCESS reply format is now confirmed by HostPinnacle's API docs (see below).
// The FAILURE reply format is still unknown, so HP_FATAL_PATTERN is still a guess.
function parseSmsResponse($response, $curl_errno, $curl_error, $http_code) {
    $base = ['success' => false, 'msgid' => null, 'raw' => is_string($response) ? $response : null, 'http' => $http_code];

    if ($curl_errno) {
        // 6 = could not resolve host, 7 = could not connect: nothing reached the provider.
        $class = in_array($curl_errno, [6, 7], true) ? 'retryable' : 'unknown';
        return $base + ['class' => $class, 'message' => "CURL error {$curl_errno}: {$curl_error}"];
    }
    if ($http_code == 429 || $http_code == 503) {
        return $base + ['class' => 'retryable', 'message' => "HTTP {$http_code} (rate limited or busy)"];
    }
    if ($http_code >= 500) {
        return $base + ['class' => 'unknown', 'message' => "HTTP {$http_code} server error"];
    }

    // CHANGED v5: matches the documented reply. Before, the script looked for "msgid" and "message",
    // which are not the real field names.
    // Documented success reply:
    // {"status":"success","mobile":"...","invalidMobile":"","transactionId":"...","statusCode":"200","reason":"success"}
    $result = json_decode((string)$response, true);
    if (isset($result['status']) && strtolower($result['status']) == 'success') {
        // CHANGED v5 (new): accepted overall, but the number itself was refused (for example a network
        // the sender ID does not cover): count it as a failed message, not a sent one.
        if (!empty($result['invalidMobile'])) {
            return $base + ['class' => 'rejected', 'message' => 'Invalid mobile: ' . $result['invalidMobile']];
        }
        return ['success' => true, 'class' => 'sent', 'message' => 'Sent successfully',
                'msgid' => $result['transactionId'] ?? ($result['msgid'] ?? ''), 'raw' => $response, 'http' => $http_code];
    }

    // CHANGED v5: read HostPinnacle's own "reason" first.
    $message = (string)($result['reason'] ?? $result['message'] ?? $response);
    if ($message === '') $message = "Empty response (HTTP {$http_code})";
    $class = preg_match(HP_FATAL_PATTERN, $message) ? 'fatal' : 'rejected';
    return $base + ['class' => $class, 'message' => $message];
}

// Single send - used only for the admin summary message.
function sendSMS($mobile, $message) {
    $ch = buildSmsHandle($mobile, $message);
    $response = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return parseSmsResponse($response, $errno, $error, $http);
}

// Send a batch of ['mobile' => ..., 'message' => ...] items at the same time.
// CHANGED v5: optional $test_mode is passed on to every request in the batch.
function sendSmsBatchConcurrent(array $items, $test_mode = false) {
    $mh = curl_multi_init();
    $handles = [];

    foreach ($items as $i => $item) {
        $ch = buildSmsHandle($item['mobile'], $item['message'], $test_mode);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }

    $running = null;
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $status == CURLM_OK);

    $results = [];
    foreach ($handles as $i => $ch) {
        $response = curl_multi_getcontent($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $results[$i] = parseSmsResponse($response, $errno, $error, $http);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }

    curl_multi_close($mh);
    return $results;
}

// Email alert. Uses your cPanel mailbox over SMTP (PHPMailer) when it is set up,
// otherwise falls back to PHP's plain mail(). Never stops the run if email fails.
//   Needs: ADMIN_EMAIL set, mail_config.php next to this script (keep both OUTSIDE public_html),
//          and PHPMailer's 3 files in lib/PHPMailer/src/ (Exception.php, PHPMailer.php, SMTP.php).
function notifyAdmin($subject, $body) {
    global $log_file;
    if (ADMIN_EMAIL === '') return false;

    $cfg_file = dirname(__DIR__) . '/includes/mail_config.php';
$lib      = dirname(__DIR__) . '/lib/PHPMailer/src/';
    if (file_exists($cfg_file) && file_exists($lib . 'PHPMailer.php')) {
        try {
            $cfg = require $cfg_file;
            require_once $lib . 'Exception.php';
            require_once $lib . 'PHPMailer.php';
            require_once $lib . 'SMTP.php';

            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = $cfg['host'];
            $mail->SMTPAuth = true;
            $mail->Username = $cfg['username'];
            $mail->Password = $cfg['password'];
            $mail->Port = (int)$cfg['port'];
            // Port 465 = SSL from the start; 587 = STARTTLS.
            $mail->SMTPSecure = ((int)$cfg['port'] === 465) ? 'ssl' : 'tls';
            $mail->Timeout = 15;
            $mail->CharSet = 'UTF-8';
            $mail->setFrom($cfg['from_address'], $cfg['from_name']);
            $mail->addAddress(ADMIN_EMAIL);
            $mail->Subject = $subject;
            $mail->Body = $body;
            $mail->send();
            return true;
        } catch (Throwable $e) {
            logLine($log_file, "Email via SMTP failed: " . $e->getMessage());
        }
    }

    // Fallback: PHP's built-in mail() (often filtered as spam).
    return (bool)@mail(ADMIN_EMAIL, $subject, $body);
}

// ---------- Data helpers ----------

// Format Kenyan phone numbers to 254XXXXXXXXX
function formatPhone($phone) {
    $phone = preg_replace('/[^0-9]/', '', (string)$phone);
    if (strlen($phone) == 9) return '254' . $phone;
    if (substr($phone, 0, 1) == '0' && strlen($phone) == 10) return '254' . substr($phone, 1);
    if (substr($phone, 0, 3) == '254' && strlen($phone) == 12) return $phone;
    return false;
}

function logSMS($conn, $farmer_id, $farmer_name, $phone, $message, $status, $response, $msg_id, $batch_id) {
    $sql = "INSERT INTO sms_logs (farmer_id, farmer_name, phone, message, status, response, api_message_id, batch_id, sent_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("isssssss", $farmer_id, $farmer_name, $phone, $message, $status, $response, $msg_id, $batch_id);
    $stmt->execute();
    $stmt->close();
}

// Milk price for a route on a date. Cached per route, so 600 farmers cost only a few queries.
// Returns null if no price exists (the farmer is then skipped instead of getting a made-up rate).
function getMilkPrice($conn, $route_id, $date) {
    static $cache = [];
    $key = $route_id . '|' . $date;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $sql = "SELECT price_per_liter FROM milk_prices
            WHERE (route_id = ? OR route_id IS NULL)
            AND effective_date <= ? AND is_active = 1
            ORDER BY (route_id = ?) DESC, effective_date DESC LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("isi", $route_id, $date, $route_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $cache[$key] = ($row ? (float)$row['price_per_liter'] : null);
}

function buildMessage($template, $data) {
    $replacements = [
        '{farmerName}' => $data['name'],
        '{today_total}' => number_format($data['today_total'], 2),
        '{collector}' => $data['collector'],
        '{route}' => $data['route'],
        '{rate}' => number_format($data['rate'], 2),
        '{month_total}' => number_format($data['month_total'], 2),
        '{month_earn}' => 'KES ' . number_format($data['month_earn'], 2),
        '{farmer_id}' => $data['farmer_id'],
        '{date}' => date('d/m/Y'),
    ];
    return str_replace(array_keys($replacements), array_values($replacements), $template);
}

// Farmers already sent successfully today (any run) - skipped.
function getAlreadySentFarmerIds($conn, $today) {
    $ids = [];
    $stmt = $conn->prepare("SELECT DISTINCT farmer_id FROM sms_logs WHERE status = 'Sent' AND DATE(sent_at) = ?");
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $ids[(int)$row['farmer_id']] = true;
    }
    $stmt->close();
    return $ids;
}

// Failure history today, per farmer:
//   attempts = number of Failed rows
//   blocked  = 1 if a row is PERMANENT (bad phone/price) or UNKNOWN (timeout: may have been sent)
function getTodayFailureInfo($conn, $today) {
    $info = [];
    $sql = "SELECT farmer_id, COUNT(*) AS attempts,
                   COALESCE(SUM(response LIKE 'PERMANENT:%' OR response LIKE 'UNKNOWN:%'), 0) AS blocked
            FROM sms_logs WHERE status = 'Failed' AND DATE(sent_at) = ?
            GROUP BY farmer_id";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $info[(int)$row['farmer_id']] = ['attempts' => (int)$row['attempts'], 'blocked' => (int)$row['blocked'] > 0];
    }
    $stmt->close();
    return $info;
}

// Total milk per farmer this month, for ALL farmers in one query (instead of 600 queries).
function getMonthTotals($conn, $month_start, $tomorrow) {
    $totals = [];
    $stmt = $conn->prepare("SELECT farmer_id, SUM(qty) AS total FROM milk_collections
                            WHERE collection_date >= ? AND collection_date < ?
                            GROUP BY farmer_id");
    $stmt->bind_param("ss", $month_start, $tomorrow);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $totals[(int)$row['farmer_id']] = (float)$row['total'];
    }
    $stmt->close();
    return $totals;
}

// ---------- Admin summary (sent once per day) ----------

function adminSummarySentToday($conn, $today) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM notification_logs
                            WHERE notification_type = 'admin_summary' AND DATE(sent_date) = ?");
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $count = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $count > 0;
}

// SMS parts billed today (a message over 160 characters is split into ~153-char parts).
function getSmsPartsToday($conn, $today) {
    $stmt = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN CHAR_LENGTH(message) <= 160 THEN 1
                                                     ELSE CEIL(CHAR_LENGTH(message) / 153) END), 0) AS parts
                            FROM sms_logs WHERE status = 'Sent' AND DATE(sent_at) = ?");
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $parts = (int)$stmt->get_result()->fetch_assoc()['parts'];
    $stmt->close();
    return $parts;
}

// Full plain-text report for the EMAIL copy. The SMS summary stays short;
// this one lists every unsent farmer with the reason. Phone numbers are left out on purpose.
function buildDetailedReport($conn, $today, array $farmers, array $outstanding, array $last_response, $parts, $abort_reason) {
    $total = count($farmers);
    $sent_total = $total - count($outstanding);

    $out_ids = [];
    foreach ($outstanding as $f) $out_ids[(int)$f['id']] = true;

    $r  = "DAILY SMS REPORT - " . date('l d M Y') . "\n";
    $r .= str_repeat('=', 44) . "\n\n";
    $r .= "Farmers with milk today : {$total}\n";
    $r .= "SMS sent                : {$sent_total}\n";
    $r .= "Not sent                : " . count($outstanding) . "\n";
    $r .= "SMS parts billed        : {$parts} (about KES " . number_format($parts * COST_PER_SMS, 2) . ")\n";

    // Per route: how many of the farmers who delivered were texted.
    $routes = [];
    foreach ($farmers as $f) {
        $name = $f['route_name'] ?? 'Unknown';
        if (!isset($routes[$name])) $routes[$name] = ['total' => 0, 'sent' => 0];
        $routes[$name]['total']++;
        if (!isset($out_ids[(int)$f['id']])) $routes[$name]['sent']++;
    }
    ksort($routes);
    $r .= "\nBY ROUTE\n";
    foreach ($routes as $name => $c) {
        $r .= sprintf("  %-22s %d of %d sent\n", $name, $c['sent'], $c['total']);
    }

    // What each run tonight did (the 22:00, 22:30 ... runs).
    $r .= "\nRUNS TONIGHT\n";
    $stmt = $conn->prepare("SELECT sent_date, total_sent, total_failed, details FROM notification_logs
                            WHERE notification_type = 'cron_daily' AND DATE(sent_date) = ? ORDER BY id ASC");
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $res = $stmt->get_result();
    $runs = 0;
    while ($row = $res->fetch_assoc()) {
        $runs++;
        $d = json_decode((string)$row['details'], true);
        $r .= sprintf("  %s  sent %d, failed %d", date('H:i', strtotime($row['sent_date'])), $row['total_sent'], $row['total_failed']);
        if (!empty($d['aborted'])) $r .= "  [STOPPED: " . substr($d['aborted'], 0, 60) . "]";
        $r .= "\n";
    }
    $stmt->close();
    if ($runs === 0) $r .= "  (no run records found)\n";

    if ($abort_reason) {
        $r .= "\nLAST RUN STOPPED EARLY: {$abort_reason}\n";
    }

    // Every unsent farmer and why.
    if (!empty($outstanding)) {
        $r .= "\nNOT SENT - ACTION NEEDED\n";
        foreach ($outstanding as $f) {
            $resp = $last_response[(int)$f['id']] ?? '';
            if (strpos($resp, 'PERMANENT:') === 0) {
                $why = 'fix the data - ' . trim(substr($resp, 10));
            } elseif (strpos($resp, 'UNKNOWN:') === 0) {
                $why = 'check manually (timed out, may have been delivered)';
            } elseif ($resp !== '') {
                $why = 'failed - ' . substr($resp, 0, 80);
            } else {
                $why = 'not attempted';
            }
            $r .= "  - {$f['name']} ({$f['farmer_id']}): {$why}\n";
        }
        $r .= "\nNote: the cron only sends for today's date, so farmers still unsent after midnight\n";
        $r .= "must be texted another way.\n";
    } else {
        $r .= "\nEveryone who delivered milk today was texted.\n";
    }

    return $r;
}

// Sends the admin summary only when the day is "finished":
//   - everyone with milk has been sent, OR
//   - this run is at/after FINAL_RUN_TIME (last chance of the day).
// Otherwise it stays quiet and a later run will retry the leftovers.
function maybeSendAdminSummary($conn, $log_file, $today, array $farmers, $abort_reason) {
    if (adminSummarySentToday($conn, $today)) {
        logLine($log_file, "Admin summary already sent today - skipping");
        return;
    }

    $sent_ids = getAlreadySentFarmerIds($conn, $today);
    $outstanding = [];
    foreach ($farmers as $f) {
        if (!isset($sent_ids[(int)$f['id']])) $outstanding[] = $f;
    }

    $is_final = date('H:i') >= FINAL_RUN_TIME;
    if (!empty($outstanding) && !$is_final) {
        logLine($log_file, count($outstanding) . " farmer(s) still unsent - summary waits for a later run");
        return;
    }

    // Why is each unsent farmer unsent? Use the last failure recorded today.
    $last_response = [];
    $stmt = $conn->prepare("SELECT farmer_id, response FROM sms_logs
                            WHERE status = 'Failed' AND DATE(sent_at) = ? ORDER BY id ASC");
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $last_response[(int)$row['farmer_id']] = (string)$row['response'];
    }
    $stmt->close();

    $need_fixing = 0;   // bad phone, no price
    $check_manually = 0; // timeouts: may have been delivered
    $other = 0;         // everything else
    foreach ($outstanding as $f) {
        $resp = $last_response[(int)$f['id']] ?? '';
        if (strpos($resp, 'PERMANENT:') === 0) $need_fixing++;
        elseif (strpos($resp, 'UNKNOWN:') === 0) $check_manually++;
        else $other++;
    }

    $total = count($farmers);
    $sent_total = $total - count($outstanding);
    $parts = getSmsPartsToday($conn, $today);

    $summary = "Daily SMS Report " . date('d/m/Y') . "\n";
    $summary .= "Milk today: {$total} farmers\n";
    $summary .= "Sent: {$sent_total}\n";
    $summary .= "Not sent: " . count($outstanding) . "\n";
    if (!empty($outstanding)) {
        $summary .= "- fix phone/price: {$need_fixing}\n";
        $summary .= "- check manually: {$check_manually}\n";
        $summary .= "- failed/other: {$other}\n";
        $names = array_map(function ($f) { return $f['name']; }, array_slice($outstanding, 0, 5));
        $summary .= "Missing: " . implode(', ', $names);
        if (count($outstanding) > 5) $summary .= " +" . (count($outstanding) - 5) . " more";
        $summary .= "\n";
    }
    if ($abort_reason) {
        $summary .= "Run stopped: " . substr($abort_reason, 0, 60) . "\n";
    }
    $summary .= "SMS parts: {$parts} (about KES " . number_format($parts * COST_PER_SMS, 2) . ")";

    $result = sendSMS(ADMIN_PHONE, $summary);
    logLine($log_file, "Admin summary SMS: " . ($result['success'] ? 'SENT' : 'FAILED - ' . $result['message']));

    // Email gets the FULL report (per route, per run, every unsent farmer and why).
    $email_ok = false;
    if (ADMIN_EMAIL !== '') {
        $report = buildDetailedReport($conn, $today, $farmers, $outstanding, $last_response, $parts, $abort_reason);
        $subject = "Daily SMS report " . date('d/m/Y') . ": {$sent_total} sent, " . count($outstanding) . " not sent";
        $email_ok = notifyAdmin($subject, $report);
        logLine($log_file, "Admin summary email: " . ($email_ok ? 'SENT' : 'FAILED'));
    }

    // Record the day as done if the SMS OR the email reached you.
    // If both failed, nothing is recorded and the next run tries again.
    if ($result['success'] || $email_ok) {
        $details = json_encode(['sent' => $sent_total, 'not_sent' => count($outstanding), 'parts' => $parts]);
        $failed_count = count($outstanding);
        $ns = $conn->prepare("INSERT INTO notification_logs (sent_date, notification_type, total_sent, total_failed, details)
                              VALUES (NOW(), 'admin_summary', ?, ?, ?)");
        $ns->bind_param("iis", $sent_total, $failed_count, $details);
        $ns->execute();
        $ns->close();
    }
}

// ---------- Main ----------

try {
    $tpl_res = $conn->query("SELECT setting_value FROM sms_settings WHERE setting_key = 'daily_sms_template'");
    $template = $tpl_res ? ($tpl_res->fetch_assoc()['setting_value'] ?? '') : '';

    if (empty($template)) {
        $template = 'Dear {farmerName}, your milk today ({date}): {today_total}L @ KES {rate}/L. Month total: {month_total}L = {month_earn}. Thank you - Dairy System';
        logLine($log_file, "Using default template");
    }

    // Farmers with a collection today (one row per farmer).
    $sql = "SELECT f.id, f.farmer_id, f.name, f.phone, f.route_id,
                   r.name as route_name,
                   COALESCE(SUM(mc.qty), 0) as today_total,
                   MAX(u.name) as collector_name
            FROM milk_collections mc
            JOIN farmers f ON mc.farmer_id = f.id
            JOIN routes r ON f.route_id = r.id
            LEFT JOIN users u ON mc.collector_id = u.id
            WHERE mc.collection_date = ?
            GROUP BY f.id, f.farmer_id, f.name, f.phone, f.route_id, r.name";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $today);
    $stmt->execute();
    $farmers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $total = count($farmers);
    logLine($log_file, "Found {$total} farmers with milk today");

    if ($total === 0) {
        logLine($log_file, "No collections today.");
        if (!$dry_run && SEND_NO_MILK_SUMMARY && date('H:i') >= FINAL_RUN_TIME && !adminSummarySentToday($conn, $today)) {
            $r = sendSMS(ADMIN_PHONE, "Daily SMS Report " . date('d/m/Y') . "\nNo farmers with milk today. No SMS sent.");
            if ($r['success']) {
                $z = 0;
                $d = '{"no_milk":true}';
                $ns = $conn->prepare("INSERT INTO notification_logs (sent_date, notification_type, total_sent, total_failed, details)
                                      VALUES (NOW(), 'admin_summary', ?, ?, ?)");
                $ns->bind_param("iis", $z, $z, $d);
                $ns->execute();
                $ns->close();
            }
        }
        exit();
    }

    // One query each for today's state, instead of one query per farmer.
    $already_sent = getAlreadySentFarmerIds($conn, $today);
    $failure_info = getTodayFailureInfo($conn, $today);
    $month_totals = getMonthTotals($conn, $month_start, $tomorrow);

    $sent = 0;
    $failed = 0;
    $skipped_already_sent = 0;
    $skipped_blocked = 0;
    $failed_list = [];

    // ---- Build the send queue ----
    $queue = [];
    foreach ($farmers as $farmer) {
        $fid = (int)$farmer['id'];

        // Already sent in an earlier run today.
        if (isset($already_sent[$fid])) {
            $skipped_already_sent++;
            continue;
        }

        // Stop retrying: permanent problem, possible timeout duplicate, or too many failures today.
        if (isset($failure_info[$fid]) &&
            ($failure_info[$fid]['blocked'] || $failure_info[$fid]['attempts'] >= MAX_ATTEMPTS_PER_DAY)) {
            $skipped_blocked++;
            continue;
        }

        if ($limit && count($queue) >= $limit) break;

        // Bad phone: log ONCE as PERMANENT, so later runs skip it quietly.
        $phone = formatPhone($farmer['phone'] ?? '');
        if (!$phone) {
            $failed++;
            $failed_list[] = ['name' => $farmer['name'], 'reason' => 'Invalid/missing phone number'];
            if (!$dry_run) {
                logSMS($conn, $fid, $farmer['name'], $farmer['phone'] ?? '', '', 'Failed',
                       'PERMANENT: Invalid phone number format', null, $batch_id);
            }
            logLine($log_file, "SKIP {$farmer['name']} - invalid phone: {$farmer['phone']}");
            continue;
        }

        // No price: do not invent one. Log ONCE as PERMANENT.
        $rate = getMilkPrice($conn, $farmer['route_id'], $today);
        if ($rate === null) {
            $failed++;
            $failed_list[] = ['name' => $farmer['name'], 'reason' => 'No milk price found'];
            if (!$dry_run) {
                logSMS($conn, $fid, $farmer['name'], $phone, '', 'Failed',
                       'PERMANENT: No milk price found for route', null, $batch_id);
            }
            logLine($log_file, "SKIP {$farmer['name']} - no milk price for route {$farmer['route_id']}");
            continue;
        }

        $month_total = $month_totals[$fid] ?? (float)$farmer['today_total'];
        $month_earn = $month_total * $rate;

        $data = [
            'name' => $farmer['name'],
            'today_total' => (float)$farmer['today_total'],
            'collector' => $farmer['collector_name'] ?? 'N/A',
            'route' => $farmer['route_name'],
            'rate' => $rate,
            'month_total' => $month_total,
            'month_earn' => $month_earn,
            'farmer_id' => $farmer['farmer_id'],
        ];

        $message = buildMessage($template, $data);
        if (strlen($message) > 160) {
            logLine($log_file, "NOTE {$farmer['name']}: message is " . strlen($message) . " chars (billed as multiple SMS)");
        }

        $queue[] = ['farmer' => $farmer, 'phone' => $phone, 'message' => $message, 'tries' => 0];
    }

    $queue_total = count($queue);
    logLine($log_file, "Queued {$queue_total}; skipped: already sent={$skipped_already_sent}, stopped retrying={$skipped_blocked}");

    // ---- Dry run: show messages, send nothing, write nothing ----
    // CHANGED v5: --api-test also lands here (it switches dry-run on), then makes ONE test call.
    if ($dry_run) {
        foreach (array_slice($queue, 0, 5) as $q) {
            echo "DRY RUN -> {$q['phone']} (" . strlen($q['message']) . " chars): {$q['message']}\n";
        }
        echo "DRY RUN complete. Would send {$queue_total} SMS. Nothing was sent or logged.\n";

        // --api-test: really call HostPinnacle with testMessage=true, but ONLY to ADMIN_PHONE,
        // so even if the test flag were ignored, no farmer could ever be texted.
        if ($api_test) {
            if (empty($queue)) {
                echo "API TEST skipped: no message in the queue to test with.\n";
            } else {
                $r = sendSmsBatchConcurrent([['mobile' => ADMIN_PHONE, 'message' => $queue[0]['message']]], true);
                echo "API TEST (testMessage=true, sent to ADMIN_PHONE only)\n";
                echo "  class: {$r[0]['class']}   http: {$r[0]['http']}\n";
                echo "  reply: " . ($r[0]['raw'] ?? $r[0]['message']) . "\n";
                echo "  class 'sent' means your login, sender ID and the reply format all work.\n";
            }
        }
        exit();
    }

    // ---- Send in adaptive batches ----
    $pending = $queue;
    $batch_size = BATCH_SIZE;
    $delay = BATCH_DELAY_MICROSEC;
    $retry_streak = 0;       // consecutive batches that needed retries
    $all_failed_streak = 0;  // consecutive batches where EVERY request needed a retry (API down)
    $abort_reason = null;
    $batch_num = 0;
    $deadline = time() + RUN_MAX_SECONDS;

    while (!empty($pending) && !$abort_reason) {
        if (time() > $deadline) {
            logLine($log_file, "Run time limit reached with " . count($pending) . " farmer(s) left - next run continues");
            break;
        }

        $batch_num++;
        $batch = array_splice($pending, 0, $batch_size);

        $items = array_map(function ($q) {
            return ['mobile' => $q['phone'], 'message' => $q['message']];
        }, $batch);

        $results = sendSmsBatchConcurrent($items);
        $retry = [];

        foreach ($batch as $i => $q) {
            $farmer = $q['farmer'];
            $r = $results[$i];

            if ($r['class'] === 'sent') {
                logSMS($conn, $farmer['id'], $farmer['name'], $q['phone'], $q['message'],
                       'Sent', $r['raw'] ?? $r['message'], $r['msgid'] ?? null, $batch_id);
                $sent++;
                continue;
            }

            // Temporary problem (could not connect, rate limited): try this farmer again shortly.
            if ($r['class'] === 'retryable' && $q['tries'] + 1 < MAX_SEND_TRIES) {
                $q['tries']++;
                $retry[] = $q;
                continue;
            }

            // Final failure for this run.
            $response_text = $r['message'];
            if ($r['class'] === 'unknown') {
                // May have been delivered: mark so later runs do NOT resend (avoids duplicates).
                $response_text = 'UNKNOWN: ' . $r['message'];
            }
            logSMS($conn, $farmer['id'], $farmer['name'], $q['phone'], $q['message'],
                   'Failed', $response_text, null, $batch_id);
            $failed++;
            $failed_list[] = ['name' => $farmer['name'], 'reason' => $r['message']];
            logLine($log_file, "FAILED {$farmer['name']} ({$q['phone']}) [{$r['class']}]: {$r['message']}");

            if ($r['class'] === 'fatal') {
                $abort_reason = $r['message'];
            }
        }

        logLine($log_file, "Batch {$batch_num} done (size {$batch_size}) - running totals: sent={$sent}, failed={$failed}");

        // Credits or credentials problem: every remaining request would fail too.
        if ($abort_reason) {
            logLine($log_file, "STOPPING RUN: {$abort_reason}");
            break;
        }

        if (!empty($retry)) {
            $retry_streak++;
            $all_failed_streak = (count($retry) === count($batch)) ? $all_failed_streak + 1 : 0;

            // Two batches in a row where nothing got through: the API is down. Stop, don't grind on.
            if ($all_failed_streak >= 2) {
                $abort_reason = 'API unreachable or rejecting every request';
                logLine($log_file, "STOPPING RUN: {$abort_reason}");
                break;
            }

            // Half or more needed a retry: slow down (smaller batches, longer pauses).
            if (count($retry) * 2 >= count($batch)) {
                $batch_size = max(1, intdiv($batch_size, 2));
                $delay = min($delay * 2, 5000000);
                logLine($log_file, "Slowing down: batch size {$batch_size}, pause " . ($delay / 1000000) . "s");
            }

            // Retried farmers go to the front of the line, after a growing pause.
            $pending = array_merge($retry, $pending);
            sleep(min(30, 5 * $retry_streak));
        } else {
            $retry_streak = 0;
            $all_failed_streak = 0;
            if (!empty($pending)) usleep($delay);
        }
    }

    $left = count($pending);
    if ($abort_reason && $left > 0) {
        logLine($log_file, "{$left} farmer(s) were not attempted; the next run will pick them up");
    }
    if ($abort_reason) {
        notifyAdmin("SMS cron stopped", "Reason: {$abort_reason}\nSent this run: {$sent}\nNot attempted: {$left}");
    }

    logLine($log_file, "Completed: Sent={$sent}, Failed={$failed}, SkippedAlreadySent={$skipped_already_sent}, StoppedRetrying={$skipped_blocked}");

    // Log this run.
    $details = json_encode(['success' => $sent, 'failed' => $failed, 'skipped_already_sent' => $skipped_already_sent,
                            'stopped_retrying' => $skipped_blocked, 'aborted' => $abort_reason,
                            'failed_list' => $failed_list, 'batch' => $batch_id]);
    $ns = $conn->prepare("INSERT INTO notification_logs (sent_date, notification_type, total_sent, total_failed, details)
                          VALUES (NOW(), 'cron_daily', ?, ?, ?)");
    $ns->bind_param("iis", $sent, $failed, $details);
    $ns->execute();
    $ns->close();

    // One admin summary per day, only when the day is finished (see function comment).
    maybeSendAdminSummary($conn, $log_file, $today, $farmers, $abort_reason);

    logLine($log_file, "Cron finished\n");
    echo "Cron completed. Sent: {$sent}, Failed: {$failed}, Skipped(already sent): {$skipped_already_sent}\n";

} catch (Throwable $e) {
    // Any unexpected error (database gone away, etc.): log it, alert, and stop cleanly.
    logLine($log_file, "FATAL ERROR: " . $e->getMessage() . " at line " . $e->getLine());
    notifyAdmin("SMS cron crashed", $e->getMessage() . "\nLine " . $e->getLine());
    exit(1);
}

$conn->close();