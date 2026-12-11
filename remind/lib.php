<?php
declare(strict_types=1);
// Delad kod för api.php och notify.php. Inga externa paket.

$GLOBALS['CFG'] = is_file(__DIR__ . '/config.php') ? (require __DIR__ . '/config.php') : null;
function cfg(string $k, $d = null) { return ($GLOBALS['CFG'][$k] ?? $d); }
function need_config(): void {
    if (!is_array($GLOBALS['CFG']) || strlen((string)cfg('secret', '')) < 20) { http_response_code(500); echo 'config.php saknas eller är ofullständig'; exit; }
}

function data_dir(): string {
    $d = (string)cfg('data_dir', __DIR__ . '/data');
    if (!is_dir($d)) mkdir($d, 0750, true);
    $ht = $d . '/.htaccess';
    if (!is_file($ht)) file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    if (!is_file($d . '/index.html')) file_put_contents($d . '/index.html', '');
    return $d;
}

/** Läs-ändra-skriv med lås. $fn får databasen som referens. */
function with_db(callable $fn) {
    $h = fopen(data_dir() . '/db.json', 'c+');
    if (!$h) throw new RuntimeException('kan inte öppna databasen');
    flock($h, LOCK_EX);
    $raw = stream_get_contents($h);
    $db = $raw ? json_decode($raw, true) : null;
    if (!is_array($db)) $db = [];
    $db += ['subs' => [], 'rate' => [], 'snapshot' => null, 'sent' => [], 'delivered' => []];
    try { $res = $fn($db); }
    finally {
        ftruncate($h, 0); rewind($h);
        fwrite($h, json_encode($db, JSON_UNESCAPED_UNICODE));
        fflush($h); flock($h, LOCK_UN); fclose($h);
    }
    return $res;
}

function sub_id(string $email): string { return hash('sha256', mb_strtolower(trim($email))); }
function tok_hash(string $t): string { return hash('sha256', $t); }
function new_token(string $id): string { return substr($id, 0, 24) . '.' . bin2hex(random_bytes(16)); }
function unsub_sig(string $id): string { return hash_hmac('sha256', 'unsub:' . $id, (string)cfg('secret')); }
function unsub_url(string $id): string { return cfg('api_url') . '?a=unsub&i=' . $id . '&u=' . unsub_sig($id); }
function valid_email(string $e): bool { return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n]/', $e); }
function clean_line(string $s): string { return trim(preg_replace('/[\r\n]+/', ' ', $s)); }
function mask_email(string $e): string { [$u, $d] = explode('@', $e, 2) + ['', '']; return mb_substr($u, 0, 2) . '***@' . $d; }

/** Hitta prenumerant via enhetstoken. Returnerar [id, &sub] eller null. */
function find_by_token(array &$db, string $token): ?string {
    if (!preg_match('/^[a-f0-9]{24}\.[a-f0-9]{32}$/', $token)) return null;
    $h = tok_hash($token); $pre = substr($token, 0, 24);
    foreach ($db['subs'] as $id => $s) {
        if (strncmp($id, $pre, 24) !== 0 || empty($s['confirmed'])) continue;
        foreach ($s['toks'] ?? [] as $t) if (hash_equals($t, $h)) return $id;
    }
    return null;
}

// ---------- Svenska texter ----------
function sv_date(string $t): string {
    $m = ['Jan'=>'jan','Feb'=>'feb','Mar'=>'mars','Apr'=>'apr','May'=>'maj','Jun'=>'juni','Jul'=>'juli','Aug'=>'aug','Sep'=>'sep','Oct'=>'okt','Nov'=>'nov','Dec'=>'dec'];
    $t = preg_replace('/^Streaming now$/i', 'Streamas nu', $t);
    $t = preg_replace('/\((?:date )?T(?:BA|BC)\)/i', '(datum ej klart)', $t);
    return preg_replace_callback('/\b(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\b/', fn($x) => $m[$x[1]], $t);
}
function sv_status(string $s): string {
    return ['Confirmed'=>'Bekräftad','Reported'=>'Rapporterad','TBA'=>'Ej klart','Date TBC'=>'Datum ej klart','Streaming'=>'Streamas'][$s] ?? $s;
}

// ---------- SMTP (minimal, utan externa paket) ----------
function smtp_read($fp): array {
    $code = 0; $text = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $text .= $line; $code = (int)substr($line, 0, 3);
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    return [$code, trim($text)];
}
function smtp_cmd($fp, string $cmd, array $ok): string {
    if ($cmd !== '') fwrite($fp, $cmd . "\r\n");
    [$code, $text] = smtp_read($fp);
    if (!in_array($code, $ok, true)) throw new RuntimeException('SMTP: ' . preg_replace('/(AUTH \w+ ).*/', '$1***', $cmd) . ' -> ' . $text);
    return $text;
}
function smtp_send(string $to, string $subject, string $body, array $headers = []): void {
    $host = (string)cfg('smtp_host'); $port = (int)cfg('smtp_port', 465); $sec = (string)cfg('smtp_secure', 'ssl');
    $ctx = stream_context_create(['ssl' => ['verify_peer' => (bool)cfg('smtp_verify_peer', true), 'verify_peer_name' => (bool)cfg('smtp_verify_peer', true), 'SNI_enabled' => true, 'peer_name' => $host]]);
    $fp = stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("SMTP: kan inte ansluta ($es)");
    stream_set_timeout($fp, 20);
    try {
        smtp_cmd($fp, '', [220]);
        $name = parse_url((string)cfg('api_url'), PHP_URL_HOST) ?: 'localhost';
        smtp_cmd($fp, 'EHLO ' . $name, [250]);
        if ($sec === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('SMTP: STARTTLS misslyckades');
            smtp_cmd($fp, 'EHLO ' . $name, [250]);
        }
        if ((string)cfg('smtp_user', '') !== '') {
            smtp_cmd($fp, 'AUTH LOGIN', [334]);
            smtp_cmd($fp, base64_encode((string)cfg('smtp_user')), [334]);
            smtp_cmd($fp, base64_encode((string)cfg('smtp_pass')), [235]);
        }
        $from = (string)cfg('mail_from');
        smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);
        $fromName = '=?UTF-8?B?' . base64_encode(clean_line((string)cfg('mail_from_name', 'Bevakningslista'))) . '?=';
        $h = [
            'From: ' . $fromName . ' <' . $from . '>', 'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode(clean_line($subject)) . '?=',
            'Date: ' . date('r'), 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $name . '>',
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64',
        ];
        foreach ($headers as $k => $v) $h[] = $k . ': ' . clean_line($v);
        $msg = implode("\r\n", $h) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
        $msg = preg_replace('/^\./m', '..', $msg);
        fwrite($fp, $msg . "\r\n.\r\n");
        [$c, $t] = smtp_read($fp);
        if ($c !== 250) throw new RuntimeException('SMTP: DATA -> ' . $t);
        @fwrite($fp, "QUIT\r\n");
    } finally { fclose($fp); }
}
function mail_to(string $to, string $subject, string $body, ?string $id = null): void {
    $h = [];
    if ($id) { $u = unsub_url($id); $h['List-Unsubscribe'] = '<' . $u . '>'; $h['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click'; }
    smtp_send($to, $subject, $body, $h);
}
