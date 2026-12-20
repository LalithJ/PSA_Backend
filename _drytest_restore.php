<?php
$dump='M:\Projects\Laravel\PSA\PSA_Updated_Version\psb\backups\local_people_search_gui_full_2026-08-17_notablespaces.sql';
$sql=file_get_contents($dump);
$lines=preg_split('/;\s*\r?\n/', $sql);
$ins=[];
foreach($lines as $line){
    $line=trim($line);
    if($line==='')continue;
    if(preg_match('/^INSERT INTO `(\w+)`/i',$line,$m)){
        $ins[$m[1]]=($ins[$m[1]]??0)+1;
    }
}
echo "Tables with inserts + stmt counts:\n";
arsort($ins);
foreach($ins as $t=>$c){ echo "  $t: $c\n"; }
