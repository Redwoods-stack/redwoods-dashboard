<?php
// Shared by the passcode lock (vault-lock.php) and the link settings in api.php.
declare(strict_types=1);

// Share links that can be managed from the Projects page.
const VAULT_SHARE_LINKS = ['growthreport2026'];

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
