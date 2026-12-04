<?php
/**
 * Backend for the Dr. Marcel de Roos website.
 * - Publications, article text and bookings are stored in SQLite (site.sqlite).
 *   On the first run it is filled from publications.json, articles/ and bookings.json.
 *
 * SETTINGS ------------------------------------------------------------
 * Passcode: set the ADMIN_PASSCODE environment variable, or paste a hash below, generated with
 *   php -r "echo password_hash('YOUR-NEW-PASSCODE', PASSWORD_DEFAULT);"
 * With neither set, Admin is locked. Never commit real secrets to a public repository.
 */
const PASSCODE_HASH = '';
const NOTIFY_EMAIL  = 'marcel.deroos@yahoo.com';   // new booking alerts go here ('' to disable)
const FROM_EMAIL    = 'no-reply@marcelderoos.com';  // use an address on your own domain
/* Optional: block times that are busy in Google Calendar.
   Google Calendar > Settings > (your calendar) > "Secret address in iCal format". Paste it here. */
define('GCAL_ICS_URL', getenv('GCAL_ICS_URL') ?: '');   // private link: set it as an environment variable

const TZ          = 'Asia/Colombo';
const WORK_DAYS   = [2, 3, 4, 5, 6];   // 0=Sun ... 6=Sat  (Tue to Sat)
const FIRST_HOUR  = 8;                 // first session starts 08:00
const LAST_HOUR   = 18;                // last session starts 18:00 (ends 19:00)
const MIN_NOTICE_HOURS = 24;
const MAX_DAYS_AHEAD   = 42;
// ---------------------------------------------------------------------

date_default_timezone_set(TZ);
const ICS_CACHE = __DIR__ . '/.gcal-cache.json';
/* Folder holding the database. The Docker image sets DATA_DIR=/data (mount a volume there). */
define('DATA_DIR', getenv('DATA_DIR') ?: __DIR__ . '/data');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($code, $data) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function clean($s, $max = 300) { return mb_substr(trim(strip_tags((string)$s)), 0, $max); }

/** Pasted plain text to safe HTML. Empty lines separate paragraphs (or single lines if there are none). */
function articleHtml($text) {
    $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
    $parts = preg_split(preg_match('/\n\s*\n/', $text) ? '/\n\s*\n/' : '/\n/', $text);
    $html = '';
    foreach ($parts as $p) if (trim($p) !== '') $html .= '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . "</p>\n";
    return $html;
}
function readJson($file) { return file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : []; }

