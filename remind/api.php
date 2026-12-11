<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
need_config();

// ---- CORS: bara sidans egen adress får anropa API:t från webbläsaren ----
$p = parse_url((string)cfg('site_url'));
$origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
if (($_SERVER['HTTP_ORIGIN'] ?? '') === $origin) { header('Access-Control-Allow-Origin: ' . $origin); header('Vary: Origin'); header('Access-Control-Allow-Headers: Content-Type'); header('Access-Control-Allow-Methods: POST, OPTIONS'); }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
header('X-Content-Type-Options: nosniff');

function out(array $d, int $code = 200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function page(string $title, string $html, int $code = 200): void {
    http_response_code($code); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'");
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title>'
       . '<style>body{font:16px/1.5 Arial,sans-serif;max-width:520px;margin:12vh auto;padding:0 20px;color:#1b1f27;background:#f6f7f9}@media(prefers-color-scheme:dark){body{background:#12151b;color:#e8ebf0}a{color:#8fb0ee}}button{font:inherit;padding:8px 16px;cursor:pointer}</style>'
       . '<h1>' . htmlspecialchars($title) . '</h1>' . $html;
    exit;
}
function client_ip(): string { return hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . cfg('secret')); }
function valid_watch(string $t, string $v): ?array {
    $v = trim($v);
    if ($t === 'slug' && preg_match('/^[a-z0-9-]{1,80}$/', $v)) return ['t' => 'slug', 'v' => $v];
    if ($t === 'kw') { $v = mb_strtolower(preg_replace('/\s+/u', ' ', $v)); if (mb_strlen($v) >= 2 && mb_strlen($v) <= 60 && !preg_match('/[\x00-\x1f<>]/u', $v)) return ['t' => 'kw', 'v' => $v]; }
    return null;
}
function add_watch(array &$s, array $w): bool {
    foreach ($s['watch'] as $x) if ($x['t'] === $w['t'] && $x['v'] === $w['v']) return true;
    if (count($s['watch']) >= (int)cfg('max_watch', 30)) return false;
    $s['watch'][] = $w; return true;
}

$action = $_GET['a'] ?? '';

// ---------- GET: bekräfta / logga in via länk i mejl ----------
if ($action === 'confirm' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $id = (string)($_GET['i'] ?? ''); $c = (string)($_GET['c'] ?? '');
    $token = with_db(function (array &$db) use ($id, $c) {
        if (!isset($db['subs'][$id]) || !preg_match('/^[a-f0-9]{32}$/', $c)) return null;
        $s = &$db['subs'][$id];
        $h = tok_hash($c);
        foreach ($s['ctoks'] ?? [] as $k => $ct) {
            if (hash_equals($ct['h'], $h) && $ct['exp'] > time()) {
                foreach ($ct['watch'] as $w) add_watch($s, $w);
                unset($s['ctoks'][$k]); $s['ctoks'] = array_values($s['ctoks']);
                $s['confirmed'] = true; $t = new_token($id);
                $s['toks'] = array_slice(array_merge($s['toks'] ?? [], [tok_hash($t)]), -5);
                return $t;
            }
        }
        return null;
    });
    if (!$token) page('Länken fungerar inte', '<p>Länken har gått ut eller redan använts. Gå tillbaka till sidan och be om en ny.</p><p><a href="' . htmlspecialchars((string)cfg('site_url')) . '">Till bevakningslistan</a></p>', 400);
    header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
    header('Location: ' . rtrim((string)cfg('site_url'), '#') . '#rm=' . $token, true, 302); exit;
}

// ---------- GET/POST: avregistrera via länk i mejl ----------
if ($action === 'unsub') {
    $id = (string)($_GET['i'] ?? ''); $u = (string)($_GET['u'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $id) || !hash_equals(unsub_sig($id), $u)) page('Ogiltig länk', '<p>Länken stämmer inte.</p>', 400);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        with_db(function (array &$db) use ($id) { unset($db['subs'][$id], $db['delivered'][$id]); });
        page('Avregistrerad', '<p>Din e-postadress och alla dina bevakningar är raderade. Du får inga fler mejl.</p>');
    }
    page('Avregistrera', '<p>Vill du sluta få påminnelser och radera din e-postadress?</p><form method="post"><button>Ja, avregistrera mig</button></form>');
}

// ---------- POST (JSON) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['error' => 'POST krävs'], 405);
$raw = file_get_contents('php://input', false, null, 0, 4096);
$in = json_decode((string)$raw, true);
if (!is_array($in)) out(['error' => 'Ogiltig begäran'], 400);
$a = (string)($in['a'] ?? '');

