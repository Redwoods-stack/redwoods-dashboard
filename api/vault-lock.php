<?php
// ============================================================================
// Passcode lock for an encrypted page. Included by a small index.php that sets
//   $VAULT_CFG = ['name' => ..., 'file' => path to the .enc file, 'share' => bool]
// The page is stored encrypted. The key and the passcode hash live only in the
// server database, never in this repository, so the page cannot be read from
// the page source, the network tab or the repository.
// A share link (share => true) has its own passcode and can be turned off or
// given an expiry date from the Projects page.
// ============================================================================
declare(strict_types=1);

if (!isset($VAULT_CFG) || !is_array($VAULT_CFG)) { http_response_code(404); exit; }
require_once __DIR__ . '/vault-db.php';
define('VAULT', (string)$VAULT_CFG['name']);
define('VAULT_FILE', (string)$VAULT_CFG['file']);
define('VAULT_SHARE', !empty($VAULT_CFG['share']));
const UNLOCK_HOURS = 12;      // how long one correct code keeps the report open in a browser
const IP_TRIES = 5;           // wrong codes allowed per address ...
const IP_WINDOW = 900;        // ... in 15 minutes
const ALL_TRIES = 30;         // wrong codes allowed from everyone together ...
const ALL_WINDOW = 3600;      // ... in an hour

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: SAMEORIGIN');

function fail_page(string $msg, int $code = 500): void {
  http_response_code($code);
  header('Content-Type: text/plain; charset=utf-8');
  echo $msg;
  exit;
}

$cfgPath = null;
foreach ([dirname(__DIR__, 2) . '/rwd-config.php', __DIR__ . '/config.php'] as $cand) {
  if (is_file($cand)) { $cfgPath = $cand; break; }
}
if ($cfgPath === null) fail_page('Not available yet.');
$config = require $cfgPath;
if (!is_array($config)) fail_page('Not available yet.');

// Same session as the rest of the site, so a signed-in owner is recognised here.
$lifetime = 60 * 60 * 24 * 30;
@ini_set('session.gc_maxlifetime', (string)$lifetime);
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params(['lifetime' => $lifetime, 'path' => '/', 'httponly' => true, 'secure' => $secure, 'samesite' => 'Lax']);
session_name('rwd_sid');
session_start();

try {
  $dsn = $config['db_dsn'] ?? "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4";
  $pdo = new PDO($dsn, $config['db_user'] ?? null, $config['db_pass'] ?? null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  vault_tables($pdo);
  $st = $pdo->prepare('SELECT k, pass_hash, updated FROM vault WHERE name = ?');
  $st->execute([VAULT]);
  $row = $st->fetch() ?: null;
  $opt = VAULT_SHARE ? vault_opt($pdo, VAULT) : ['enabled' => 1, 'expires' => 0];
} catch (Throwable $e) {
  fail_page('Not available right now.');
}

function good_code(string $c): bool { return (bool)preg_match('/^[A-Za-z0-9]{6,32}$/', $c); }
function client_ip(): string {
  foreach (explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) as $cand) {
    $cand = trim($cand);
    if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_IP)) return $cand;
  }
  $r = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  return filter_var($r, FILTER_VALIDATE_IP) ? $r : 'unknown';
}
// A named link (?for=Name) keeps its name through the passcode step.
$for = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($_GET['for'] ?? '')) ?? '');
$for = function_exists('mb_substr') ? mb_substr($for, 0, 60) : substr($for, 0, 60);
$self = './' . ($for !== '' ? '?for=' . rawurlencode($for) : '');
function back(): void { global $self; header('Location: ' . $self, true, 303); exit; }

$now = time();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$signedIn = !VAULT_SHARE && isset($_SESSION['uid']);
if (empty($_SESSION['vault_csrf'])) $_SESSION['vault_csrf'] = bin2hex(random_bytes(16));
$csrf = (string)$_SESSION['vault_csrf'];
$err = '';
$note = '';