/* ---------- Database ---------- */
function db() {
    static $db = null;
    if ($db) return $db;
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0750, true);
    if (DATA_DIR === __DIR__ . '/data' && !is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
    try {
        $db = new PDO('sqlite:' . DATA_DIR . '/site.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('BEGIN IMMEDIATE');   // one visitor at a time while setting up
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE name = 'publications'")->fetch()) setupDb($db);
        $db->exec('COMMIT');
    } catch (Exception $e) { error_log($e->getMessage()); out(500, ['error' => 'Storage unavailable']); }
    return $db;
}
/** Creates the tables and imports the JSON files. Files already in DATA_DIR (earlier deployments) win. */
function setupDb($db) {
    $db->exec('CREATE TABLE publications (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, outlet TEXT, year INTEGER, category TEXT, url TEXT, summary TEXT, sort INTEGER NOT NULL DEFAULT 0, body TEXT)');
    $db->exec('CREATE TABLE bookings (id TEXT PRIMARY KEY, slot TEXT NOT NULL, name TEXT, email TEXT, phone TEXT, mode TEXT, type TEXT, note TEXT, status TEXT NOT NULL, created TEXT)');
    $db->exec("CREATE UNIQUE INDEX one_booking_per_slot ON bookings (slot) WHERE status <> 'cancelled'");
    $src = is_file(DATA_DIR . '/publications.json') ? DATA_DIR : __DIR__;
    $pubs = readJson("$src/publications.json");
    if (!$pubs) throw new Exception('publications.json is missing or invalid');
    foreach ($pubs as $p) {
        $file = "$src/articles/" . (int)$p['id'] . '.html';
        insertRow($db, 'publications', ['id' => (int)$p['id'], 'title' => $p['title'], 'outlet' => $p['outlet'] ?? '', 'year' => $p['year'] ?? null,
            'category' => $p['category'] ?? '', 'url' => $p['url'] ?? '', 'summary' => $p['summary'] ?? '', 'sort' => (int)($p['order'] ?? 0),
            'body' => !empty($p['full']) && is_file($file) ? file_get_contents($file) : null]);
    }
    $old = is_file(DATA_DIR . '/bookings.json') ? DATA_DIR : __DIR__;
    foreach (readJson("$old/bookings.json") as $b) {
        $row = [];
        foreach (['id', 'slot', 'name', 'email', 'phone', 'mode', 'type', 'note', 'status', 'created'] as $k) $row[$k] = $b[$k] ?? '';
        insertRow($db, 'bookings', $row);
    }
}
function insertRow($db, $table, $row) {   // column names come from this file only
    $db->prepare("INSERT INTO $table (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
}
function query($sql, $args = []) { $q = db()->prepare($sql); $q->execute($args); return $q; }
function publications() {
    $rows = query('SELECT id, title, outlet, year, category, url, summary, sort, body IS NOT NULL AS hasBody FROM publications ORDER BY sort DESC')->fetchAll();
    return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'outlet' => $r['outlet'], 'year' => $r['year'] ? (int)$r['year'] : null,
        'category' => $r['category'], 'url' => $r['url'], 'summary' => $r['summary'], 'order' => (int)$r['sort'], 'full' => (bool)$r['hasBody']], $rows);
}
function bookings() { return query('SELECT * FROM bookings ORDER BY slot')->fetchAll(); }

/** Slot keys look like "2026-12-08T09:00" (Sri Lanka time). */
function isValidSlot($key) {
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}):00$/', $key, $m)) return false;
    $dt = DateTime::createFromFormat('Y-m-d H:i', $m[1] . ' ' . $m[2] . ':00');
    if (!$dt) return false;
    $h = (int)$m[2];
    if ($h < FIRST_HOUR || $h > LAST_HOUR) return false;
    if (!in_array((int)$dt->format('w'), WORK_DAYS, true)) return false;
    $now = new DateTime();
    $hoursAhead = ($dt->getTimestamp() - $now->getTimestamp()) / 3600;
    return $hoursAhead >= MIN_NOTICE_HOURS && $hoursAhead <= MAX_DAYS_AHEAD * 24;
}

/** Busy slots from Google Calendar (secret iCal URL), cached 5 minutes. */
function gcalBusy() {
    if (GCAL_ICS_URL === '') return [];
    if (file_exists(ICS_CACHE) && time() - filemtime(ICS_CACHE) < 300) return readJson(ICS_CACHE);
    $ics = @file_get_contents(GCAL_ICS_URL);
    if ($ics === false) return file_exists(ICS_CACHE) ? readJson(ICS_CACHE) : [];
    $ics = preg_replace("/\r?\n[ \t]/", '', $ics); // unfold lines
    $busy = [];
    $limit = (new DateTime())->modify('+' . (MAX_DAYS_AHEAD + 1) . ' days');
    $today = (new DateTime())->setTime(0, 0);
    preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', $ics, $events);
    foreach ($events[1] as $ev) {
        if (preg_match('/^TRANSP:TRANSPARENT/m', $ev) || preg_match('/^STATUS:CANCELLED/m', $ev)) continue;
        $s = icsDate($ev, 'DTSTART'); $e = icsDate($ev, 'DTEND');
        if (!$s) continue;
        if (!$e) { $e = clone $s; $e->modify('+1 hour'); }
        if ($e < $today || $s > $limit) continue;
        $cur = clone $s; $cur->setTime((int)$cur->format('H'), 0);
        while ($cur < $e) { $busy[$cur->format('Y-m-d\TH:00')] = 1; $cur->modify('+1 hour'); }
    }
    $busy = array_keys($busy);
    file_put_contents(ICS_CACHE, json_encode($busy));
    return $busy;
}
function icsDate($ev, $prop) {
    if (!preg_match('/^' . $prop . '([^:\r\n]*):([0-9TZ]+)/m', $ev, $m)) return null;
    $params = $m[1]; $v = $m[2];
    if (strlen($v) === 8) return DateTime::createFromFormat('Ymd His', $v . ' 000000'); // all-day
    $tz = new DateTimeZone(TZ);
    if (substr($v, -1) === 'Z') { $d = DateTime::createFromFormat('Ymd\THis\Z', $v, new DateTimeZone('UTC')); return $d ? $d->setTimezone($tz) : null; }
    if (preg_match('/TZID=([^;:]+)/', $params, $t)) { try { $tz2 = new DateTimeZone($t[1]); } catch (Exception $x) { $tz2 = $tz; } $d = DateTime::createFromFormat('Ymd\THis', $v, $tz2); return $d ? $d->setTimezone($tz) : null; }
    return DateTime::createFromFormat('Ymd\THis', $v, $tz);
}

