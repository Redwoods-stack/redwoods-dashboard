<?php
// Share link for the Redwoods Group Growth Report: its own passcode, can be turned off or expire.
$VAULT_CFG = ['name' => 'growthreport2026', 'file' => __DIR__ . '/../../rwdgg-growth-report/report.enc', 'share' => true, 'title' => 'Growth Report 2025–2026'];
require __DIR__ . '/../../api/vault-lock.php';
