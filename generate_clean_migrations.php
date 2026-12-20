<?php
/**
 * CLEAN MIGRATION GENERATOR
 * =========================
 * Reads the LIVE local DB schema (source of truth) and emits a small set of
 * clean, dependency-ordered migration files that reproduce the EXACT schema.
 *
 * Groups (sensible major points), each creating a coherent set of tables in
 * FK-safe order:
 *   G1 users_and_plans   : subscription_plans, users, user_profiles, subscriptions, subscription_items, topup_packages
 *   G2 framework         : cache, cache_locks, jobs, job_batches, failed_jobs, sessions, password_reset_tokens, personal_access_tokens
 *   G3 people_domain     : people, education, experience, social_profiles
 *   G4 search_scrape     : search_history, scraper_jobs, leads, email_scraper_jobs, contact_discovery_jobs, export_requests
 *   G5 credits_contacts  : credit_transactions, my_contacts, revealed_contacts, generated_messages
 *
 * Output dir: M:\Projects\Laravel\PSA\PSA_Updated_Version\psb\database\clean_migrations
 */
declare(strict_types=1);

$dbHost = '127.0.0.1';
$dbName = 'people_search_gui';
$dbUser = 'lalith';
$dbPass = '12345';

$pdo = new PDO(
    "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
    $dbUser,
    $dbPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

function q(string $v): string { return "'" . addslashes($v) . "'"; }

/** Fetch all tables (excluding the 'migrations' bookkeeping table). */
function getTables(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'migrations'
         ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_COLUMN);
    return $rows;
}