function takenSlots() {
    $taken = query("SELECT slot FROM bookings WHERE status <> 'cancelled'")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_unique(array_merge($taken, gcalBusy())));
}

/* ---------- GET ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $r = $_GET['r'] ?? 'pubs';
    if ($r === 'slots') out(200, ['booked' => takenSlots()]);   // no personal data exposed
    if ($r === 'article') {
        $body = query('SELECT body FROM publications WHERE id = ?', [(int)($_GET['id'] ?? 0)])->fetchColumn();
        if (!$body) out(404, ['error' => 'Article not found']);
        header('Content-Type: text/html; charset=utf-8'); echo $body; exit;
    }
    out(200, publications());
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) out(400, ['error' => 'Invalid request']);
$action = $in['action'] ?? '';

/* ---------- Public: make a booking ---------- */
if ($action === 'book') {
    if (!empty($in['website'])) out(200, ['ok' => true]); // honeypot
    $slot  = (string)($in['slot'] ?? '');
    $name  = clean($in['name'] ?? '', 100);
    $email = filter_var(trim($in['email'] ?? ''), FILTER_VALIDATE_EMAIL);
    $phone = clean($in['phone'] ?? '', 30);
    $mode  = in_array($in['mode'] ?? '', ['In person', 'Online video', 'Phone'], true) ? $in['mode'] : 'In person';
    $type  = clean($in['type'] ?? 'Individual', 40);
    $note  = clean($in['note'] ?? '', 800);
    if (!isValidSlot($slot)) out(422, ['error' => 'This time is no longer available. Please choose another slot.']);
    if ($name === '' || !$email || $phone === '') out(422, ['error' => 'Please fill in your name, email and phone number.']);

    if (in_array($slot, gcalBusy(), true)) out(409, ['error' => 'Sorry, this slot is not available. Please choose another time.']);
    db()->exec('BEGIN IMMEDIATE');
    if (query("SELECT 1 FROM bookings WHERE slot = ? AND status <> 'cancelled'", [$slot])->fetch()) out(409, ['error' => 'Sorry, this slot was just booked. Please choose another time.']);
    $recent = 0;
    foreach (query("SELECT created FROM bookings WHERE email = ? AND status <> 'cancelled'", [$email])->fetchAll() as $b) if (strtotime($b['created']) > time() - 86400) $recent++;
    if ($recent >= 3) out(429, ['error' => 'Too many requests. Please call to book.']);

    insertRow(db(), 'bookings', ['id' => bin2hex(random_bytes(6)), 'slot' => $slot, 'name' => $name, 'email' => $email, 'phone' => $phone,
        'mode' => $mode, 'type' => $type, 'note' => $note, 'status' => 'pending', 'created' => date('c')]);
    db()->exec('COMMIT');

    if (NOTIFY_EMAIL !== '') {
        $when = DateTime::createFromFormat('Y-m-d\TH:i', $slot)->format('l j F Y, H:i');
        $body = "New appointment request\n\nWhen: $when (Sri Lanka time)\nName: $name\nEmail: $email\nPhone: $phone\nSession: $type, $mode\n\nNote:\n$note\n";
        @mail(NOTIFY_EMAIL, "New booking request: $when", $body, "From: " . FROM_EMAIL . "\r\nReply-To: $email");
        @mail($email, "Your appointment request with Dr. Marcel de Roos",
            "Dear $name,\n\nThank you for your request for $when (Sri Lanka time).\nDr. de Roos will contact you to confirm.\n\nCancellations need at least 24 hours' notice.\n\n29 Chapel Road, Nugegoda\n+94 77 231 0869",
            "From: " . FROM_EMAIL . "\r\nReply-To: " . NOTIFY_EMAIL);
    }
    out(200, ['ok' => true, 'slot' => $slot]);
}

