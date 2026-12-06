<?php
/**
 * GO International – lead endpoint for the "Étudier en France" landing page.
 * Receives JSON from the 3-step forms. One row per lead_id in leads/leads.csv
 * (separator ";", opens directly in Excel): step 1 creates the row,
 * the final step updates it.
 * Every lead (partial after step 1, then complete) is also sent to the n8n
 * webhook, with the same lead_id, after the visitor has their answer.
 *
 * Configuration (never commit real values):
 *   GO_WEBHOOK_URL  n8n webhook URL. Environment variable (Docker / Coolify), or
 *                   define it in config.php next to this file (classic PHP hosting).
 *                   Empty = leads are only saved to the CSV.
 *   LEADS_DIR       folder for leads.csv. Default: ./leads (Docker image: /data/leads,
 *                   outside the web root, on a persistent volume).
 */
if (is_file(__DIR__ . '/config.php')) {
    require __DIR__ . '/config.php'; // optional, git-ignored: define('GO_WEBHOOK_URL', '...');
}
ini_set('display_errors', '0'); // never leak notices into the JSON response
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function respond(int $code, array $payload): void {
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$raw = file_get_contents('php://input', false, null, 0, 10000);
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    respond(400, ['ok' => false, 'error' => 'bad_request']);
}

// Honeypot: bots fill the hidden "website" field
if (!empty($data['website'])) {
    respond(200, ['ok' => true]);
}

$fields = ['date', 'maj', 'etape', 'prenom', 'nom', 'telephone', 'email', 'niveau', 'type_etudes',
           'ville', 'budget', 'destination', 'form', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term',
           'utm_content', 'gclid', 'fbclid', 'referrer', 'page', 'ip', 'lead_id'];
$required = ['prenom', 'telephone']; // "nom" can be empty: the form asks for one full name
$phoneRe = '/^(?:(?:\+212|00212|0)[5-7]\d{8}|(?:\+|00)[1-9]\d{7,14})$/';

foreach ($required as $f) {
    if (!isset($data[$f]) || trim((string)$data[$f]) === '') {
        respond(422, ['ok' => false, 'error' => 'invalid', 'fields' => [$f]]);
    }
}
$phone = preg_replace('/[\s.\-()]/', '', (string)$data['telephone']);
if (!preg_match($phoneRe, $phone)) {
    respond(422, ['ok' => false, 'error' => 'invalid', 'fields' => ['telephone']]);
}
$email = trim((string)($data['email'] ?? ''));
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(422, ['ok' => false, 'error' => 'invalid', 'fields' => ['email']]);
}

function clean($v, int $limit = 200): string {
    $v = trim(preg_replace('/[\r\n\t]+/', ' ', (string)($v ?? '')));
    // UTF-8 safe truncation (works even without the mbstring extension)
    if (function_exists('mb_substr')) {
        $v = mb_substr($v, 0, $limit, 'UTF-8');
    } elseif (preg_match('/^.{0,' . $limit . '}/su', $v, $m)) {
        $v = $m[0];
    } else {
        $v = substr($v, 0, $limit);
    }
    // Prevent CSV/Excel formula injection
    if ($v !== '' && strpos('=+-@', $v[0]) !== false) {
        $v = "'" . $v;
    }
    return $v;
}

$now = date('Y-m-d H:i:s');
$row = [];
foreach ($fields as $f) {
    $row[$f] = clean($data[$f] ?? '', in_array($f, ['page', 'referrer'], true) ? 300 : 200);
}
$row['telephone'] = $phone;
$leadId = (string)($data['lead_id'] ?? '');
$row['lead_id'] = preg_match('/^[A-Za-z0-9-]{8,64}$/', $leadId) ? $leadId : bin2hex(random_bytes(16));
$row['date'] = $now;
$row['maj'] = $now;
$row['ip'] = $_SERVER['REMOTE_ADDR'] ?? '';

$dir = rtrim(getenv('LEADS_DIR') ?: (__DIR__ . '/leads'), '/');
if (!is_dir($dir)) {
    mkdir($dir, 0750, true);
}
// Block web access to the leads folder if it sits inside the web root (Apache)
if (!file_exists($dir . '/.htaccess')) {
    file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
}
if (!file_exists($dir . '/index.html')) {
    file_put_contents($dir . '/index.html', '');
}

$file = $dir . '/leads.csv';
$fh = fopen($file, 'c+');
if (!$fh) {
    respond(500, ['ok' => false, 'error' => 'storage']);
}
flock($fh, LOCK_EX);

// Read existing rows (skip the UTF-8 BOM)
$rows = [];
$bom = fread($fh, 3);
if ($bom !== "\xEF\xBB\xBF") {
    rewind($fh);
}
$header = fgetcsv($fh, 0, ';', '"', '');
if ($header) {
    while (($line = fgetcsv($fh, 0, ';', '"', '')) !== false) {
        if ($line === [null]) continue;
        $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
    }
}

// Insert or update by lead_id (new non-empty values win, first date is kept)
$found = false;
$lead = $row; // full record sent to the webhook (step 1 data + later steps)
foreach ($rows as &$old) {
    if (($old['lead_id'] ?? '') === $row['lead_id']) {
        foreach ($row as $k => $v) {
            if ($v !== '' || !isset($old[$k])) {
                $old[$k] = ($k === 'date' && !empty($old['date'])) ? $old['date'] : $v;
            }
        }
        $lead = $old;
        $found = true;
        break;
    }
}
unset($old);
if (!$found) {
    $rows[] = $row;
}

ftruncate($fh, 0);
rewind($fh);
fwrite($fh, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
fputcsv($fh, $fields, ';', '"', '');
foreach ($rows as $r) {
    $out = [];
    foreach ($fields as $f) {
        $out[] = $r[$f] ?? '';
    }
    fputcsv($fh, $out, ';', '"', '');
}
fflush($fh);
flock($fh, LOCK_UN);
fclose($fh);

// Answer the visitor first, then forward the lead to n8n
http_response_code(200);
echo json_encode(['ok' => true, 'lead_id' => $row['lead_id']]);
ignore_user_abort(true);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
forward_to_webhook($lead, $dir);
exit;

function forward_to_webhook(array $lead, string $dir): void {
    // Undo the Excel safety quote added by clean(): n8n gets the real values
    foreach ($lead as $k => $v) {
        if (strlen($v) > 1 && $v[0] === "'" && strpos('=+-@', $v[1]) !== false) {
            $lead[$k] = substr($v, 1);
        }
    }
    $lead['statut'] = ($lead['etape'] ?? '') === 'complet' ? 'complet' : 'partiel';
    $body = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $url = getenv('GO_WEBHOOK_URL') ?: (defined('GO_WEBHOOK_URL') ? GO_WEBHOOK_URL : '');
    if ($url === '') {
        return; // no webhook configured: the lead is already safe in leads.csv
    }
    $code = 0;
    $err = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $body,
            'timeout' => 10,
            'ignore_errors' => true,
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
        if ($res === false && !$code) $err = 'no_response';
    }
    if ($code < 200 || $code >= 300) {
        // Keep a trace: the lead itself is safe in leads.csv
        @file_put_contents($dir . '/webhook-errors.log',
            date('Y-m-d H:i:s') . ' ' . ($lead['lead_id'] ?? '') . ' ' . ($lead['etape'] ?? '') . ' HTTP ' . $code . ' ' . $err . "\n",
            FILE_APPEND | LOCK_EX);
    }
}
