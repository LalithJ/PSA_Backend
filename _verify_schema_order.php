<?php
declare(strict_types=1);
$pdo = new PDO('mysql:host=127.0.0.1;dbname=people_search_gui;charset=utf8mb4','lalith','12345',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$json = json_decode(file_get_contents(__DIR__.'/local_schema.json'), true);
$expect = $json['tables'];
$expectNames = array_filter(array_keys($expect), fn($n)=>$n!=='migrations');
$db = array_map(fn($r)=>$r[0], $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM));
$diff = 0;
foreach ($expectNames as $t) {
    if (!in_array($t, $db, true)) { echo "MISSING $t\n"; $diff++; continue; }
    $a = array_map(fn($r)=>$r[0], $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='people_search_gui' AND TABLE_NAME='$t' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM));
    $e = array_map(fn($c)=>$c['COLUMN_NAME'], $expect[$t]['columns']);
    if ($a !== $e) { echo "ORDER/COLUMN DIFF $t\nexp: ".implode(',',$e)."\ngot: ".implode(',',$a)."\n"; $diff++; }
}
echo $diff===0 ? "SCHEMA/COLUMN-ORDER EXACT MATCH (0 diffs)\n" : "$diff diffs\n";
