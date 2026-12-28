<?php
// ============================================================================
// Redwoods — share link activity: public write endpoint.
// The shared dashboard (share.redwoods.solutions) posts one row per open and
// per page viewed. Reading the log needs a signed-in session: see
// api.php?action=share_log. Reached on the share host through /t.php.
// ============================================================================
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function t_out($data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') t_out(['error' => 'Bad request.'], 405);
// Same custom-header guard as api.php: a plain form on another site cannot send it.
if (($_SERVER['HTTP_X_RWD'] ?? '') !== '1') t_out(['error' => 'Bad request.'], 400);

$cfgPath = null;
foreach ([dirname(__DIR__, 2) . '/rwd-config.php', __DIR__ . '/config.php'] as $cand) {
  if (is_file($cand)) { $cfgPath = $cand; break; }
}
if ($cfgPath === null) t_out(['error' => 'Not configured.'], 500);
$config = require $cfgPath;
if (!is_array($config)) t_out(['error' => 'Not configured.'], 500);

$raw = file_get_contents('php://input', false, null, 0, 4000);
$b = json_decode($raw ?: '', true);
if (!is_array($b)) t_out(['error' => 'Bad request.'], 400);

function t_str($v, int $max): string {
  $s = is_string($v) ? $v : '';
  $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
  $s = trim($s);
  return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}

$link    = t_str($b['link'] ?? '', 40);
$event   = t_str($b['event'] ?? '', 12);
$page    = t_str($b['page'] ?? '', 40);
$visitor = t_str($b['vid'] ?? '', 24);
$label   = t_str($b['label'] ?? '', 60);
$ref     = t_str($b['ref'] ?? '', 200);
$ua      = t_str($_SERVER['HTTP_USER_AGENT'] ?? '', 255);

if (!preg_match('/^[a-z0-9-]{1,40}$/', $link)) t_out(['error' => 'Bad link.'], 422);
if (!in_array($event, ['open', 'view', 'stay', 'ping', 'closed'], true)) t_out(['error' => 'Bad event.'], 422);
if ($event !== 'ping') {
  if (!preg_match('/^[a-z0-9:_-]{1,40}$/i', $page)) t_out(['error' => 'Bad page.'], 422);
  if (!preg_match('/^[a-z0-9]{8,24}$/', $visitor)) t_out(['error' => 'Bad visitor.'], 422);
}
// Crawlers and link-preview fetchers are not people opening the link.
if (preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|headless|lighthouse|monitor/i', $ua)) {
  t_out(['ok' => true, 'skipped' => true]);
}

// The site sits behind a CDN, so the visitor's address is in the forwarded header.
$ip = '';
foreach (explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) as $cand) {
  $cand = trim($cand);
  if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_IP)) { $ip = $cand; break; }
}
if ($ip === '') {
  $r = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  $ip = filter_var($r, FILTER_VALIDATE_IP) ? $r : '';
}

try {
  $dsn = $config['db_dsn'] ?? "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4";
  $pdo = new PDO($dsn, $config['db_user'] ?? null, $config['db_pass'] ?? null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
} catch (Throwable $e) {
  t_out(['error' => 'Database connection failed.'], 500);
}

function t_table(PDO $pdo): void {
  if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {   // local tests only
    $pdo->exec("CREATE TABLE IF NOT EXISTS share_events (id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT NOT NULL, link TEXT NOT NULL, event TEXT NOT NULL, page TEXT NOT NULL DEFAULT '', visitor TEXT NOT NULL DEFAULT '', label TEXT NOT NULL DEFAULT '', ip TEXT NOT NULL DEFAULT '', ua TEXT NOT NULL DEFAULT '', ref TEXT NOT NULL DEFAULT '')");
    return;
  }
  $pdo->exec("CREATE TABLE IF NOT EXISTS share_events (
    id      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ts      DATETIME     NOT NULL,
    link    VARCHAR(40)  NOT NULL,
    event   VARCHAR(12)  NOT NULL,
    page    VARCHAR(40)  NOT NULL DEFAULT '',
    visitor VARCHAR(24)  NOT NULL DEFAULT '',
    label   VARCHAR(60)  NOT NULL DEFAULT '',
    ip      VARCHAR(45)  NOT NULL DEFAULT '',
    ua      VARCHAR(255) NOT NULL DEFAULT '',
    ref     VARCHAR(200) NOT NULL DEFAULT '',
    KEY idx_ts (ts),
    KEY idx_visitor (visitor)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

try {
  t_table($pdo);
  if ($event === 'ping') {
    $n = (int)$pdo->query('SELECT COUNT(*) AS n FROM share_events')->fetch()['n'];
    t_out(['ok' => true, 'ready' => true, 'rows' => $n > 0]);
  }
  $now = gmdate('Y-m-d H:i:s');
  // One address cannot flood the log.
  $st = $pdo->prepare('SELECT COUNT(*) AS n FROM share_events WHERE ip = ? AND ts > ?');
  $st->execute([$ip, gmdate('Y-m-d H:i:s', time() - 600)]);
  if ((int)$st->fetch()['n'] >= 200) t_out(['error' => 'Too many requests.'], 429);

  // "stay" = still on the same page. It keeps one row per page up to date instead of adding a row every 30 seconds.
  if ($event === 'stay') {
    $st = $pdo->prepare('SELECT id, event, page FROM share_events WHERE link = ? AND visitor = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$link, $visitor]);
    $lastRow = $st->fetch();
    if (!$lastRow) t_out(['ok' => true, 'skipped' => true]);
    if ($lastRow['event'] === 'stay' && $lastRow['page'] === $page) {
      $pdo->prepare('UPDATE share_events SET ts = ? WHERE id = ?')->execute([$now, $lastRow['id']]);
      t_out(['ok' => true]);
    }
  }
  $st = $pdo->prepare('INSERT INTO share_events (ts, link, event, page, visitor, label, ip, ua, ref) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
  $st->execute([$now, $link, $event, $page, $visitor, $label, $ip, $ua, $ref]);

  // Keep a year of history.
  if (random_int(1, 200) === 1) {
    $st = $pdo->prepare('DELETE FROM share_events WHERE ts < ?');
    $st->execute([gmdate('Y-m-d H:i:s', time() - 365 * 86400)]);
  }
} catch (Throwable $e) {
  t_out(['error' => 'Could not record.'], 500);
}
t_out(['ok' => true]);
