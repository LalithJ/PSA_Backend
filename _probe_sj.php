<?php
$rows = \DB::table('search_jobs')->orderByDesc('created_at')->limit(6)
    ->get(['uuid','status','name','title','company','location','current_provider','current_message','result_count','error_summary','created_at','updated_at']);
foreach ($rows as $r) { echo json_encode($r) . PHP_EOL; }
