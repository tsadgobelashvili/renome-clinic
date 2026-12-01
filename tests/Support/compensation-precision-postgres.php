<?php

// Native PostgreSQL, owned disposable cluster only. Never boots Laravel or reads .env.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/IsraeliPaymentPostgresEnvironment.php';

use Illuminate\Cache\ArrayStore;
use Illuminate\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\NullLogger;
use Tests\Support\CompensationPrecisionScenarios;

$fixture = getenv('COMPENSATION_PRECISION_PG_FIXTURE');
$output = getenv('COMPENSATION_PRECISION_PG_OUTPUT');
if (! $fixture || ! is_file($fixture) || ! $output || file_exists($output)) {
    throw new RuntimeException('Requires a fresh output file and the synthetic SQLite schema fixture from DoctorCompensationPrecisionTest.');
}
$schema = 'isr_lock_'.bin2hex(random_bytes(6));
israeliPostgresEnvironment($schema); // Verifies owned cluster data_directory, loopback, database and opt-in.
$configuration = new Repository;
foreach (app('config')->getAttributes() as $key => $value) {
    $configuration->set($key, $value);
}
app()->instance('config', $configuration);
app()->instance('cache', new Illuminate\Cache\Repository(new ArrayStore));
app()->instance('log', new NullLogger);
if (DB::table('information_schema.schemata')->where('schema_name', $schema)->exists()) {
    throw new RuntimeException('Refusing to reuse a schema');
}
DB::statement('CREATE SCHEMA "'.$schema.'"');
Carbon::setTestNow('2026-12-01 12:00:00');
$tables = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
// Hand-create synthetic tables with native numeric scales. No application migrations or seeders.
foreach ($tables as $name => $table) {
    if (! preg_match('/^[a-z_]+$/', $name)) {
        throw new RuntimeException('Invalid fixture table');
    }
    Schema::create($name, function (Blueprint $blueprint) use ($table): void {
        foreach ($table['columns'] as $column) {
            $field = $column['name'];
            $type = strtolower($column['type']);
            if ($field === 'id' && $column['pk'] && $type === 'integer') {
                $blueprint->bigIncrements($field);

                continue;
            }
            if (preg_match('/^(numeric|decimal)\((\d+),\s*(\d+)\)/', $type, $match)) {
                $definition = $blueprint->decimal($field, (int) $match[2], (int) $match[3]);
            } else {
                $definition = match ($type) {
                    // SQLite does not retain declared decimal scales in PRAGMA table_info.
                    'numeric', 'decimal' => $blueprint->decimal($field, 20, str_contains($field, 'exchange_rate') || $field === 'rate_to_gel' ? 6 : 2),
                    'integer', 'bigint' => $blueprint->bigInteger($field),
                    'tinyint(1)', 'boolean' => $blueprint->boolean($field),
                    'datetime', 'timestamp' => $blueprint->timestamp($field),
                    'date' => $blueprint->date($field),
                    'float', 'real', 'double' => $blueprint->double($field),
                    'blob' => $blueprint->binary($field),
                    default => $blueprint->text($field),
                };
            }
            if (! $column['notnull']) {
                $definition->nullable();
            }
            if ($column['dflt_value'] !== null) {
                $default = trim($column['dflt_value'], '()');
                if (in_array($type, ['tinyint(1)', 'boolean'], true)) {
                    $definition->default((bool) (int) $default);
                } elseif (strtoupper($default) === 'CURRENT_TIMESTAMP') {
                    $definition->useCurrent();
                } else {
                    $definition->default(trim($default, "'\""));
                }
            }
        }
    });
    foreach (array_chunk($table['rows'], 100) as $rows) {
        DB::table($name)->insert($rows);
    }
    foreach ($table['columns'] as $column) {
        if ($column['name'] === 'id' && $column['pk'] && strtolower($column['type']) === 'integer') {
            DB::statement("SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE((SELECT MAX(id) FROM \"{$name}\"), 0) + 1, false)", [$name]);
        }
    }
}
$results = [];
foreach (CompensationPrecisionScenarios::CASES as $case) {
    $results[] = (new CompensationPrecisionScenarios)->run($case);
    echo 'PASS '.$case.PHP_EOL;
}
$report = ['passed' => true, 'cases' => count($results), 'checks' => array_sum(array_column($results, 'checks')),
    'schema' => $schema, 'real_services_and_native_numeric_persistence' => true,
    'fixture_constraints' => 'Hand-created synthetic columns and numeric scales; full production foreign keys/indexes are not cloned.',
    'results' => $results];
file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'cases' => $report['cases'], 'checks' => $report['checks']]), PHP_EOL;