/* ---------- Admin (passcode) ---------- */
usleep(400000);
$given = (string)($in['passcode'] ?? '');
$envPass = (string)getenv('ADMIN_PASSCODE');   // set on the server; overrides PASSCODE_HASH
$ok = $envPass !== '' ? hash_equals($envPass, $given) : password_verify($given, PASSCODE_HASH);
if (!$ok) out(401, ['error' => 'Incorrect passcode']);
if ($action === 'verify') out(200, ['ok' => true]);

if ($action === 'bookings') out(200, ['bookings' => bookings()]);
if ($action === 'booking_status') {
    $status = in_array($in['status'] ?? '', ['pending', 'confirmed', 'cancelled'], true) ? $in['status'] : null;
    if (!$status) out(422, ['error' => 'Invalid status']);
    try { query('UPDATE bookings SET status = ? WHERE id = ?', [$status, (string)($in['id'] ?? '')]); }
    catch (PDOException $e) { out(409, ['error' => 'That time already has another booking.']); }
    out(200, ['ok' => true, 'bookings' => bookings()]);
}
if ($action === 'block') { // block a slot without a client (e.g. personal time)
    $slot = (string)($in['slot'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:00$/', $slot)) out(422, ['error' => 'Invalid slot']);
    try { insertRow(db(), 'bookings', ['id' => bin2hex(random_bytes(6)), 'slot' => $slot, 'name' => 'Blocked', 'email' => '', 'phone' => '', 'mode' => '', 'type' => 'Blocked', 'note' => '', 'status' => 'confirmed', 'created' => date('c')]); }
    catch (PDOException $e) { out(409, ['error' => 'That time is already booked.']); }
    out(200, ['ok' => true, 'bookings' => bookings()]);
}

if ($action === 'add') {
    $p = $in['publication'] ?? [];
    $title = clean($p['title'] ?? '');
    if ($title === '') out(422, ['error' => 'Title is required']);
    $url = trim((string)($p['url'] ?? ''));
    if ($url !== '' && !preg_match('#^https?://#i', $url)) $url = '';
    $body = trim((string)($p['body'] ?? ''));
    if (mb_strlen($body) > 100000) out(422, ['error' => 'The article text is too long']);
    $year = (int)($p['year'] ?? 0);
    db()->exec('BEGIN IMMEDIATE');
    insertRow(db(), 'publications', ['title' => $title, 'outlet' => clean($p['outlet'] ?? '', 120), 'year' => $year > 1900 ? $year : null,
        'category' => clean($p['category'] ?? 'Psychology in general', 80), 'url' => clean($url, 500), 'summary' => clean($p['summary'] ?? '', 600),
        'sort' => (int)query('SELECT COALESCE(MAX(sort), 0) + 1 FROM publications')->fetchColumn(), 'body' => $body !== '' ? articleHtml($body) : null]);
    db()->exec('COMMIT');
    out(200, ['ok' => true, 'publications' => publications()]);
}
if ($action === 'delete') {
    query('DELETE FROM publications WHERE id = ?', [(int)($in['id'] ?? 0)]);
    out(200, ['ok' => true, 'publications' => publications()]);
}
out(400, ['error' => 'Unknown action']);
