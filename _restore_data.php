<?php
/**
 * Restore DATA ONLY from the full mysqldump into the (already-migrated) tables.
 * Extracts just the INSERT statements and runs them via PDO in FK-safe order.
 * Reads the backup and executes each INSERT statement against people_search_gui.
 */
declare(strict_types=1);

$dump = 'M:\Projects\Laravel\PSA\PSA_Updated_Version\psb\backups\local_people_search_gui_full_2026-08-17_notablespaces.sql';
$pdo = new PDO("mysql:host=127.0.0.1;dbname=people_search_gui;charset=utf8mb4", 'lalith', '12345', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$sql = file_get_contents($dump);
// Remove comment lines and mysqldump directives, keep INSERT statements.
// We also drop the "LOCK TABLES ... WRITE"/"UNLOCK TABLES" and CREATE TABLE (schema) statements.
$lines = preg_split('/;\s*\n/', $sql);
$count = 0;
$inserts = [];
foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '') continue;
    // Skip directives/footer/header comments
    if (preg_match('/^--|^\/\*!/', $line)) continue;
    if (preg_match('/^(CREATE|DROP|USE|SET @|LOCK|UNLOCK|INSERT INTO `migrations`)/i', $line)) continue;
    if (preg_match('/^INSERT INTO `(\w+)`/i', $line, $m)) {
        $inserts[] = ['table' => $m[1], 'stmt' => $line];
    }
}

echo "Total INSERT statements to restore: " . count($inserts) . "\n";

// Process in FK-safe order: parents before children. Sort by a coarse dependency rank.
$order = [
    'subscription_plans', 'topup_packages', 'people', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
    'sessions', 'password_reset_tokens', 'users', 'subscriptions', 'subscription_items',
    'user_profiles', 'personal_access_tokens', 'search_history', 'social_profiles',
    'scraper_jobs', 'leads', 'email_scraper_jobs', 'contact_discovery_jobs',
    'education', 'experience', 'credit_transactions', 'my_contacts', 'revealed_contacts',
    'generated_messages', 'export_requests',
];
$rank = array_flip($order);
usort($inserts, fn($a, $b) => ($rank[$a['table']] ?? 999) <=> ($rank[$b['table']] ?? 999));

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($inserts as $ins) {
    try {
        $pdo->exec($ins['stmt']);
        $count++;
    } catch (Throwable $e) {
        echo "ERROR on {$ins['table']}: " . $e->getMessage() . "\n";
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
echo "Restored {$count} insert statements (".count($inserts)." total).\n";
