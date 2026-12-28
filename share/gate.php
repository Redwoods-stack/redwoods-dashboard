<?php
// ============================================================================
// Share links without a passcode (see share/.htaccess): every request for one
// of them comes through here. An open link is served as before. A link that
// was turned off or is past its expiry date gets the closed page, for the page
// and for every file under it.
// ============================================================================
declare(strict_types=1);
require_once __DIR__ . '/../api/vault-db.php';

function gate_404(): void { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Not found.'; exit; }

$path = rawurldecode((string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''));
if (!preg_match('#^/([a-z0-9]+)(/.*)?$#', $path, $m) || !isset(VAULT_PLAIN_LINKS[$m[1]])) gate_404();
$link = $m[1];
$rest = $m[2] ?? '';
[$folder, $title] = VAULT_PLAIN_LINKS[$link];

// Open or closed? If the settings cannot be read, the link stays open as it always was.
$why = ''; $opt = ['enabled' => 1, 'expires' => 0];
try {
  $cfgPath = null;
  foreach ([dirname(__DIR__, 2) . '/rwd-config.php', dirname(__DIR__) . '/api/config.php'] as $cand) { if (is_file($cand)) { $cfgPath = $cand; break; } }
  if ($cfgPath !== null && is_array($config = require $cfgPath)) {
    $dsn = $config['db_dsn'] ?? "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $config['db_user'] ?? null, $config['db_pass'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    try { $opt = vault_opt($pdo, $link); } catch (Throwable $e) { vault_tables($pdo); $opt = vault_opt($pdo, $link); }
    $why = vault_closed($opt);
  }
} catch (Throwable $e) { $why = ''; }
if ($why !== '') { require_once __DIR__ . '/../api/vault-closed.php'; vault_closed_page($title, $why, (int)$opt['expires'], $link, VAULT_TRACK_KEYS[$link] ?? ''); }

// Open: serve the file.
if ($rest === '') { $q = (string)($_SERVER['QUERY_STRING'] ?? ''); header('Location: /' . $link . '/' . ($q !== '' ? '?' . $q : ''), true, 301); exit; }
if (substr($rest, -1) === '/') $rest .= 'index.html';
$base = realpath(dirname(__DIR__) . '/' . $folder);
$file = $base !== false ? realpath($base . $rest) : false;
if ($file === false || strncmp($file, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0 || !is_file($file)) gate_404();
$types = ['html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
  'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon',
  'woff2' => 'font/woff2', 'woff' => 'font/woff', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) gate_404();

$mtime = (int)filemtime($file); $size = (int)filesize($file);
$etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
header('Content-Type: ' . $types[$ext]);
header('X-Content-Type-Options: nosniff');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
// The browser may keep a copy but must ask each time, so a closed link closes at once.
header('Cache-Control: private, no-cache');
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
$text = in_array($ext, ['html', 'css', 'js', 'json', 'svg', 'txt'], true);
if ($text && stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false && function_exists('gzencode')) {
  @ini_set('memory_limit', '256M');
  @ini_set('zlib.output_compression', '0');
  $gz = gzencode((string)file_get_contents($file), 5);
  header('Content-Encoding: gzip'); header('Vary: Accept-Encoding'); header('Content-Length: ' . strlen($gz));
  echo $gz;
} else {
  header('Content-Length: ' . $size);
  readfile($file);
}