// --- One-time setup, or a change proven by the storage key. JSON only. ---
if ($method === 'POST' && stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0) {
  header('Content-Type: application/json; charset=utf-8');
  $b = json_decode(file_get_contents('php://input') ?: '', true);
  $key = is_array($b) ? (string)($b['key'] ?? '') : '';
  $code = is_array($b) ? (string)($b['code'] ?? '') : '';
  if (!preg_match('/^[a-f0-9]{64}$/', $key) || !good_code($code)) { http_response_code(422); echo '{"error":"Bad input."}'; exit; }
  $hash = password_hash($code, PASSWORD_DEFAULT);
  try {
    if ($row === null) {
      $pdo->prepare('INSERT INTO vault (name, k, pass_hash, updated) VALUES (?, ?, ?, ?)')->execute([VAULT, $key, $hash, $now]);
    } elseif (hash_equals((string)$row['k'], $key)) {
      $pdo->prepare('UPDATE vault SET pass_hash = ?, updated = ? WHERE name = ?')->execute([$hash, $now, VAULT]);
    } else {
      sleep(1);
      http_response_code(403); echo '{"error":"Not allowed."}'; exit;
    }
  } catch (Throwable $e) { http_response_code(500); echo '{"error":"Could not save."}'; exit; }
  echo '{"ok":true}';
  exit;
}

// A share link that was turned off, or is past its date, opens for nobody.
$why = VAULT_SHARE ? vault_closed($opt, $now) : '';
$gone = $why !== '';
if ($gone) {
  unset($_SESSION['vault_' . VAULT]);
  require_once __DIR__ . '/vault-closed.php';
  vault_closed_page((string)($VAULT_CFG['title'] ?? 'Shared page'), $why, (int)$opt['expires'], VAULT, VAULT_TRACK_KEYS[VAULT] ?? '');
}

