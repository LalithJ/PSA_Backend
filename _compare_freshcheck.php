<?php
/**
 * Compare freshly-migrated schema (psa_freshcheck) vs frozen local (local_schema.json).
 * Checks table set, column types AND ordinal ORDER, indexes, and FKs.
 */
declare(strict_types=1);
$pdo = new PDO("mysql:host=127.0.0.1;dbname=psa_freshcheck;charset=utf8mb4", 'lalith', '12345', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

function colOrder(PDO $pdo, string $t): array {
    $st = $pdo->prepare("SELECT COLUMN_NAME c, COLUMN_TYPE ty FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
    $st->execute([$t]);
    return $st->fetchAll(PDO::FETCH_ASSOC); // ordered
}
function idx(PDO $pdo, string $t): array {
    $st = $pdo->prepare("SELECT INDEX_NAME i, NON_UNIQUE u, COLUMN_NAME cn, SUB_PART sp
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX");
    $st->execute([$t]); $m = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = $r['i'].'|'.($r['u']?'N':'U'); $m[$k][] = $r['cn'].($r['sp']?"({$r['sp']})":''); }
    return $m;
}
function fks(PDO $pdo, string $t): array {
    $st = $pdo->prepare("SELECT k.CONSTRAINT_NAME n, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME rt, k.REFERENCED_COLUMN_NAME rc
        FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL
        ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION");
    $st->execute([$t]); $m=[];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $m[] = "{$r['n']}:{$r['c']}->{$r['rt']}.{$r['rc']}";
    return $m;
}

$json = json_decode(file_get_contents(__DIR__ . '/local_schema.json'), true);
$expect = $json['tables'];
$expectNames = array_filter(array_keys($expect), fn($n) => $n !== 'migrations');
$dbTables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME<>'migrations'")->fetchAll(PDO::FETCH_COLUMN);
$diffs = 0;

foreach ($expectNames as $t) {
    if (!in_array($t, $dbTables, true)) { echo "MISSING TABLE: $t\n"; $diffs++; continue; }
    $ec = []; foreach ($expect[$t]['columns'] as $c) $ec[] = $c['COLUMN_NAME'] . ':' . strtolower($c['COLUMN_TYPE']);
    $ac = array_map(fn($r)=>$r['c'].':'.strtolower($r['ty']), colOrder($pdo,$t));
    if ($ec !== $ac) {
        echo "$t: COLUMN ORDER/TYPE DIFF\nexp: ".implode(', ',$ec)."\ngot: ".implode(', ',$ac)."\n"; $diffs++;
    }
    // indexes
    $ei = []; foreach ($expect[$t]['indexes'] as $ix) { $k=$ix['INDEX_NAME'].'|'.($ix['NON_UNIQUE']?'N':'U'); $ei[$k][]=$ix['COLUMN_NAME'].($ix['SUB_PART']?"({$ix['SUB_PART']})":''); }
    $ai = idx($pdo,$t);
    $fs = fn(array $a)=>implode(' ; ', array_map(fn($k)=>$k.'=['.implode(',',$a[$k]).']', array_keys($a)));
    if (count($ei)!==count($ai)||array_diff_key($ei,$ai)||implode(',',array_map(fn($kk)=>implode(',',$ei[$kk]),array_keys($ei)))!==implode(',',array_map(fn($kk)=>implode(',',$ai[$kk]),array_keys($ai)))){
        echo "$t: INDEX DIFF\nexp: {$fs($ei)}\ngot: {$fs($ai)}\n"; $diffs++;
    }
    // fks
    $ef=[]; foreach($expect[$t]['fks'] as $f) $ef[]="{$f['CONSTRAINT_NAME']}:{$f['COLUMN_NAME']}->{$f['REFERENCED_TABLE_NAME']}.{$f['REFERENCED_COLUMN_NAME']}";
    $af=fks($pdo,$t); sort($ef); sort($af);
    if($ef!==$af){ echo "$t: FK DIFF\nexp: ".implode(', ',$ef)."\ngot: ".implode(', ',$af)."\n"; $diffs++; }
}
foreach($dbTables as $t) if(!in_array($t,$expectNames,true)){ echo "EXTRA TABLE: $t\n"; $diffs++; }
echo $diffs===0 ? "\nRESULT: EXACT MATCH (tables, column order+types, indexes, FKs — 0 diffs)\n" : "\nRESULT: $diffs DIFFS\n";
