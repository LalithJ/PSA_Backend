<?php
// Quick diagnostic: what DB connection does the test environment actually use?
if (function_exists('artisan')) {}
echo "APP_ENV: " . (app()->environment() ?? '?') . PHP_EOL;
echo "default: " . config('database.default') . PHP_EOL;
$c = config('database.connections.sqlite');
echo "sqlite database: " . ($c['database'] ?? '?') . PHP_EOL;
$m = config('database.connections.mysql');
echo "mysql host/db: " . ($m['host'] ?? '?') . "/" . ($m['database'] ?? '?') . PHP_EOL;
try {
    echo "PDO driver: " . DB::connection()->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME) . PHP_EOL;
    echo "DB name: " . DB::connection()->getDatabaseName() . PHP_EOL;
} catch (Exception $e) {
    echo "DB connect error: " . $e->getMessage() . PHP_EOL;
}
