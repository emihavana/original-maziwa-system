<?php
// db_backup.php - Daily database backup, emailed every Sunday.
//
// WHAT IT DOES
//   - Every run: dumps the whole database to a .sql file, zips it, saves it in BACKUP_DIR.
//   - On EMAIL_DAY (Sunday): also emails the zip to ADMIN_EMAIL.
//   - Deletes backups older than KEEP_DAYS.
//   - If anything fails, emails you a FAILED alert.
//
// SETTINGS come from .env (loaded by includes/db.php):
//   BACKUP_DIR, KEEP_DAYS, EMAIL_DAY, MAX_ATTACH_MB, ZIP_PASSWORD, ADMIN_EMAIL
//
// CRON (cPanel Cron Jobs, once a day just after midnight):
//   Minute 5, Hour 0, Day *, Month *, Weekday *
//   /usr/local/bin/php /home3/muhokoda/app.emitechsolutions.co.ke/db_backup.php >> /home3/muhokoda/backups/backup_cron.log 2>&1
//   (create the folder first, in Terminal: mkdir -p /home3/muhokoda/backups)
//
// TEST IN TERMINAL
//   /usr/local/bin/php db_backup.php            make a backup now (emails only on Sunday)
//   /usr/local/bin/php db_backup.php --email    make a backup now AND email it, any day

// ---------- Safety guards ----------
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

// ---------- Load .env + DB (db.php loads $env and sets the timezone) ----------
define('CRON_RUN', true);
require_once dirname(__DIR__) . '/includes/db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ---------- Config (from .env) ----------
define('BACKUP_DIR',    $env['BACKUP_DIR'] ?? '/home3/muhokoda/backups');   // keep OUTSIDE any website folder
define('KEEP_DAYS',     (int)($env['KEEP_DAYS'] ?? 30));                    // delete backups older than this
define('ADMIN_EMAIL',   $env['ADMIN_EMAIL'] ?? '');
define('EMAIL_DAY',     (int)($env['EMAIL_DAY'] ?? 0));                     // 0 = Sunday ... 6 = Saturday
define('MAX_ATTACH_MB', (int)($env['MAX_ATTACH_MB'] ?? 20));                // Gmail's limit is 25 MB; bigger zips are not attached
define('ZIP_PASSWORD',  $env['ZIP_PASSWORD'] ?? '');                        // optional: encrypts the zip (AES-256)

$opts = getopt('', ['email']);
$force_email = isset($opts['email']);

// ---------- Lock: no two backups at once ----------
$lock = fopen(__DIR__ . '/backup.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Already running\n");
}

// ---------- Backup folder + log ----------
if (!is_dir(BACKUP_DIR)) mkdir(BACKUP_DIR, 0700, true);
if (!file_exists(BACKUP_DIR . '/.htaccess')) {
    file_put_contents(BACKUP_DIR . '/.htaccess', "Require all denied\n");
}
$log_file = BACKUP_DIR . '/backup.log';

function logLine($msg) {
    global $log_file;
    file_put_contents($log_file, date('Y-m-d H:i:s') . " - {$msg}\n", FILE_APPEND);
}

// ---------- Email (same mail_config.php + PHPMailer as sms_cron.php) ----------
function sendMail($subject, $body, $attachment = null) {
    global $env;   // mail_config.php reads $env, and it is required inside this function

    if (ADMIN_EMAIL === '') {
        logLine("Email skipped: ADMIN_EMAIL is not set in .env");
        return false;
    }
$cfg_file = dirname(__DIR__) . '/includes/mail_config.php';          // script in crons/
$lib  = dirname(__DIR__) . '/lib/PHPMailer/src/';       // script in crons/
    if (!file_exists($cfg_file) || !file_exists($lib . 'PHPMailer.php')) {
        logLine("Email skipped: mail_config.php or PHPMailer not found");
        return false;
    }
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
        $mail->SMTPSecure = ((int)$cfg['port'] === 465) ? 'ssl' : 'tls';
        $mail->Timeout = 60;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($cfg['from_address'], $cfg['from_name']);
        $mail->addAddress(ADMIN_EMAIL);
        $mail->Subject = $subject;
        $mail->Body = $body;
        if ($attachment) $mail->addAttachment($attachment);
        $mail->send();
        return true;
    } catch (Throwable $e) {
        logLine("Email failed: " . $e->getMessage());
        return false;
    }
}

// ---------- Dump helpers ----------

// Column types that are written as plain numbers (everything else is quoted).
const NUMERIC_TYPES = [1, 2, 3, 4, 5, 8, 9, 246];

function sqlValue($conn, $value, $field) {
    if ($value === null) return 'NULL';
    if (in_array($field->type, NUMERIC_TYPES, true)) return $value;
    if ($field->charsetnr == 63 && $value !== '') return '0x' . bin2hex($value); // binary/blob
    return "'" . $conn->real_escape_string($value) . "'";
}

