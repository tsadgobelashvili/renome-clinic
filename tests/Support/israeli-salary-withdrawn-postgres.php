<?php

// Native PostgreSQL, owned disposable cluster only. Never boots Laravel or reads .env.
// Export a synthetic fixture with DoctorCompensationPrecisionTest's COMPENSATION_PRECISION_PG_FIXTURE.
// Set SALARY_WITHDRAWN_PG_FIXTURE to that JSON and SALARY_WITHDRAWN_PG_OUTPUT to a fresh report path,
// plus the owned cluster ISRAELI_PAYMENT_* flags documented in IsraeliPaymentPostgresEnvironment.php.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/IsraeliPaymentPostgresEnvironment.php';

use App\Models\Doctor;
use App\Services\FinanceUsdUsageService;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\PartnerFinanceSummary;
use App\Support\CashboxManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psr\Log\NullLogger;
use Tests\Support\IsraeliSalaryWithdrawnCashScenarios;

function withdrawnPgConfigure(string $schema): void
{
    israeliPostgresEnvironment($schema);
    $configuration = new Repository;
    foreach (app('config')->getAttributes() as $key => $value) {
        $configuration->set($key, $value);
    }
    app()->instance('config', $configuration);
    app()->instance('cache', new Illuminate\Cache\Repository(new ArrayStore));
    app()->instance('log', new NullLogger);
    Carbon::setTestNow('2026-12-03 12:00:00');
}

function withdrawnPgWait(callable $predicate, string $message): mixed
{
    $until = microtime(true) + 12;
    do {
        if ($result = $predicate()) {
            return $result;
        }
        usleep(10000);
    } while (microtime(true) < $until);
    throw new RuntimeException('Timed out: '.$message);
}

