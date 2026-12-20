<?php
/**
 * TEST restore into psa_freshcheck to confirm positional INSERTs match column order.
 */
declare(strict_types=1);
$dump = 'M:\Projects\Laravel\PSA\PSA_Updated_Version\psb\backups\local_people_search_gui_full_2026-08-17_notablespaces.sql';
$pdo = new PDO("mysql:host=127.0.0.1;dbname=psa_freshcheck;charset=utf8mb4", 'lalith', '12345', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lines = preg_split('/;\s*\r?\n/', file_get_contents($dump));
$order = ['subscription_plans','topup_packages','people','cache','cache_locks','jobs','job_batches','failed_jobs','sessions','password_reset_tokens','users','subscriptions','subscription_items','user_profiles','personal_access_tokens','search_history','social_profiles','scraper_jobs','leads','email_scraper_jobs','contact_discovery_jobs','education','experience','credit_transactions','my_contacts','revealed_contacts','generated_messages','export_requests'];
$rank = array_flip($order);
$inserts = [];
foreach ($lines as $line) {
    $line = trim($line); if ($line==='') continue;
    if (preg_match('/^INSERT INTO `(\w+)`/i',$line,$m)) { $inserts[] = ['table'=>$m[1], 'stmt'=>$line]; }
}
usort($inserts, fn($a,$b)=>($rank[$a['table']]??999)<=>($rank[$b['table']]??999));
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$ok=0; $fail=0;
foreach ($inserts as $ins) {
    try { $pdo->exec($ins['stmt']); $ok++; }
    catch (Throwable $e) { $fail++; echo "FAIL {$ins['table']}: ".substr($e->getMessage(),0,120)."\n"; }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
echo "OK=$ok FAIL=$fail total=".count($inserts)."\n";
