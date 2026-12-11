<?php
declare(strict_types=1);
// Körs av cron (php notify.php) eller via https://.../notify.php?key=<secret>. Skickar mejl bara när något har ändrats.
require __DIR__ . '/lib.php';
need_config();
$cli = PHP_SAPI === 'cli';
if (!$cli) { header('Content-Type: text/plain; charset=utf-8'); if (!hash_equals((string)cfg('secret'), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('nej'); } }
function say(string $s): void { echo $s . "\n"; }

function fetch_list(): array {
    $url = (string)cfg('watchlist_url'); $raw = false;
    if (function_exists('curl_init') && !str_starts_with($url, '/')) { $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'watchlist-remind/1']); $raw = curl_exec($c); curl_close($c); }
    if ($raw === false || $raw === '') $raw = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'watchlist-remind/1']]));
    $j = json_decode((string)$raw, true);
    if (!is_array($j) || !isset($j['shows']) || !is_array($j['shows']) || count($j['shows']) < 5) throw new RuntimeException('Kunde inte läsa watchlist.json');
    $o = [];
    foreach ($j['shows'] as $s) if (!empty($s['slug'])) $o[$s['slug']] = ['title' => (string)$s['title'], 'service' => (string)($s['service'] ?? ''), 'date' => $s['date'] ?? null, 'dateLabel' => (string)($s['dateLabel'] ?? ''), 'status' => (string)($s['status'] ?? '')];
    return $o;
}
function line(array $e): string { return $e['title'] . ' (' . $e['service'] . ') – ' . sv_date($e['dateLabel']) . ($e['status'] && $e['status'] !== 'Streaming' ? ', ' . mb_strtolower(sv_status($e['status'])) : ''); }

try { $cur = fetch_list(); } catch (Throwable $e) { say('FEL: ' . $e->getMessage()); exit(1); }
$today = (new DateTime('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
$result = with_db(function (array &$db) use ($cur, $today) {
    $now = time(); $failed = false; $mails = 0; $events = [];
    $prev = $db['snapshot'];
    if ($prev === null) { $db['snapshot'] = $cur; return 'Första körningen: sparade utgångsläge, inga mejl.'; }
    foreach ($cur as $slug => $e) {
        if (!isset($prev[$slug])) { $events[] = ['slug' => $slug, 'e' => $e, 'kind' => 'new', 'text' => 'Ny på listan: ' . line($e)]; continue; }
        $p = $prev[$slug]; $ch = [];
        if ($p['title'] !== $e['title']) $ch[] = 'titel: ' . $p['title'] . ' → ' . $e['title'];
        if ($p['dateLabel'] !== $e['dateLabel']) $ch[] = 'datum: ' . sv_date($p['dateLabel']) . ' → ' . sv_date($e['dateLabel']);
        if ($p['status'] !== $e['status']) $ch[] = 'status: ' . sv_status($p['status']) . ' → ' . sv_status($e['status']);
        if ($p['service'] !== $e['service']) $ch[] = 'tjänst: ' . $p['service'] . ' → ' . $e['service'];
        if ($ch) $events[] = ['slug' => $slug, 'e' => $e, 'kind' => 'chg', 'text' => 'Ändrat: ' . $e['title'] . ' (' . $e['service'] . ') – ' . implode('; ', $ch), 'sig' => implode('|', $ch)];
    }
    foreach ($cur as $slug => $e) if ($e['date'] === $today) $events[] = ['slug' => $slug, 'e' => $e, 'kind' => 'today', 'text' => 'Premiär idag: ' . $e['title'] . ' på ' . $e['service']];
    foreach ($events as &$ev) $ev['key'] = substr(sha1($ev['kind'] . '|' . $ev['slug'] . '|' . ($ev['sig'] ?? '') . '|' . ($ev['kind'] === 'new' || $ev['kind'] === 'today' ? ($ev['e']['date'] ?? '') : '')), 0, 16);
    unset($ev);
    foreach ($db['subs'] as $id => &$s) {
        if (empty($s['confirmed']) || !$s['watch']) continue;
        $mine = [];
        foreach ($events as $ev) {
            if (in_array($ev['key'], $db['delivered'][$id] ?? [], true)) continue;
            foreach ($s['watch'] as $w) {
                if (($w['t'] === 'slug' && $w['v'] === $ev['slug']) || ($w['t'] === 'kw' && mb_stripos($ev['e']['title'], $w['v']) !== false)) { $mine[] = $ev; break; }
            }
        }
        if (!$mine) continue;
        $subject = count($mine) === 1 ? ($mine[0]['kind'] === 'today' ? 'Premiär idag: ' . $mine[0]['e']['title'] : $mine[0]['e']['title'] . ': uppdatering') : count($mine) . ' uppdateringar i din bevakning';
        $body = "Hej!\n\nDet här har hänt med titlar du bevakar:\n\n" . implode("\n", array_map(fn($m) => '• ' . $m['text'], $mine)) . "\n\nTill listan: " . cfg('site_url') . "\n\n—\nDu får det här för att du bett om påminnelser. Avregistrera dig och radera din adress:\n" . unsub_url($id) . "\n";
        try { mail_to($s['email'], $subject, $body, $id); $mails++; $d = array_merge($db['delivered'][$id] ?? [], array_column($mine, 'key')); $db['delivered'][$id] = array_slice($d, -300); }
        catch (Throwable $e) { $failed = true; error_log('remind: ' . $e->getMessage()); echo 'Mejlfel till ' . mask_email($s['email']) . ': ' . $e->getMessage() . "\n"; }
    }
    unset($s);
    // Städning: obekräftade adresser efter 3 dygn, utgångna länkar, gamla räknare
    foreach ($db['subs'] as $id => &$s) {
        $s['ctoks'] = array_values(array_filter($s['ctoks'] ?? [], fn($c) => $c['exp'] > $now));
        if (empty($s['confirmed']) && !$s['ctoks'] && $now - ($s['created'] ?? 0) > 259200) unset($db['subs'][$id]);
    }
    unset($s);
    $db['rate'] = array_filter($db['rate'], fn($t) => $t > $now - 3600);
    if (!$failed) $db['snapshot'] = $cur;                                  // vid fel behålls utgångsläget så att nästa körning försöker igen
    return count($events) . ' händelser, ' . $mails . ' mejl skickade' . ($failed ? ', FEL på minst ett mejl (försöker igen nästa körning)' : '') . '.';
});
say($result);