if ($method === 'POST' && !$gone) {
  $do = (string)($_POST['do'] ?? '');
  if (!hash_equals($csrf, (string)($_POST['t'] ?? ''))) {
    $err = 'This page was open too long. Please try again.';
  } elseif ($do === 'lock') {
    unset($_SESSION['vault_' . VAULT]);
    back();
  } elseif ($do === 'change') {
    $new = trim((string)($_POST['code'] ?? ''));
    if (!$signedIn) $err = 'Sign in to the site first.';
    elseif ($row === null) $err = 'The report is not set up yet.';
    elseif (!good_code($new)) $err = 'Use 6 to 32 letters or numbers for the new passcode.';
    else {
      try {
        $pdo->prepare('UPDATE vault SET pass_hash = ?, updated = ? WHERE name = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $now, VAULT]);
        $_SESSION['vault_note'] = 'Passcode changed. Everyone needs the new one from now on.';
        unset($_SESSION['vault_' . VAULT]);
        back();
      } catch (Throwable $e) { $err = 'Could not save the new passcode.'; }
    }
  } elseif ($do === 'unlock' && $row !== null) {
    $ip = hash('sha256', client_ip());
    try {
      $pdo->prepare('DELETE FROM vault_try WHERE ts < ?')->execute([$now - 86400]);
      $a = $pdo->prepare('SELECT COUNT(*) FROM vault_try WHERE name = ? AND ok = 0 AND ts > ?');
      $a->execute([VAULT, $now - ALL_WINDOW]);
      $allBad = (int)$a->fetchColumn();
      $i = $pdo->prepare('SELECT COUNT(*) FROM vault_try WHERE name = ? AND ok = 0 AND ip = ? AND ts > ?');
      $i->execute([VAULT, $ip, $now - IP_WINDOW]);
      $ipBad = (int)$i->fetchColumn();
    } catch (Throwable $e) { $allBad = ALL_TRIES; $ipBad = IP_TRIES; }
    if ($ipBad >= IP_TRIES) {
      $err = 'Too many wrong codes. Wait 15 minutes and try again.';
    } elseif ($allBad >= ALL_TRIES) {
      $err = 'Locked for now after too many wrong codes. Try again in an hour.';
    } else {
      $code = trim((string)($_POST['code'] ?? ''));
      $ok = good_code($code) && password_verify($code, (string)$row['pass_hash']);
      try { $pdo->prepare('INSERT INTO vault_try (name, ip, ts, ok) VALUES (?, ?, ?, ?)')->execute([VAULT, $ip, $now, $ok ? 1 : 0]); } catch (Throwable $e) {}
      if ($ok) {
        session_regenerate_id(true);
        $_SESSION['vault_' . VAULT] = ['until' => $now + UNLOCK_HOURS * 3600, 'ver' => (int)$row['updated']];
        back();
      }
      sleep(1);
      $err = 'That passcode is not right.';
    }
  }
}

if (isset($_SESSION['vault_note'])) { $note = (string)$_SESSION['vault_note']; unset($_SESSION['vault_note']); }

// --- Unlocked: decrypt and send the report ---
$u = $_SESSION['vault_' . VAULT] ?? null;
$open = !$gone && $row !== null && is_array($u) && ($u['until'] ?? 0) > $now && ($u['ver'] ?? -1) === (int)$row['updated'];
if ($open && $method === 'GET') {
  @ini_set('memory_limit', '256M');
  $raw = @file_get_contents(VAULT_FILE);
  $gz = false;
  if (is_string($raw) && strlen($raw) > 34 && substr($raw, 0, 6) === 'RWDV1:') {
    $gz = openssl_decrypt(substr($raw, 34), 'aes-256-gcm', hex2bin((string)$row['k']), OPENSSL_RAW_DATA, substr($raw, 6, 12), substr($raw, 18, 16));
  }
  unset($raw);
  if ($gz === false) fail_page('The report could not be opened. Please tell the owner.');
  header('Content-Type: text/html; charset=utf-8');
  if (stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
    @ini_set('zlib.output_compression', '0');
    header('Content-Encoding: gzip');
    header('Vary: Accept-Encoding');
    header('Content-Length: ' . strlen($gz));
    echo $gz;
  } else {
    echo gzdecode($gz);
  }
  exit;
}

// --- Locked: the passcode page ---
$h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
if ($gone) http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<title>Redwoods Group · Growth Report</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<link rel="icon" href="<?= VAULT_SHARE ? 'favicon.ico' : '/assets/favicon.ico' ?>" sizes="any">
<script>try{if(localStorage.getItem('rwd-theme')==='dark')document.documentElement.setAttribute('data-theme','dark')}catch(e){}</script>
<style>
:root{--bg:#F2EFEA;--ink:#161616;--ink-2:#3B3A37;--ink-3:#69655E;--line:#D9D4CB;--line-strong:#B9B3A8;--bad:#A23B2A}
:root[data-theme="dark"]{--bg:#121211;--ink:#F2EFEA;--ink-2:#CFCAC1;--ink-3:#8F8A82;--line:#2B2A27;--line-strong:#45433E;--bad:#E58B79}
*{box-sizing:border-box}
html,body{margin:0;min-height:100%;background:var(--bg);color:var(--ink);font-family:"Helvetica Neue",Helvetica,Arial,sans-serif;font-weight:500;-webkit-font-smoothing:antialiased}
.bar{display:flex;align-items:center;gap:12px;padding:16px 24px;border-bottom:1px solid var(--line)}
.bar img{width:34px;height:34px;display:block}
.bar img{filter:invert(1)}
:root[data-theme="dark"] .bar img{filter:none}
.bar a{color:var(--ink);text-decoration:none;font-size:17px;letter-spacing:-.01em}
.bar .sp{flex:1}
.bar .bk{font-size:14px;color:var(--ink-3)}
main{max-width:460px;margin:0 auto;padding:clamp(48px,14vh,140px) 24px 64px}
.eb{font-size:12.5px;color:var(--ink-3);letter-spacing:-.004em}
h1{margin:10px 0 0;font-size:clamp(34px,8vw,46px);line-height:1.02;font-weight:500;letter-spacing:-.035em}
.lede{margin:14px 0 0;font-size:15.5px;line-height:1.5;color:var(--ink-2)}
form{margin:34px 0 0}
label{display:block;font-size:12.5px;color:var(--ink-3)}
input[type=password],input[type=text]{display:block;width:100%;margin:8px 0 0;padding:10px 0;border:0;border-bottom:1px solid var(--ink);border-radius:0;background:none;color:var(--ink);font:inherit;font-size:22px;letter-spacing:.18em;outline:none}
input:focus{border-bottom-width:2px;padding-bottom:9px}
button{margin:22px 0 0;display:inline-flex;align-items:center;gap:10px;padding:0 0 6px;border:0;border-bottom:1px solid var(--ink);background:none;color:var(--ink);font:inherit;font-size:16px;cursor:pointer}
.msg{margin:16px 0 0;font-size:14px;color:var(--bad)}
.ok{margin:16px 0 0;font-size:14px;color:var(--ink-2)}
.own{margin:56px 0 0;padding:18px 0 0;border-top:1px solid var(--line)}
.own summary{cursor:pointer;font-size:13.5px;color:var(--ink-3);list-style:none}
.own summary::-webkit-details-marker{display:none}
.own form{margin:18px 0 0}
.own input{font-size:18px;letter-spacing:.08em}
.cap{margin:12px 0 0;font-size:12.5px;line-height:1.5;color:var(--ink-3)}
</style></head>
<body>
<?php if (VAULT_SHARE): ?>
<div class="bar"><img src="mark.png" alt=""><a>Redwoods Solutions</a></div>
<?php else: ?>
<div class="bar"><a href="/projects/"><img src="/assets/mark.png" alt=""></a><a href="/projects/">Redwoods Solutions</a><span class="sp"></span><a class="bk" href="/projects/">Projects</a></div>
<?php endif; ?>
<main>
  <div class="eb">Redwoods Digital Growth Group · Confidential</div>
  <h1>Growth Report 2025–2026</h1>
<?php if ($gone): ?>
  <p class="lede">This link is no longer available. Please ask the person who sent it for a new one.</p>
<?php elseif ($row === null): ?>
  <p class="lede">This report is not available yet.</p>
<?php else: ?>
  <p class="lede">Enter the passcode to open the report.</p>
  <form method="post" action="<?= $h($self) ?>" autocomplete="off">
    <input type="hidden" name="do" value="unlock"><input type="hidden" name="t" value="<?= $h($csrf) ?>">
    <label for="code">Passcode</label>
    <input id="code" name="code" type="password" inputmode="<?= VAULT_SHARE ? 'text' : 'numeric' ?>" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="32" required autofocus>
    <?php if ($err !== ''): ?><p class="msg" role="alert"><?= $h($err) ?></p><?php endif; ?>
    <?php if ($note !== ''): ?><p class="ok" role="status"><?= $h($note) ?></p><?php endif; ?>
    <button type="submit">Open report <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
  </form>
  <?php if ($signedIn): ?>
  <details class="own"><summary>Signed in as <?= $h((string)($_SESSION['uname'] ?? '')) ?> · Change passcode</summary>
    <form method="post" action="<?= $h($self) ?>" autocomplete="off">
      <input type="hidden" name="do" value="change"><input type="hidden" name="t" value="<?= $h($csrf) ?>">
      <label for="ncode">New passcode</label>
      <input id="ncode" name="code" type="text" inputmode="text" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="32" required>
      <button type="submit">Save new passcode</button>
      <p class="cap">6 to 32 letters or numbers. Anyone who has the report open will need the new passcode.</p>
    </form>
  </details>
  <?php endif; ?>
<?php endif; ?>
</main>
</body></html>