if (($argv[1] ?? null) === 'worker') {
    $job = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    withdrawnPgConfigure($job['schema']);
    $pid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    file_put_contents($job['pid_file'], (string) $pid);
    try {
        DB::transaction(function () use ($job): void {
            if ($job['operation'] === 'opening') {
                app(CashboxManager::class)->addOpeningBalance(app(CashboxManager::class)->today(), 100);
            } elseif ($job['operation'] === 'irrigator') {
                app(CashboxManager::class)->reconcileIrrigator(100, 'Synthetic competing held cash', $job['key'], 'withdrawn_cash');
            } else {
                app(IsraeliSalaryPayoutService::class)->payRemaining($job['settlement'], $job['rows'], $job['key'], auth()->user());
            }
            if ($job['hold']) {
                file_put_contents($job['held_file'], 'held');
                withdrawnPgWait(fn () => file_exists($job['release_file']), 'release outer transaction');
            }
            if ($job['fail']) {
                throw new RuntimeException('Synthetic outer failure');
            }
        });
        $result = ['status' => 'committed', 'pid' => $pid];
    } catch (ValidationException $exception) {
        $result = ['status' => 'rejected', 'pid' => $pid, 'errors' => $exception->errors()];
    } catch (Throwable $exception) {
        $result = ['status' => $exception->getMessage() === 'Synthetic outer failure' ? 'rolled_back' : 'error',
            'pid' => $pid, 'message' => $exception->getMessage()];
    }
    file_put_contents($job['result_file'], json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    exit($result['status'] === 'error' ? 1 : 0);
}

$fixture = getenv('SALARY_WITHDRAWN_PG_FIXTURE');
$output = getenv('SALARY_WITHDRAWN_PG_OUTPUT');
if (! $fixture || ! is_file($fixture) || ! $output || file_exists($output)) {
    throw new RuntimeException('Requires a fresh output file and the synthetic SQLite schema fixture.');
}
function withdrawnPgCreateSchema(string $fixture): string
{
    $schema = 'isr_lock_'.bin2hex(random_bytes(6));
    withdrawnPgConfigure($schema); // Verifies owned cluster data_directory, loopback, database and opt-in.
    if (DB::table('information_schema.schemata')->where('schema_name', $schema)->exists()) {
        throw new RuntimeException('Refusing to reuse a schema');
    }
    DB::statement('CREATE SCHEMA "'.$schema.'"');
    Carbon::setTestNow('2026-12-03 12:00:00');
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

    return $schema;
}

$schema = withdrawnPgCreateSchema($fixture);
// Restore the critical uniqueness constraints not retained by SQLite's column metadata.
function withdrawnPgConstraints(): void
{
    Schema::table('salary_payouts', fn (Blueprint $table) => $table->unique('request_key'));
    foreach (['finance_transactions', 'partner_finance_transactions'] as $name) {
        Schema::table($name, fn (Blueprint $table) => $table->unique('salary_payout_allocation_id'));
    }
}
withdrawnPgConstraints();
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$results = [];
foreach (IsraeliSalaryWithdrawnCashScenarios::CASES as $case) {
    DB::beginTransaction();
    try {
        $results[] = (new IsraeliSalaryWithdrawnCashScenarios)->run($case);
    } finally {
        DB::rollBack();
    }
    echo 'PASS '.$case.PHP_EOL;
}
$root = dirname($output).'/withdrawn-workers-'.bin2hex(random_bytes(4));
$concurrent = [];
foreach (['different doctors', 'same request', 'split sources', 'opening consumes held', 'salary before opening',
    'irrigator consumes held', 'rollback releases held'] as $index => $case) {
    $schema = withdrawnPgCreateSchema($fixture);
    withdrawnPgConstraints();
    $scenarios = new IsraeliSalaryWithdrawnCashScenarios;
    $first = $scenarios->fixture(150);
    $secondDoctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Second', 'is_active' => true]);
    $second = $scenarios->settlement($secondDoctor->id);
    app(CashboxManager::class)->today(); // Shared drawer exists before starting either session.
    $directory = $root.'/'.$index;
    mkdir($directory, 0777, true);
    $a = ['operation' => 'salary', 'settlement' => $first->id,
        'rows' => [IsraeliSalaryWithdrawnCashScenarios::row('withdrawn_cash', 100)], 'key' => (string) Str::uuid()];
    $b = ['operation' => 'salary', 'settlement' => $second->id,
        'rows' => [IsraeliSalaryWithdrawnCashScenarios::row('withdrawn_cash', 100)], 'key' => (string) Str::uuid()];
    if ($case === 'same request') {
        $b = $a;
    }
    if ($case === 'split sources') {
        $a['rows'] = [IsraeliSalaryWithdrawnCashScenarios::row('israeli', 40), IsraeliSalaryWithdrawnCashScenarios::row('withdrawn_cash', 60)];
    }
    if ($case === 'opening consumes held') {
        $a['operation'] = 'opening';
    }
    if ($case === 'salary before opening') {
        $b['operation'] = 'opening';
    }
    if ($case === 'irrigator consumes held') {
        $a['operation'] = 'irrigator';
    }
    if ($case === 'rollback releases held') {
        $a['rows'] = [IsraeliSalaryWithdrawnCashScenarios::row('withdrawn_cash', 100.01)];
    }
    $processes = $jobs = [];
    try {
        foreach (['a' => $a, 'b' => $b] as $letter => $operation) {
            $job = [...$operation, 'schema' => $schema, 'hold' => $letter === 'a',
                'fail' => $letter === 'a' && $case === 'rollback releases held',
                'pid_file' => $directory.'/'.$letter.'.pid', 'result_file' => $directory.'/'.$letter.'.result.json',
                'held_file' => $directory.'/held', 'release_file' => $directory.'/release'];
            $jobFile = $directory.'/'.$letter.'.job.json';
            file_put_contents($jobFile, json_encode($job, JSON_THROW_ON_ERROR));
            $process = proc_open([PHP_BINARY, __FILE__, 'worker', $jobFile], [0 => ['pipe', 'r'],
                1 => ['file', $directory.'/'.$letter.'.stdout', 'w'], 2 => ['file', $directory.'/'.$letter.'.stderr', 'w']], $pipes);
            if (! is_resource($process)) {
                throw new RuntimeException('Cannot launch PostgreSQL worker');
            }
            fclose($pipes[0]);
            $processes[$letter] = $process;
            $jobs[$letter] = $job;
            if ($letter === 'a') {
                withdrawnPgWait(fn () => file_exists($directory.'/held') || file_exists($job['result_file']), 'first worker');
                $check(file_exists($directory.'/held'), 'First worker failed: '.@file_get_contents($job['result_file']));
            }
        }
        $pidA = (int) file_get_contents($jobs['a']['pid_file']);
        $pidB = (int) withdrawnPgWait(fn () => @file_get_contents($jobs['b']['pid_file']), 'second session');
        $check($pidA !== $pidB, 'Workers share a connection');
        withdrawnPgWait(fn () => DB::selectOne('SELECT ?::integer = ANY(pg_blocking_pids(?::integer)) AS blocked', [$pidA, $pidB])->blocked, 'database row lock');
        $check(! file_exists($jobs['b']['result_file']), 'Second operation bypassed lock');
    } finally {
        file_put_contents($directory.'/release', 'release');
    }
    $statuses = [];
    foreach ($jobs as $letter => $job) {
        withdrawnPgWait(fn () => file_exists($job['result_file']), 'worker completion');
        $result = json_decode(file_get_contents($job['result_file']), true, flags: JSON_THROW_ON_ERROR);
        $check(proc_close($processes[$letter]) === 0, json_encode($result));
        $statuses[] = $result['status'];
    }
    $expected = match ($case) {
        'same request' => ['committed', 'committed'],
        'rollback releases held' => ['rolled_back', 'committed'],
        default => ['committed', 'rejected'],
    };
    $check($statuses === $expected, $case.' unexpected statuses: '.json_encode($statuses));
    $count = in_array($case, ['opening consumes held', 'irrigator consumes held'], true) ? 0 : 1;
    $check(DB::table('salary_payouts')->count() === $count, 'Duplicate/partial payout');
    $check(DB::table('finance_transactions')->whereNotNull('salary_payout_allocation_id')->count() === $count, 'Duplicate/partial held cash movement');
    $check(DB::table('partner_finance_transactions')->count() === ($case === 'split sources' ? 1 : 0), 'Wrong Israeli movement');
    $check(DB::table('salary_payout_allocations')->count() === ($case === 'split sources' ? 2 : $count), 'Duplicate/partial allocation');
    $check(DB::table('israeli_salary_payout_carry_entries')->count() === 0, 'Partial or duplicate advance history');
    $manager = app(CashboxManager::class);
    $held = $manager->availableCashForOpening($manager->today())['GEL'];
    $check($held === ($case === 'split sources' ? 90.0 : 50.0), 'Concurrent spending overdraws/wrong held balance');
    $physical = app(FinanceUsdUsageService::class)->cashBalances('clinic')['GEL'];
    $check($physical === match ($case) {
        'opening consumes held' => 150.0, 'split sources' => 90.0, default => 50.0
    }, 'Physical cash wrong');
    $israeli = app(PartnerFinanceSummary::class)->accountBalances()['cash']['GEL'];
    $check($israeli === ($case === 'split sources' ? 460.0 : 500.0), 'Double Israeli deduction');
    $concurrent[] = ['case' => $case, 'independent_pids' => [$pidA, $pidB], 'lock_wait_verified' => true,
        'statuses' => $statuses, 'held_gel' => $held, 'physical_gel' => $physical, 'israeli_gel' => $israeli];
    echo 'PASS concurrent '.$case.PHP_EOL;
}
$report = ['passed' => true, 'scenarios' => count($results), 'concurrent_pairs' => count($concurrent),
    'checks' => $checks + array_sum(array_column($results, 'checks')), 'results' => $results, 'concurrent' => $concurrent,
    'fixture_constraints' => 'Native numeric columns and critical payout uniqueness; other production indexes/foreign keys not cloned.'];
file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(array_intersect_key($report, array_flip(['passed', 'scenarios', 'concurrent_pairs', 'checks']))), PHP_EOL;