/** Fetch columns for one table. */
function getColumns(PDO $pdo, string $table): array
{
    $st = $pdo->prepare(
        "SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_KEY
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
         ORDER BY ORDINAL_POSITION"
    );
    $st->execute([$table]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Fetch indexes for one table (grouped by index name). */
function getIndexes(PDO $pdo, string $table): array
{
    $st = $pdo->prepare(
        "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
         ORDER BY INDEX_NAME, SEQ_IN_INDEX"
    );
    $st->execute([$table]);
    $groups = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $groups[$r['INDEX_NAME']]['unique'] = (int)$r['NON_UNIQUE'] === 0;
        $groups[$r['INDEX_NAME']]['cols'][] = $r['COLUMN_NAME'];
    }
    return $groups;
}

/** Fetch FK constraints for one table. */
function getFks(PDO $pdo, string $table): array
{
    $st = $pdo->prepare(
        "SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k
         JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
          AND r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
         ORDER BY k.CONSTRAINT_NAME"
    );
    $st->execute([$table]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Map a COLUMN_TYPE to a Laravel Blueprint call. Returns [method, args]. */
function mapColumn(string $type, string $nullable, ?string $default, string $extra): string
{
    $t = strtolower($type);

    // enum(...) -> string with default (matches current schema pattern)
    if (strpos($t, 'enum(') === 0) {
        preg_match('/^enum\((.*)\)$/s', $type, $m);
        $values = array_map('trim', explode(',', $m[1]));
        $vals = implode(', ', $values); // already quoted
        $line = "->enum('__v__', [$vals])";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . ($default === '' ? "''" : q($default)) . ")";
        return $line;
    }

    // char(36) plain character column (manually-assigned uuid-format strings, no default)
    if (strpos($t, 'char(') === 0) {
        preg_match('/char\((\d+)\)/', $t, $m);
        $line = "->char('__v__', {$m[1]})";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . q($default) . ")";
        return $line;
    }

    // primary key
    if ($t === 'bigint unsigned' && $extra === 'auto_increment') {
        return "id()";
    }
    // big int (not pk)
    if (strpos($t, 'bigint') === 0) {
        $line = strpos($t, 'unsigned') !== false ? "->unsignedBigInteger('__v__')" : "->bigInteger('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . (is_numeric($default) ? $default : q($default)) . ")";
        return $line;
    }
    // tinyint(1) -> boolean; tinyint unsigned -> unsignedTinyInteger
    if (strpos($t, 'tinyint') === 0) {
        if (strpos($t, 'unsigned') !== false && !preg_match('/tinyint\(1\)/', $t)) {
            $line = "->unsignedTinyInteger('__v__')";
            if ($nullable === 'YES') $line .= "->nullable()";
            return $line;
        }
        $line = "->boolean('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . ((int)$default ? 'true' : 'false') . ")";
        return $line;
    }
    // int unsigned
    if (strpos($t, 'int') === 0) {
        $line = strpos($t, 'unsigned') !== false ? "->unsignedInteger('__v__')" : "->integer('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . (is_numeric($default) ? $default : q($default)) . ")";
        return $line;
    }
    // decimal
    if (strpos($t, 'decimal') === 0) {
        preg_match('/decimal\((\d+),(\d+)\)/', $t, $m);
        $line = "->decimal('__v__', {$m[1]}, {$m[2]})";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . (is_numeric($default) ? $default : q($default)) . ")";
        return $line;
    }
    // float / double
    if (strpos($t, 'float') === 0 || strpos($t, 'double') === 0) {
        $line = "->float('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . (is_numeric($default) ? $default : q($default)) . ")";
        return $line;
    }
    // varchar / string
    if (strpos($t, 'varchar') === 0) {
        preg_match('/varchar\((\d+)\)/', $t, $m);
        $len = (int)$m[1];
        $line = $len === 255 ? "->string('__v__')" : "->string('__v__', $len)";
        if ($nullable === 'YES') $line .= "->nullable()";
        if ($default !== null) $line .= "->default(" . q($default) . ")";
        return $line;
    }
    // text / mediumtext / longtext
    if ($t === 'text') {
        $line = "->text('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        return $line;
    }
    if ($t === 'mediumtext') {
        $line = "->mediumText('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        return $line;
    }
    if ($t === 'longtext') {
        $line = "->longText('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        return $line;
    }
    // json
    if ($t === 'json') {
        $line = "->json('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        return $line;
    }
    // date
    if ($t === 'date') {
        $line = "->date('__v__')";
        if ($nullable === 'YES') $line .= "->nullable()";
        return $line;
    }
    // timestamp with CURRENT_TIMESTAMP default
    if (strpos($t, 'timestamp') === 0 || $t === 'datetime') {
        $isCurrent = is_string($default) && stripos($default, 'CURRENT_TIMESTAMP') === 0;
        $line = "->timestamp('__v__')";
        if ($nullable === 'NO' && $isCurrent) {
            $line .= "->useCurrent()";
        } else {
            if ($nullable === 'YES') $line .= "->nullable()";
            if ($default !== null && !$isCurrent) $line .= "->default(" . q($default) . ")";
        }
        return $line;
    }

    throw new RuntimeException("Unhandled type: {$type} (table col)");
}

// ---------------------------------------------------------------
// Group definitions (FK-safe order)
// ---------------------------------------------------------------
$groups = [
    '0001_01_01_000001_create_users_and_plans_table' => [
        'subscription_plans', 'users', 'user_profiles', 'subscriptions', 'subscription_items', 'topup_packages',
    ],
    '0001_01_01_000002_create_framework_tables' => [
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'password_reset_tokens', 'personal_access_tokens',
    ],
    '0001_01_01_000003_create_people_domain_tables' => [
        'people', 'education', 'experience', 'social_profiles',
    ],
    '0001_01_01_000004_create_search_scrape_tables' => [
        'search_history', 'scraper_jobs', 'leads', 'email_scraper_jobs', 'contact_discovery_jobs', 'export_requests',
    ],
    '0001_01_01_000005_create_credits_contacts_tables' => [
        'credit_transactions', 'my_contacts', 'revealed_contacts', 'generated_messages',
    ],
];

$outDir = dirname(__DIR__) . '/clean_migrations';
if (!is_dir($outDir)) { mkdir($outDir, 0777, true); }

