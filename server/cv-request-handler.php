<?php
declare(strict_types=1);

/** Live Request a CV receiver. Configuration remains exclusively on the host. */
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function fail(int $code, string $message): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'message' => $message]);
    exit;
}
$configPath = __DIR__ . '/.security-check-rewrite/unstuck-mail-config.php';
if (!is_file($configPath)) fail(503, 'Service unavailable');
$config = require $configPath;
if (!is_array($config) || ($config['enabled'] ?? true) !== true) fail(503, 'Service unavailable');
$store = dirname($configPath);
if (!is_dir($store) || !is_writable($store)) fail(503, 'Service unavailable');
$from = (string)($config['sender'] ?? '');
if (!filter_var($from, FILTER_VALIDATE_EMAIL)) fail(503, 'Service unavailable');
$pdfs = [
 'rf' => $store . '/cv-pdfs/RF_CV_UK.pdf',
 'embedded' => $store . '/cv-pdfs/Embedded_CV_UK.pdf',
 'python' => $store . '/cv-pdfs/Python_Test_Software_Automation_CV_UK.pdf'
];
function cvLog(string $event, string $ref, array $basis = []): void {
    // Reuse the private store already verified writable for pending requests.
    // The hosting access rule protecting .security-check-rewrite must remain enabled.
    global $store;
    error_log('CV delivery ' . $event . ' ref=' . substr($ref, 0, 12));
    $record = [
        'time' => gmdate('Y-m-d\\TH:i:s\\Z'),
        'event' => $event,
        'ref' => substr($ref, 0, 12),
        'cv' => array_values(array_intersect(['rf', 'embedded', 'python'], $basis)),
    ];
    $line = json_encode($record, JSON_UNESCAPED_SLASHES);
    if ($line === false || @file_put_contents($store . '/cv-events.jsonl', $line . "\n", FILE_APPEND | LOCK_EX) === false) {
        error_log('CV audit write failed in private store');
    }
}
/** Private persistent counters: only keyed, pseudonymous recipient IDs are stored. */
function cvStatsRecord(array $config, string $email, array $basis): array {
    global $store;
    $secret = (string)($config['stats_secret'] ?? '');
    if (strlen($secret) < 32) throw new RuntimeException('CV statistics secret is missing');
    $path = $store . '/cv-stats.json';
    $fp = @fopen($path, 'c+');
    if (!$fp) throw new RuntimeException('CV statistics file unavailable');
    try {
        if (!flock($fp, LOCK_EX)) throw new RuntimeException('CV statistics lock failed');
        rewind($fp);
        $raw = stream_get_contents($fp);
        if ($raw === false) throw new RuntimeException('CV statistics read failed');
        $state = ($raw === '') ? [
            'deliveries' => 0,
            'unique' => [],
            'cv' => ['rf' => 0, 'embedded' => 0, 'python' => 0]
        ] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || !isset($state['deliveries'], $state['unique'], $state['cv']) ||
            !is_array($state['unique']) || !is_array($state['cv'])) {
            throw new RuntimeException('CV statistics format invalid');
        }
        $id = hash_hmac('sha256', strtolower(trim($email)), $secret);
        $state['unique'][$id] = true;
        $state['deliveries']++;
        foreach (array_unique($basis) as $idOfCv) {
            if (in_array($idOfCv, ['rf', 'embedded', 'python'], true)) {
                $state['cv'][$idOfCv] = ($state['cv'][$idOfCv] ?? 0) + 1;
            }
        }
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        rewind($fp);
        if (fwrite($fp, $json) !== strlen($json) || !ftruncate($fp, strlen($json)) || !fflush($fp)) {
            throw new RuntimeException('CV statistics write failed');
        }
        return ['deliveries' => $state['deliveries'], 'unique' => count($state['unique']), 'cv' => $state['cv']];
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/** Notification failure never changes the visitor-facing delivery result. */
function cvNotifyDelivery(array $config, string $from, string $ref, array $basis, ?array $stats): void {
    $to = (string)($config['notification_email'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;
    $body = "Confirmed CV delivery\n"
          . 'Time: ' . gmdate('Y-m-d H:i:s') . " UTC\n"
          . 'Profiles: ' . implode(', ', $basis) . "\n"
          . 'Reference: ' . substr($ref, 0, 12) . "\n";
    if ($stats !== null) {
        $body .= "\nLifetime statistics (since counters enabled)\n"
               . 'Successful deliveries: ' . $stats['deliveries'] . "\n"
               . 'Unique recipients: ' . $stats['unique'] . "\n"
               . 'RF: ' . ($stats['cv']['rf'] ?? 0) . "\n"
               . 'Embedded: ' . ($stats['cv']['embedded'] ?? 0) . "\n"
               . 'Python/test: ' . ($stats['cv']['python'] ?? 0) . "\n";
    }
    smtpSend($config, $to, $from, $from, $body, [], 'Unstuck Engineering - CV delivered');
}

function confirmPage(string $message): never {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CV request</title><body style="background:#111821;color:#f3f5f7;font:16px/1.5 system-ui;max-width:40rem;margin:12vh auto;padding:1.5rem"><h1>Request a CV</h1><p>' .
         htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
         '</p><p><a style="color:#b9d8ff" href="/cv-request.html">Return to Request a CV</a></p></body></html>';
    exit;
}
function smtpLine($socket): string {
    $line = fgets($socket, 2048);
    if ($line === false) throw new RuntimeException('SMTP read failure');
    return $line;
}
function smtpReply($socket, array $accepted): void {
    do {
        $line = smtpLine($socket);
        if (!preg_match('/^([0-9]{3})([ -])/', $line, $m)) throw new RuntimeException('SMTP response invalid');
    } while ($m[2] === '-');
    if (!in_array((int)$m[1], $accepted, true)) throw new RuntimeException('SMTP rejected command');
}
function smtpCommand($socket, string $command, array $accepted): void {
    if (fwrite($socket, $command . "\r\n") === false) throw new RuntimeException('SMTP write failure');
    smtpReply($socket, $accepted);
}
function smtpSend(array $config, string $to, string $from, string $reply, string $body, array $attachments = [], string $subject = 'Unstuck Engineering - CV request'): void {
    // Supports conventional keys and the established host-config naming variants.
    $user = (string)($config['smtp_username'] ?? $config['smtp_user'] ?? $config['username'] ?? '');
    $pass = (string)($config['smtp_password'] ?? $config['smtp_pass'] ?? $config['password'] ?? '');
    if ($user === '' || $pass === '') throw new RuntimeException('SMTP credentials not configured');
    $host = (string)($config['smtp_host'] ?? 'mail.1984.is');
    $port = (int)($config['smtp_port'] ?? 475);
    if ($host !== 'mail.1984.is' || $port !== 475) throw new RuntimeException('SMTP endpoint not approved');
    $context = stream_context_create(['ssl' => ['verify_peer'=>true, 'verify_peer_name'=>true]]);
    $socket = @stream_socket_client('ssl://' . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) throw new RuntimeException('SMTP connection failed');
    stream_set_timeout($socket, 20);
    try {
        smtpReply($socket, [220]);
        smtpCommand($socket, 'EHLO unstuckengineering.com', [250]);
        smtpCommand($socket, 'AUTH LOGIN', [334]);
        smtpCommand($socket, base64_encode($user), [334]);
        smtpCommand($socket, base64_encode($pass), [235]);
        smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtpCommand($socket, 'DATA', [354]);
        $headers = 'From: ' . $from . "\r\n" .
            'Reply-To: ' . $reply . "\r\n" .
            'To: ' . $to . "\r\n" .
            'Subject: ' . $subject . "\r\n" .
            'MIME-Version: 1.0' . "\r\n" .
            'Content-Type: text/plain; charset=UTF-8' . "\r\n";
        if ($attachments) {
            $boundary = 'cv-' . bin2hex(random_bytes(12));
            $headers = str_replace('Content-Type: text/plain; charset=UTF-8',
                'Content-Type: multipart/mixed; boundary="' . $boundary . '"', $headers);
            $message = $headers . "\r\n--" . $boundary .
                "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $body;
            foreach ($attachments as $name => $data) {
                $message .= "\r\n--" . $boundary .
                    "\r\nContent-Type: application/pdf; name=\"" . $name . "\"\r\n" .
                    "Content-Disposition: attachment; filename=\"" . $name . "\"\r\n" .
                    "Content-Transfer-Encoding: base64\r\n\r\n" .
                    chunk_split(base64_encode($data), 76, "\r\n");
            }
            $message .= "\r\n--" . $boundary . "--\r\n";
        } else {
            $message = $headers . "\r\n" . $body;
        }
        $message = str_replace(["\r\n", "\r"], "\n", $message);
        $message = preg_replace('/^\./m', '..', $message);
        $message = str_replace("\n", "\r\n", $message);
        smtpCommand($socket, $message . "\r\n.", [250]);
        smtpCommand($socket, 'QUIT', [221]);
    } finally { fclose($socket); }
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['confirm'])) {
    $token = $_GET['confirm'];
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) confirmPage('Invalid confirmation link.');
    $ref = hash('sha256', $token);
    $file = $store . '/cv-pending-' . $ref . '.json';
    $h = @fopen($file, 'r+');
    if (!$h) confirmPage('Confirmation link is expired or already used.');
    try {
        if (!flock($h, LOCK_EX)) confirmPage('Please retry later.');
        $request = json_decode(stream_get_contents($h) ?: '', true);
        if (!is_array($request) || ($request['expires'] ?? 0) < time() || !hash_equals((string)($request['token_hash'] ?? ''), $ref)) {
            @unlink($file);
            confirmPage('Confirmation link is expired or already used.');
        }
        $attachments = [];
        foreach ($request['basis'] as $id) {
            if (!isset($pdfs[$id]) || !is_file($pdfs[$id]) || filesize($pdfs[$id]) > 2000000) {
                cvLog('missing_pdf', $ref, $request['basis']); confirmPage('CV files are temporarily unavailable.');
            }
            $data = file_get_contents($pdfs[$id]);
            if ($data === false || !str_starts_with($data, '%PDF-')) {
                cvLog('invalid_pdf', $ref, $request['basis']); confirmPage('CV files are temporarily unavailable.');
            }
            $attachments[basename($pdfs[$id])] = $data;
        }
        try {
            smtpSend($config, $request['email'], $from, $from,
                "Thank you for your interest in Unstuck Engineering.\n\nThe selected CV profiles are attached.\n\n",
                $attachments, 'Your requested engineering CV');
        } catch (Throwable $e) {
            cvLog('delivery_failed', $ref, $request['basis']);
            confirmPage('Unable to send the CV at present. Please try the link later.');
        }
        @unlink($file);
        cvLog('delivered', $ref, $request['basis']);
        // Separate stats/notification configuration; SMTP config is unchanged.
        $cvStats = null;
        $cvFeatureConfig = [];
        try {
            $cvFeatureConfigPath = $store . '/cv-stats-config.php';
            if (!is_file($cvFeatureConfigPath)) {
                throw new RuntimeException('CV feature config missing');
            }
            $cvFeatureConfig = require $cvFeatureConfigPath;
            if (!is_array($cvFeatureConfig)) {
                throw new RuntimeException('CV feature config invalid');
            }
            $cvStats = cvStatsRecord($cvFeatureConfig, (string)$request['email'], $request['basis']);
        } catch (Throwable $e) {
            error_log('CV statistics update failed');
        }
        try {
            // SMTP credentials remain exclusively in the existing $config.
            $notifyConfig = $config;
            $notifyConfig['notification_email'] = $cvFeatureConfig['notification_email'] ?? '';
            cvNotifyDelivery($notifyConfig, $from, $ref, $request['basis'], $cvStats);
        } catch (Throwable $e) {
            error_log('CV notification send failed');
        }
        confirmPage('Your selected CV files have been sent to your email address.');
    } finally {
        flock($h, LOCK_UN); fclose($h);
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST'); fail(405, 'Method not allowed');
}
if (!str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/x-www-form-urlencoded')) fail(415, 'Unsupported form encoding');
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) fail(413, 'Submission too large');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (!in_array($origin, ['https://www.unstuckengineering.com', 'https://unstuckengineering.com'], true)) fail(403, 'Origin rejected');
if (!empty($_POST['website'] ?? '')) fail(400, 'Invalid submission');
function field(string $name, int $max): string {
    $value = $_POST[$name] ?? '';
    if (!is_string($value)) fail(422, 'Invalid field');
    $value = trim($value);
    if (strlen($value) > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value)) fail(422, 'Invalid field');
    return $value;
}
function selected(string $name, array $allowed, int $max): array {
    $values = $_POST[$name] ?? [];
    if (!is_array($values) || count($values) > $max) fail(422, 'Invalid selection');
    foreach ($values as $value) {
        if (!is_string($value) || !in_array($value, $allowed, true)) fail(422, 'Invalid selection');
    }
    return array_values(array_unique($values));
}

$email = field('email', 254);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail(422, 'Valid email required');
$organisation = field('organisation', 160);
$message = field('message', 2000);
$reason = field('reason', 80);
if ($reason !== '' && !in_array($reason, ['Just exploring possibilities','Potential engineering project','Possible position or collaboration'], true)) fail(422, 'Invalid reason');
$areas = selected('areas', ['RF / microwave','Analogue / power electronics','Embedded hardware / firmware','Python / test automation','Measurement / validation','Multidisciplinary / other'], 6);
$basis = selected('cv_basis', ['rf','embedded','python'], 3);
if (!$areas || !$basis) fail(422, 'Select an interest and CV basis');

// Per-IP short window throttling via a directory outside the document root.
// Atomic lock protects increments against concurrent requests.
$rateDir = $store;
if (!$rateDir || !is_dir($rateDir) || !is_writable($rateDir)) fail(503, 'Enquiries temporarily unavailable');
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$salt = (string)($config['rate_salt'] ?? $config['smtp_password'] ?? $config['smtp_pass'] ?? $config['password'] ?? '');
if ($salt === '') fail(503, 'Enquiries temporarily unavailable');
$key = hash_hmac('sha256', $ip, $salt);
$path = rtrim($rateDir, '/') . '/cv-' . $key . '.json';
$fh = fopen($path, 'c+');
if (!$fh) fail(503, 'Enquiries temporarily unavailable');
try {
    if (!flock($fh, LOCK_EX)) fail(503, 'Enquiries temporarily unavailable');
    $raw = stream_get_contents($fh);
    $record = json_decode($raw ?: '', true);
    $now = time();
    if (!is_array($record) || ($record['since'] ?? 0) <= $now - 900) $record = ['since' => $now, 'count' => 0];
    if ($record['count'] >= 3) fail(429, 'Too many requests; try later');
    ++$record['count'];
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, json_encode($record));
    fflush($fh);
} finally {
    flock($fh, LOCK_UN);
    fclose($fh);
}
$token = bin2hex(random_bytes(32));
$ref = hash('sha256', $token);
$pending = $store . '/cv-pending-' . $ref . '.json';
$record = ['token_hash'=>$ref, 'expires'=>time()+1800, 'email'=>$email, 'basis'=>$basis];
if (file_put_contents($pending, json_encode($record), LOCK_EX) === false) fail(503, 'Service unavailable');
@chmod($pending, 0600);
$link = 'https://www.unstuckengineering.com/cv-request-handler.php?confirm=' . $token;
try {
    smtpSend($config, $email, $from, $from,
        "Please confirm your CV request by opening this link within 30 minutes:\n\n" . $link .
        "\n\nIf you did not request these CVs, ignore this email.\n",
        [], 'Confirm your Unstuck Engineering CV request');
    cvLog('confirmation_sent', $ref, $basis);
} catch (Throwable $e) {
    @unlink($pending);
    cvLog('confirmation_failed', $ref, $basis);
    fail(502, 'Unable to send verification email. Please try later.');
}
echo json_encode(['ok'=>true, 'message'=>'Check your email for a confirmation link.']);