// Writes the whole database to $path as plain SQL. Returns ['tables' => n, 'rows' => n].
function dumpDatabase($conn, $dbname, $path) {
    $fh = fopen($path, 'wb');
    if (!$fh) throw new RuntimeException("Cannot write {$path}");

    fwrite($fh, "-- Database backup: {$dbname}\n-- Created: " . date('Y-m-d H:i:s') . " (Africa/Nairobi)\n\n");
    fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

    $tables = [];
    $views = [];
    $res = $conn->query("SHOW FULL TABLES");
    while ($row = $res->fetch_row()) {
        if (strtoupper($row[1]) === 'VIEW') $views[] = $row[0];
        else $tables[] = $row[0];
    }
    $res->free();

    $total_rows = 0;

    foreach ($tables as $t) {
        $create = $conn->query("SHOW CREATE TABLE `{$t}`")->fetch_row()[1];
        fwrite($fh, "-- Table: {$t}\nDROP TABLE IF EXISTS `{$t}`;\n{$create};\n\n");

        $res = $conn->query("SELECT * FROM `{$t}`", MYSQLI_USE_RESULT);
        $fields = $res->fetch_fields();
        $cols = implode(',', array_map(function ($f) { return '`' . $f->name . '`'; }, $fields));

        $batch = [];
        while ($row = $res->fetch_row()) {
            $vals = [];
            foreach ($row as $i => $v) $vals[] = sqlValue($conn, $v, $fields[$i]);
            $batch[] = '(' . implode(',', $vals) . ')';
            $total_rows++;
            if (count($batch) >= 200) {
                fwrite($fh, "INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) {
            fwrite($fh, "INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
        }
        $res->free();
        fwrite($fh, "\n");
    }

    foreach ($views as $v) {
        $create = $conn->query("SHOW CREATE VIEW `{$v}`")->fetch_row()[1];
        fwrite($fh, "-- View: {$v}\nDROP VIEW IF EXISTS `{$v}`;\n{$create};\n\n");
    }

    fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n-- Dump completed " . date('Y-m-d H:i:s') . "\n");
    fclose($fh);

    return ['tables' => count($tables), 'rows' => $total_rows];
}

// Zips the .sql file (or gzips it if the zip extension is missing). Deletes the plain .sql afterwards. also use password for encryption
function packBackup($sqlPath) {
    if (class_exists('ZipArchive')) {
        $zipPath = preg_replace('/\.sql$/', '.zip', $sqlPath);
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create zip {$zipPath}");
        }
        $zip->addFile($sqlPath, basename($sqlPath));
        if (ZIP_PASSWORD !== '') {
            if (!$zip->setEncryptionName(basename($sqlPath), ZipArchive::EM_AES_256, ZIP_PASSWORD)) {
                $zip->close();
                if (file_exists($zipPath)) unlink($zipPath);
                throw new RuntimeException("Zip encryption not supported on this server");
            }
        }
        if (!$zip->close()) throw new RuntimeException("Zip could not be saved");
        unlink($sqlPath);
        return $zipPath;
    }

    if (ZIP_PASSWORD !== '') {
        throw new RuntimeException("ZipArchive missing, cannot encrypt the backup");
    }

    $gzPath = $sqlPath . '.gz';
    $in = fopen($sqlPath, 'rb');
    $out = gzopen($gzPath, 'wb9');
    while (!feof($in)) gzwrite($out, fread($in, 1048576));
    fclose($in);
    gzclose($out);
    unlink($sqlPath);
    return $gzPath;
}

// ---------- Main ----------
$sqlPath = null;
try {
    $conn->set_charset('utf8mb4');

    $dbname = $conn->query("SELECT DATABASE()")->fetch_row()[0];
    if (!$dbname) throw new RuntimeException("No database selected by includes/db.php");

    $stamp = date('Y-m-d_Hi');
    $sqlPath = BACKUP_DIR . "/db_{$dbname}_{$stamp}.sql";

    logLine("Backup started: {$dbname}");
    $stats = dumpDatabase($conn, $dbname, $sqlPath);

    // Sanity check: the dump must end with its completion marker.
    $tail = file_get_contents($sqlPath, false, null, max(0, filesize($sqlPath) - 200));
    if (strpos($tail, '-- Dump completed') === false) {
        throw new RuntimeException("Dump file looks incomplete");
    }

    $file = packBackup($sqlPath);
    $sqlPath = null;
    $size = filesize($file);
    $size_mb = round($size / 1048576, 2);
    logLine("Backup OK: " . basename($file) . " ({$size_mb} MB, {$stats['tables']} tables, {$stats['rows']} rows)");

    // Delete old backups.
    $deleted = 0;
    foreach (glob(BACKUP_DIR . '/db_*') as $old) {
        if (is_file($old) && filemtime($old) < time() - KEEP_DAYS * 86400) {
            unlink($old);
            $deleted++;
        }
    }
    if ($deleted) logLine("Deleted {$deleted} backup(s) older than " . KEEP_DAYS . " days");

    // Weekly email (or forced with --email).
    if ($force_email || (int)date('w') === EMAIL_DAY) {
        $body = "Database backup {$dbname}\n"
              . "Created : " . date('l d M Y H:i') . "\n"
              . "File    : " . basename($file) . " ({$size_mb} MB)\n"
              . "Tables  : {$stats['tables']}\n"
              . "Rows    : {$stats['rows']}\n"
              . "Stored  : " . BACKUP_DIR . " (last " . KEEP_DAYS . " days kept)\n";

        if ($size <= MAX_ATTACH_MB * 1048576) {
            $ok = sendMail("DB backup {$dbname} " . date('d/m/Y'), $body, $file);
        } else {
            $ok = sendMail("DB backup {$dbname} " . date('d/m/Y') . " (NOT attached, too large)",
                           $body . "\nThe zip is larger than " . MAX_ATTACH_MB . " MB, so it was not attached. Download it from the server.\n");
        }
        logLine("Weekly email: " . ($ok ? 'SENT' : 'FAILED'));
    }

    echo "Backup OK: " . basename($file) . " ({$size_mb} MB)\n";

} catch (Throwable $e) {
    if ($sqlPath && file_exists($sqlPath)) unlink($sqlPath);   // do not leave a broken dump behind
    logLine("BACKUP FAILED: " . $e->getMessage() . " at line " . $e->getLine());
    sendMail("DB BACKUP FAILED " . date('d/m/Y'), $e->getMessage() . "\nLine " . $e->getLine());
    echo "BACKUP FAILED: " . $e->getMessage() . "\n";
    exit(1);
}