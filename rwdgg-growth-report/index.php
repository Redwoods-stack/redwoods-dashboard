<?php
// Redwoods Group Growth Report, behind a passcode. See api/vault-lock.php.
$VAULT_CFG = ['name' => 'rwdgg-growth-report', 'file' => __DIR__ . '/report.enc', 'share' => false];
require __DIR__ . '/../api/vault-lock.php';