if ($a === 'subscribe') {
    if (!empty($in['website'])) out(['ok' => true]);                       // honeypot: bottar fyller i dolda fält
    $email = trim((string)($in['email'] ?? ''));
    if (!valid_email($email)) out(['error' => 'Ogiltig e-postadress'], 400);
    $watch = [];
    foreach ((array)($in['watch'] ?? []) as $w) { if (is_array($w) && ($x = valid_watch((string)($w['t'] ?? ''), (string)($w['v'] ?? '')))) $watch[] = $x; }
    $watch = array_slice($watch, 0, 5);
    $id = sub_id($email); $ip = client_ip(); $now = time(); $limited = false; $toSend = null;
    with_db(function (array &$db) use ($id, $email, $watch, $ip, $now, &$limited, &$toSend) {
        $db['rate'] = array_filter($db['rate'], fn($t) => $t > $now - 3600);
        $mine = array_filter($db['rate'], fn($t, $k) => str_starts_with($k, $ip . '#'), ARRAY_FILTER_USE_BOTH);
        if (count($mine) >= (int)cfg('ip_per_hour', 8)) { $limited = true; return; }
        $db['rate'][$ip . '#' . $now . bin2hex(random_bytes(2))] = $now;
        $s = &$db['subs'][$id];
        if (!isset($s)) $s = ['email' => $email, 'confirmed' => false, 'created' => $now, 'watch' => [], 'toks' => [], 'ctoks' => [], 'last_mail' => 0];
        if ($now - ($s['last_mail'] ?? 0) < 1800) return;                  // högst ett mejl per adress var 30:e minut
        $c = bin2hex(random_bytes(16));
        $s['ctoks'] = array_slice(array_merge($s['ctoks'] ?? [], [['h' => tok_hash($c), 'exp' => $now + 172800, 'watch' => $watch]]), -3);
        $s['last_mail'] = $now; $toSend = [$id, $c];
    });
    if ($limited) out(['error' => 'För många försök. Vänta en stund och försök igen.'], 429);
    if ($toSend) {
        [$sid, $c] = $toSend;
        $link = cfg('api_url') . '?a=confirm&i=' . $sid . '&c=' . $c;
        $body = "Hej!\n\nNågon (förhoppningsvis du) har bett om påminnelser från bevakningslistan för streamingpremiärer.\n\nKlicka här för att bekräfta din adress och aktivera bevakningen:\n$link\n\nLänken gäller i två dygn. Om du inte har bett om detta kan du ignorera mejlet, då händer ingenting och du får inga fler mejl.\n\n" . cfg('site_url') . "\n";
        try { mail_to($email, 'Bekräfta din bevakning', $body, null); }
        catch (Throwable $e) { error_log('remind: ' . $e->getMessage()); out(['error' => 'Mejlet kunde inte skickas just nu. Försök igen senare.'], 502); }
    }
    out(['ok' => true]);                                                   // samma svar oavsett om adressen redan finns
}

[$resp, $code] = with_db(function (array &$db) use ($in, $a) {
    $id = find_by_token($db, (string)($in['token'] ?? ''));
    if ($id === null) return [['error' => 'unauthorized'], 401];
    $s = &$db['subs'][$id];
    if ($a === 'me') { /* faller igenom till svaret */ }
    elseif ($a === 'watch') {
        $w = valid_watch((string)($in['t'] ?? ''), (string)($in['v'] ?? ''));
        if (!$w) return [['error' => 'Ogiltig bevakning'], 400];
        if (!add_watch($s, $w)) return [['error' => 'Du kan bevaka högst ' . (int)cfg('max_watch', 30) . ' titlar'], 400];
    } elseif ($a === 'unwatch') {
        $w = valid_watch((string)($in['t'] ?? ''), (string)($in['v'] ?? ''));
        if ($w) $s['watch'] = array_values(array_filter($s['watch'], fn($x) => !($x['t'] === $w['t'] && $x['v'] === $w['v'])));
    } elseif ($a === 'delete') {
        unset($s); unset($db['subs'][$id], $db['delivered'][$id]); return [['ok' => true], 200];
    } elseif ($a === 'logout') {
        $h = tok_hash((string)$in['token']); $s['toks'] = array_values(array_filter($s['toks'], fn($t) => !hash_equals($t, $h))); return [['ok' => true], 200];
    } else return [['error' => 'Okänd åtgärd'], 400];
    return [['ok' => true, 'email' => mask_email($s['email']), 'watch' => $s['watch']], 200];
});
out($resp, $code);
