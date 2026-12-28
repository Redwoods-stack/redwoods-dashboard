<?php
// Shared by the passcode lock (vault-lock.php) and the link settings in api.php.
declare(strict_types=1);

// Share links without a passcode: link name => [folder it serves, name shown to visitors]. Served through share/gate.php.
const VAULT_PLAIN_LINKS = [
  'redwoodspark'     => ['dashboard-v3', 'Redwoods Park V3'],
  'mutualreport2027' => ['mutual-report', 'The Mutual Golf'],
  'kemangcompound'   => ['kemang-compound', 'Kemang Compound V1'],
  'jngrplan2027'     => ['jngr-action-plan', 'JNGR Action Plan 2027'],
];
// Every share link that can be turned off or given an expiry date from the Projects page.
const VAULT_SHARE_LINKS = ['redwoodspark', 'mutualreport2027', 'kemangcompound', 'jngrplan2027', 'growthreport2026'];
// The name each shared page keeps its visitor id under in the browser, so the closed page can tell
// the activity log "the same visitor tried again" without knowing anything more about them.
const VAULT_TRACK_KEYS = ['redwoodspark' => 'rwv3', 'mutualreport2027' => 'mutual-ar', 'kemangcompound' => 'kcv1', 'jngrplan2027' => 'jngr-plan', 'growthreport2026' => 'rwdgg-gr'];

function vault_tables(PDO $pdo): void {
  $pdo->exec('CREATE TABLE IF NOT EXISTS vault (name VARCHAR(40) NOT NULL PRIMARY KEY, k VARCHAR(64) NOT NULL, pass_hash VARCHAR(255) NOT NULL, updated INT NOT NULL)');
  $pdo->exec('CREATE TABLE IF NOT EXISTS vault_try (name VARCHAR(40) NOT NULL, ip VARCHAR(64) NOT NULL, ts INT NOT NULL, ok INT NOT NULL)');
  $pdo->exec('CREATE TABLE IF NOT EXISTS vault_opt (name VARCHAR(40) NOT NULL PRIMARY KEY, enabled INT NOT NULL, expires INT NOT NULL)');
}

// Short passcode that is easy to read out: no 0/o, 1/l/i.
function vault_code(int $len = 6): string {
  $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
  $s = '';
  for ($i = 0; $i < $len; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
  return $s;
}

function vault_opt(PDO $pdo, string $name): array {
  $st = $pdo->prepare('SELECT enabled, expires FROM vault_opt WHERE name = ?');
  $st->execute([$name]);
  $r = $st->fetch();
  return $r ? ['enabled' => (int)$r['enabled'], 'expires' => (int)$r['expires']] : ['enabled' => 1, 'expires' => 0];
}
function vault_opt_save(PDO $pdo, string $name, array $o): void {
  $st = $pdo->prepare('SELECT COUNT(*) FROM vault_opt WHERE name = ?');
  $st->execute([$name]);
  if ((int)$st->fetchColumn() > 0) $pdo->prepare('UPDATE vault_opt SET enabled = ?, expires = ? WHERE name = ?')->execute([$o['enabled'], $o['expires'], $name]);
  else $pdo->prepare('INSERT INTO vault_opt (name, enabled, expires) VALUES (?, ?, ?)')->execute([$name, $o['enabled'], $o['expires']]);
}

// Is this share link closed right now? Returns '' (open), 'off' or 'expired'.
function vault_closed(array $opt, ?int $now = null): string {
  $now = $now ?? time();
  if (!$opt['enabled']) return 'off';
  if ($opt['expires'] > 0 && $now > $opt['expires']) return 'expired';
  return '';
}
