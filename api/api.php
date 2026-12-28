<?php
// ============================================================================
// Redwoods dashboard — cloud sync API (single router)
// Per-user accounts; saves each user's dashboard state per project.
// Endpoints (via ?action=):  register | login | logout | me | load | save | share_log | vault_get | vault_set
// ============================================================================
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

// --- Load server-side config (DB creds + signup code). Never committed to git. ---
// Preferred location is ABOVE public_html so the Git deploy (clean checkout) can
// never delete it and the web server can never serve it. Falls back to /api/config.php.
$cfgCandidates = [
  dirname(__DIR__, 2) . '/rwd-config.php',  // e.g. domains/<site>/rwd-config.php  (deploy-safe)
  __DIR__ . '/config.php',                  // inside /api (convenient, but wiped on each deploy)
];
$cfgPath = null;
foreach ($cfgCandidates as $cand) { if (is_file($cand)) { $cfgPath = $cand; break; } }
if ($cfgPath === null) {
  http_response_code(500);
  echo json_encode(['error' => 'API not configured yet (missing config).']);
  exit;
}
$config = require $cfgPath;
if (!is_array($config)) {
  http_response_code(500);
  echo json_encode(['error' => 'Invalid server configuration.']);
  exit;
}

// --- Lightweight CSRF guard: require a custom header.
// Browsers forbid setting custom headers on cross-origin requests without CORS,
// so a simple HTML form on another site cannot forge these calls. ---
if (($_SERVER['HTTP_X_RWD'] ?? '') !== '1') {
  http_response_code(400);
  echo json_encode(['error' => 'Bad request.']);
  exit;
}

// --- Harden the session cookie, then start the session ---
// Keep users signed in ~30 days (so closing the browser doesn't log them out).
$lifetime = 60 * 60 * 24 * 30;
@ini_set('session.gc_maxlifetime', (string)$lifetime);
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params([
  'lifetime' => $lifetime,
  'path'     => '/',
  'httponly' => true,
  'secure'   => $secure,
  'samesite' => 'Lax',
]);
session_name('rwd_sid');
session_start();

// --- Helpers ---
function out($data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data);
  exit;
}
function body(): array {
  $raw = file_get_contents('php://input');
  $j = json_decode($raw ?: '', true);
  return is_array($j) ? $j : [];
}
function db(array $c): PDO {
  $dsn = $c['db_dsn'] ?? "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4";
  return new PDO($dsn, $c['db_user'] ?? null, $c['db_pass'] ?? null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
  ]);
}
function cleanProject($p): string {
  return preg_replace('/[^a-z0-9]/', '', strtolower((string)$p));
}

try {
  $pdo = db($config);
} catch (Throwable $e) {
  out(['error' => 'Database connection failed.'], 500);
}

$action = $_GET['action'] ?? '';

