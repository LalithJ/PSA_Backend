<?php
// Compare two mysqldump schema files at table/column/index/FK level.
function readDump($path) {
    $raw = file_get_contents($path);
    if (substr($raw, 0, 2) === "\xFF\xFE") $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    elseif (substr($raw, 0, 2) === "\xFE\xFF") $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    return $raw;
}
function parseTables($sql) {
    $tables = [];
    if (preg_match_all('/CREATE TABLE `([^`]+)`\s*\((.*?)\)\s*ENGINE=/s', $sql, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $name = $match[1]; $body = $match[2];
            $cols = []; $indexes = []; $fks = [];
            foreach (preg_split('/\r?\n/', $body) as $line) {
                $line = trim($line); $line = rtrim($line, ',');
                if ($line === '' || preg_match('/^\/\*/', $line)) continue;
                if (preg_match('/^CONSTRAINT `([^`]+)` FOREIGN KEY \(`([^`]+)`\) REFERENCES `([^`]+)` \(`([^`]+)`\)(.*)$/i', $line, $fm)) {
                    $od='NO ACTION'; $ou='NO ACTION';
                    if (preg_match('/ON DELETE (SET NULL|CASCADE|RESTRICT|NO ACTION)/i', $line, $d)) $od=strtoupper($d[1]);
                    if (preg_match('/ON UPDATE (SET NULL|CASCADE|RESTRICT|NO ACTION)/i', $line, $u)) $ou=strtoupper($u[1]);
                    $fks[$fm[1]]=['col'=>$fm[2],'ref'=>$fm[3],'refcol'=>$fm[4],'del'=>$od,'upd'=>$ou]; continue;
                }
                if (preg_match('/^(PRIMARY KEY|UNIQUE KEY|KEY) `?([^`\s(]*?)`? \((.+)\)$/', $line, $im)) {
                    $type=$im[1]; $iname=$im[2]; $icols=preg_replace('/`/','',$im[3]);
                    if ($type==='PRIMARY KEY') $iname='PRIMARY';
                    $indexes[$iname]=['type'=>$type,'cols'=>$icols]; continue;
                }
                if (preg_match('/^`([^`]+)`\s+(.+)$/', $line, $cm)) {
                    $def=$cm[2];
                    if (preg_match('/^([a-z]+)\s*(\([^)]*\))?/', $def, $tm)) $cols[$cm[1]]=strtolower($tm[1].($tm[2]??''));
                    else $cols[$cm[1]]=strtolower(trim(substr($def,0,40)));
                    continue;
                }
            }
            $tables[$name]=['cols'=>$cols,'indexes'=>$indexes,'fks'=>$fks];
        }
    }
    return $tables;
}
function canon($t){ $t=strtolower(trim($t)); $t=preg_replace('/bigint\(\d+\)/i','bigint',$t); $t=preg_replace('/int\(\d+\)/i','int',$t); $t=preg_replace('/tinyint\(\d+\)/i','tinyint',$t); return preg_replace('/\s+/',' ',trim($t)); }

[$localPath, $serverPath] = array_slice($argv, 1);
$local  = parseTables(readDump($localPath));
$server = parseTables(readDump($serverPath));
$lT = array_keys($local); $sT = array_keys($server); sort($lT); sort($sT);

echo "LOCAL tables (" . count($lT) . "):\n  " . implode(', ', $lT) . "\n";
echo "\nSERVER tables (" . count($sT) . "):\n  " . implode(', ', $sT) . "\n";

echo "\n=== ONLY ON LOCAL (missing on server) ===\n";
foreach(array_diff($lT,$sT) as $t) echo "  - $t\n";
echo "\n=== ONLY ON SERVER ===\n";
foreach(array_diff($sT,$lT) as $t) echo "  - $t\n";

echo "\n=== COMMON TABLES: column diffs ===\n";
foreach(array_intersect($lT,$sT) as $t){
    $c_l=[]; foreach($local[$t]['cols'] as $k=>$v)$c_l[$k]=canon($v);
    $c_s=[]; foreach($server[$t]['cols'] as $k=>$v)$c_s[$k]=canon($v);
    $all=array_unique(array_merge(array_keys($c_l),array_keys($c_s)));
    $diff=[];
    foreach($all as $col){
        $lv=$c_l[$col]??'**MISSING**'; $sv=$c_s[$col]??'**MISSING**';
        if($lv!==$sv) $diff[]="    $col: local=$lv server=$sv";
    }
    if($diff){ echo "  --- $t ---\n".implode("\n",$diff)."\n"; }
}
echo "\nDONE\n";