foreach ($groups as $fileBase => $tables) {
    $lines = [];
    $lines[] = '<?php';
    $lines[] = '';
    $lines[] = 'use Illuminate\Database\Migrations\Migration;';
    $lines[] = 'use Illuminate\Database\Schema\Blueprint;';
    $lines[] = 'use Illuminate\Support\Facades\Schema;';
    $lines[] = '';
    $lines[] = 'return new class extends Migration';
    $lines[] = '{';
    $lines[] = '    public function up(): void';
    $lines[] = '    {';
    $lines[] = '';

    foreach ($tables as $table) {
        $cols = getColumns($pdo, $table);
        $idx = getIndexes($pdo, $table);
        $fks = getFks($pdo, $table);

        $lines[] = '        Schema::create(\'' . $table . '\', function (Blueprint $table) {';

        // --- columns ---
        $primaryCol = null;
        $primaryAutoBigint = false;
        foreach ($cols as $c) {
            if ($c['COLUMN_KEY'] === 'PRI') {
                $primaryCol = $c['COLUMN_NAME'];
                if ($c['EXTRA'] === 'auto_increment' && $c['DATA_TYPE'] === 'bigint') {
                    $primaryAutoBigint = true;
                }
            }
        }
        $emitId = false;
        $colLines = [];
        foreach ($cols as $c) {
            $name = $c['COLUMN_NAME'];
            $default = $c['COLUMN_DEFAULT'];
            if ($c['EXTRA'] === 'auto_increment' && $c['COLUMN_KEY'] === 'PRI' && $c['DATA_TYPE'] === 'bigint') {
                $emitId = true;
                continue; // emit id() as the FIRST column below
            }
            $line = mapColumn($c['COLUMN_TYPE'], $c['IS_NULLABLE'], $default, $c['EXTRA']);
            $line = str_replace('__v__', $name, $line);
            $line = '            $table->' . ltrim($line, '->') . ';';
            $colLines[] = $line;
        }
        if ($emitId) {
            array_unshift($colLines, '            $table->id();');
        }
        foreach ($colLines as $cl) { $lines[] = $cl; }

        // Non-auto-bigint primary key (e.g. leads.linkedin_url) needs explicit ->primary()
        if ($primaryCol && !$primaryAutoBigint) {
            $lines[] = '            $table->primary(' . q($primaryCol) . ');';
        }

        // --- indexes (skip PRIMARY, skip FK-backed index if FK defined) ---
        $fkIndexNames = array_map(fn($f) => $f['CONSTRAINT_NAME'], $fks);
        foreach ($idx as $iname => $idef) {
            if ($iname === 'PRIMARY') continue;
            if (in_array($iname, $fkIndexNames, true)) continue;
            if ($idef['unique']) {
                $lines[] = '            $table->unique(' . json_encode($idef['cols']) . ', ' . q($iname) . ');';
            } else {
                $lines[] = '            $table->index(' . json_encode($idef['cols']) . ', ' . q($iname) . ');';
            }
        }

        // --- FKs ---
        foreach ($fks as $f) {
            $ref = $f['REFERENCED_TABLE_NAME'];
            $del = strtoupper($f['DELETE_RULE']);
            $on = match ($del) {
                'CASCADE' => '->cascadeOnDelete()',
                'SET NULL' => '->nullOnDelete()',
                'RESTRICT' => '->restrictOnDelete()',
                default => '',
            };
            $lines[] = '            $table->foreign(' . q($f['COLUMN_NAME']) . ')->references(' . q($f['REFERENCED_COLUMN_NAME']) . ')->on(' . q($ref) . ')' . $on . ';';
        }

        $lines[] = '        });';
        $lines[] = '';
    }

    $lines[] = '    }';
    $lines[] = '';
    $lines[] = '    public function down(): void';
    $lines[] = '    {';
    // down: drop in reverse order
    foreach (array_reverse($tables) as $t) {
        $lines[] = '        Schema::dropIfExists(\'' . $t . '\');';
    }
    $lines[] = '    }';
    $lines[] = '};';
    $lines[] = '';

    $file = $outDir . '/' . $fileBase . '.php';
    file_put_contents($file, implode("\n", $lines));
    echo "Wrote: {$file}\n";
}

echo "\nDONE. Generated " . count($groups) . " migration files.\n";