switch ($action) {

  case 'register': {
    $b    = body();
    $u    = trim((string)($b['username'] ?? ''));
    $p    = (string)($b['password'] ?? '');
    $code = (string)($b['code'] ?? '');
    if (!hash_equals((string)$config['signup_code'], $code)) {
      out(['error' => 'Invalid signup code.'], 403);
    }
    if (strlen($u) < 3 || strlen($u) > 40 || !preg_match('/^[A-Za-z0-9_.\-]+$/', $u)) {
      out(['error' => 'Username must be 3–40 chars: letters, numbers, _ . -'], 422);
    }
    if (strlen($p) < 8) {
      out(['error' => 'Password must be at least 8 characters.'], 422);
    }
    $hash = password_hash($p, PASSWORD_DEFAULT);
    try {
      $st = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)');
      $st->execute([$u, $hash]);
    } catch (PDOException $e) {
      if ($e->getCode() === '23000') out(['error' => 'That username is already taken.'], 409);
      out(['error' => 'Could not create account.'], 500);
    }
    session_regenerate_id(true);
    $_SESSION['uid']   = (int)$pdo->lastInsertId();
    $_SESSION['uname'] = $u;
    out(['ok' => true, 'username' => $u]);
  }

  case 'login': {
    $b = body();
    $u = trim((string)($b['username'] ?? ''));
    $p = (string)($b['password'] ?? '');
    $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
    $st->execute([$u]);
    $row = $st->fetch();
    if (!$row || !password_verify($p, $row['password_hash'])) {
      usleep(400000); // slow down brute-force a little
      out(['error' => 'Wrong username or password.'], 401);
    }
    session_regenerate_id(true);
    $_SESSION['uid']   = (int)$row['id'];
    $_SESSION['uname'] = $u;
    out(['ok' => true, 'username' => $u]);
  }

  case 'logout': {
    $_SESSION = [];
    session_destroy();
    out(['ok' => true]);
  }

  case 'me': {
    out(['loggedIn' => isset($_SESSION['uid']), 'username' => $_SESSION['uname'] ?? null]);
  }

  case 'load': {
    if (!isset($_SESSION['uid'])) out(['error' => 'Not logged in.'], 401);
    $proj = cleanProject($_GET['project'] ?? '');
    if ($proj === '') out(['error' => 'Bad project.'], 422);
    $st = $pdo->prepare('SELECT data FROM states WHERE user_id = ? AND project = ?');
    $st->execute([$_SESSION['uid'], $proj]);
    $row = $st->fetch();
    out(['ok' => true, 'data' => $row ? json_decode($row['data'], true) : null]);
  }

  case 'save': {
    if (!isset($_SESSION['uid'])) out(['error' => 'Not logged in.'], 401);
    $b    = body();
    $proj = cleanProject($b['project'] ?? '');
    if ($proj === '') out(['error' => 'Bad project.'], 422);
    $data = json_encode($b['data'] ?? []);
    if ($data === false) out(['error' => 'Invalid data.'], 422);
    if (strlen($data) > 200000) out(['error' => 'Payload too large.'], 413);
    $st = $pdo->prepare(
      'INSERT INTO states (user_id, project, data) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = CURRENT_TIMESTAMP'
    );
    $st->execute([$_SESSION['uid'], $proj, $data]);
    out(['ok' => true]);
  }

  // Share link activity (written by track.php). Signed-in users only.
  case 'share_log': {
    if (!isset($_SESSION['uid'])) out(['error' => 'Not logged in.'], 401);
    $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
    try {
      $st = $pdo->prepare(
        'SELECT ts, link, event, page, visitor, label, ip, ua, ref FROM share_events
         WHERE ts > ? ORDER BY id DESC LIMIT 2000'
      );
      $st->execute([gmdate('Y-m-d H:i:s', time() - $days * 86400)]);
      $rows = $st->fetchAll();
    } catch (Throwable $e) {
      $rows = [];   // nobody has opened the link yet, so the table does not exist
    }
    foreach ($rows as &$r) { $r['ts'] = str_replace(' ', 'T', (string)$r['ts']) . 'Z'; }
    unset($r);

    // Approximate location for each visitor address. Looked up once per address through an
    // outside service (FreeIPAPI, no key), then kept in ip_geo so the same address is never sent twice.
    // A few addresses per request, to stay inside the service's free limit; the page asks again for the rest.
    $geo = []; $pending = 0;
    try {
      $ips = [];
      foreach ($rows as $r) {
        $ip = (string)($r['ip'] ?? '');
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) $ips[$ip] = true;
      }
      $ips = array_slice(array_keys($ips), 0, 400);
      if ($ips) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ip_geo (ip VARCHAR(45) NOT NULL PRIMARY KEY, city VARCHAR(80) NOT NULL DEFAULT '',
          region VARCHAR(80) NOT NULL DEFAULT '', country VARCHAR(80) NOT NULL DEFAULT '', isp VARCHAR(120) NOT NULL DEFAULT '', ts VARCHAR(19) NOT NULL DEFAULT '')");
        $known = [];
        foreach (array_chunk($ips, 100) as $chunk) {
          $st = $pdo->prepare('SELECT ip, city, region, country, isp, ts FROM ip_geo WHERE ip IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
          $st->execute($chunk);
          foreach ($st->fetchAll() as $g) $known[$g['ip']] = $g;
        }
        $retryBefore = gmdate('Y-m-d H:i:s', time() - 86400);   // a failed lookup is tried again after a day
        $todo = [];
        foreach ($ips as $ip) {
          $g = $known[$ip] ?? null;
          if ($g && ($g['country'] !== '' || $g['ts'] > $retryBefore)) { if ($g['country'] !== '') $geo[$ip] = ['city' => $g['city'], 'region' => $g['region'], 'country' => $g['country'], 'isp' => $g['isp']]; }
          else $todo[] = $ip;
        }
        $pending = max(0, count($todo) - 8);
        $clip = function ($v, int $n): string { $v = is_string($v) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $v) ?? '') : ''; return function_exists('mb_substr') ? mb_substr($v, 0, $n) : substr($v, 0, $n); };
        $deadline = microtime(true) + 6.0;
        foreach (array_slice($todo, 0, 8) as $ip) {
          if (microtime(true) > $deadline) { $pending++; continue; }
          $url = 'https://free.freeipapi.com/api/v1/json/' . rawurlencode($ip);
          $raw = false;
          if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'geo-lookup/1.0']);
            $raw = curl_exec($ch);
            if ((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) $raw = false;
            curl_close($ch);
          } else {
            $raw = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 3, 'user_agent' => 'geo-lookup/1.0']]));
          }
          $j = is_string($raw) ? json_decode($raw, true) : null;
          $g = ['city' => '', 'region' => '', 'country' => '', 'isp' => ''];
          if (is_array($j) && !empty($j['countryName']) && $j['countryName'] !== '-') {
            $g = ['city' => $clip($j['cityName'] ?? '', 80), 'region' => $clip($j['regionName'] ?? '', 80), 'country' => $clip($j['countryName'], 80), 'isp' => $clip($j['asnOrganization'] ?? '', 120)];
            foreach ($g as $k => $v) { if ($v === '-') $g[$k] = ''; }
            $geo[$ip] = $g;
          }
          $st = $pdo->prepare('REPLACE INTO ip_geo (ip, city, region, country, isp, ts) VALUES (?, ?, ?, ?, ?, ?)');
          $st->execute([$ip, $g['city'], $g['region'], $g['country'], $g['isp'], gmdate('Y-m-d H:i:s')]);
        }
      }
    } catch (Throwable $e) {
      // Location is an extra: the log is returned without it.
    }
    out(['ok' => true, 'days' => $days, 'now' => gmdate('Y-m-d\TH:i:s\Z'), 'events' => $rows, 'geo' => (object)$geo, 'geo_pending' => $pending]);
  }

  // Share links with a passcode (see vault-lock.php): read and change the link settings. Signed-in users only.
  case 'vault_get':
  case 'vault_set': {
    if (!isset($_SESSION['uid'])) out(['error' => 'Not logged in.'], 401);
    require_once __DIR__ . '/vault-db.php';
    $b = $action === 'vault_set' ? body() : [];
    $name = (string)($action === 'vault_set' ? ($b['name'] ?? '') : ($_GET['name'] ?? ''));
    if (!in_array($name, VAULT_SHARE_LINKS, true)) out(['error' => 'Unknown link.'], 404);
    $code = null;
    try {
      vault_tables($pdo);
      $plain = isset(VAULT_PLAIN_LINKS[$name]);   // no passcode: only on/off and expiry
      $row = null;
      if (!$plain) {
        $st = $pdo->prepare('SELECT updated FROM vault WHERE name = ?');
        $st->execute([$name]);
        $row = $st->fetch() ?: null;
      }
      $opt = vault_opt($pdo, $name);
      if ($action === 'vault_set') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['error' => 'Bad request.'], 405);
        if (!$plain && $row === null) out(['error' => 'This link is not set up yet.'], 409);
        if (array_key_exists('enabled', $b)) $opt['enabled'] = $b['enabled'] ? 1 : 0;
        if (array_key_exists('expires', $b)) {
          $d = (string)$b['expires'];
          if ($d === '') $opt['expires'] = 0;
          elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && ($t = strtotime($d . ' 23:59:59 +07:00')) !== false) $opt['expires'] = (int)$t;   // end of that day, Jakarta time
          else out(['error' => 'That date is not valid.'], 422);
        }
        if (array_key_exists('enabled', $b) || array_key_exists('expires', $b)) vault_opt_save($pdo, $name, $opt);
        if (!$plain && !empty($b['newcode'])) {
          $code = vault_code();
          $row['updated'] = time();
          $pdo->prepare('UPDATE vault SET pass_hash = ?, updated = ? WHERE name = ?')->execute([password_hash($code, PASSWORD_DEFAULT), $row['updated'], $name]);
        }
      }
    } catch (Throwable $e) {
      out(['error' => 'Could not read or save the link settings.'], 500);
    }
    $res = [
      'ok' => true, 'name' => $name, 'ready' => $plain || $row !== null, 'passcode' => !$plain,
      'enabled' => (bool)$opt['enabled'],
      'expires' => $opt['expires'] > 0 ? gmdate('Y-m-d', $opt['expires'] + 7 * 3600) : '',
      'expired' => $opt['expires'] > 0 && time() > $opt['expires'],
      'code_set' => $row !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$row['updated']) : null,
    ];
    if ($code !== null) $res['code'] = $code;   // shown once; only its hash is stored
    out($res);
  }

  default:
    out(['error' => 'Unknown action.'], 404);
}
