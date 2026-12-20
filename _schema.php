<?php
require __DIR__."/vendor/autoload.php";
$app = require_once __DIR__."/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (["search_jobs","search_provider_attempts","search_job_subscribers"] as $t) {
  echo "=== $t ===".PHP_EOL;
  foreach (DB::select("SHOW COLUMNS FROM $t") as $c) {
    printf("  %-24s %-26s null=%-4s key=%-4s default=%s\n", $c->Field, $c->Type, $c->Null, $c->Key, $c->Default ?? "-");
  }
}
echo PHP_EOL."=== INDEXES on search_provider_attempts ===".PHP_EOL;
foreach (DB::select("SHOW INDEX FROM search_provider_attempts") as $i) {
  echo "  {$i->Key_name} seq={$i->Seq_in_index} col={$i->Column_name} unique=".($i->Non_unique?0:1).PHP_EOL;
}
echo PHP_EOL."=== current attempt data snapshot ===".PHP_EOL;
echo "  total attempts: ".DB::table("search_provider_attempts")->count().PHP_EOL;
echo "  distinct provider: ".json_encode(DB::table("search_provider_attempts")->distinct()->pluck("provider")->all()).PHP_EOL;
echo "  max sequence: ".DB::table("search_provider_attempts")->max("sequence").PHP_EOL;
echo "  sample row: ".json_encode(DB::table("search_provider_attempts")->orderByDesc("id")->first()).PHP_EOL;
