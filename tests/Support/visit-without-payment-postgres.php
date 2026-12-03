<?php

// Native PostgreSQL, owned disposable cluster only. Never boots Laravel or reads .env.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/IsraeliPaymentPostgresEnvironment.php';

use App\Models\CashboxTransaction;
use App\Models\Doctor;
use App\Models\PartnerPatientPayment;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\Payment;
use App\Models\Visit;
use App\Policies\PaymentPolicy;
use App\Services\SalarySettlementService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Psr\Log\NullLogger;
use Tests\Support\VisitWithoutPaymentScenarios;

function modePgConfigure(string $schema): void
{
    israeliPostgresEnvironment($schema);
    $configuration = new Repository;
    foreach (app('config')->getAttributes() as $key => $value) {
        $configuration->set($key, $value);
    }
    app()->instance('config', $configuration);
    app()->instance('cache', new Illuminate\Cache\Repository(new ArrayStore));
    app()->instance('log', new NullLogger);
    app(Gate::class)->policy(Payment::class, PaymentPolicy::class);
    Carbon::setTestNow('2026-12-03 12:00:00');
}

function modePgWait(callable $predicate): mixed
{
    $until = microtime(true) + 12;
    do {
        if ($result = $predicate()) {
            return $result;
        }
        usleep(10000);
    } while (microtime(true) < $until);
    throw new RuntimeException('Timed out waiting for PostgreSQL worker');
}

if (($argv[1] ?? null) === 'worker') {
    $job = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    modePgConfigure($job['schema']);
    file_put_contents($job['pid'], (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
    try {
        DB::transaction(function () use ($job) {
            $visit = Visit::findOrFail($job['visit']);
            if ($job['operation'] === 'mode') {
                $visit->update(['israeli_without_payment' => $job['mode']]);
            } elseif ($job['operation'] === 'payment') {
                $visit->patient->partnerPayments()->create(['visit_id' => $visit->id, 'amount' => 100,
                    'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => now()]);
            } else {
                app(SalarySettlementService::class)->settle($visit->doctor_id, '2026-12-01', '2026-12-03',
                    30, auth()->id(), patientGroup: 'israel-partner', israeliLabOnly: true, deferIsraeliPayment: true);
            }
            if ($job['hold']) {
                file_put_contents($job['held'], 'held');
                modePgWait(fn () => file_exists($job['release']));
            }
        });
        $result = ['status' => 'committed'];
    } catch (ValidationException $exception) {
        $result = ['status' => 'rejected', 'errors' => $exception->errors()];
    } catch (Throwable $exception) {
        $result = ['status' => 'error', 'message' => $exception->getMessage()];
    }
    file_put_contents($job['result'], json_encode($result, JSON_THROW_ON_ERROR));
    exit($result['status'] === 'error' ? 1 : 0);
}

$fixture = getenv('VISIT_WITHOUT_PAYMENT_PG_FIXTURE');
$output = getenv('VISIT_WITHOUT_PAYMENT_PG_OUTPUT');
if (! $fixture || ! is_file($fixture) || ! $output || file_exists($output)) {
    throw new RuntimeException('Requires a fresh output file and the synthetic SQLite schema fixture from VisitWithoutPaymentTest.');
}
function modePgSchema(string $fixture): string
{
    $schema = 'isr_lock_'.bin2hex(random_bytes(6));
    modePgConfigure($schema);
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
                if ($field === 'israeli_without_payment') {
                    continue;
                } // Exercise the actual additive migration below.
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

$checks = 0;
$check = function (bool $ok, string $message) use (&$checks) {
    if (! $ok) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$migration = fn () => require dirname(__DIR__, 2).'/database/migrations/2026_12_03_120000_add_israeli_without_payment_to_visits.php';
$schema = modePgSchema($fixture);
// Real pre-migration synthetic rows: default false, exact values preserved, rollback retains mode.
DB::beginTransaction();
try {
    $doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Historical', 'is_active' => true]);
    $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Historical', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    $id = DB::table('visits')->insertGetId(['doctor_id' => $doctor->id, 'patient_id' => $patient->id,
        'visit_date' => '2026-11-01', 'visit_type' => 'treatment', 'currency' => 'GEL', 'total_price' => 600,
        'discount_amount' => 0, 'discount_type' => 'amount', 'discount_value' => 0, 'consultation_fee' => 0]);
    $old = (array) DB::table('visits')->find($id);
    $receipt = $patient->partnerPayments()->create(['visit_id' => $id, 'amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash', 'paid_at' => now()])->fresh()->getRawOriginal();
    $migration()->up();
    $after = (array) DB::table('visits')->find($id);
    $check($after['israeli_without_payment'] === false, 'Historical visit opted in');
    unset($after['israeli_without_payment']);
    $check($old === $after, 'Migration changed historical values');
    $check(PartnerPatientPayment::findOrFail($receipt['id'])->getRawOriginal() === $receipt, 'Migration changed historical receipt');
    $migration()->down();
    $check(Schema::hasColumn('visits', 'israeli_without_payment'), 'Rollback discarded explicit accounting mode');
    $migration()->up();
    $check(DB::table('visits')->find($id)->israeli_without_payment === false, 'Migration reapplication changed history');
} finally {
    DB::rollBack();
}
$migration()->up();
$results = [];
foreach (VisitWithoutPaymentScenarios::CASES as $case) {
    $results[] = (new VisitWithoutPaymentScenarios)->run($case);
    echo 'PASS '.$case.PHP_EOL;
}
$directory = dirname($output).'/mode-workers-'.bin2hex(random_bytes(4));
$pairs = [];
foreach (['mode before payment', 'payment before mode', 'salary before mode', 'disable before payment'] as $index => $case) {
    $schema = modePgSchema($fixture);
    $migration()->up();
    $visit = (new VisitWithoutPaymentScenarios)->fixture(in_array($case, ['salary before mode', 'disable before payment']));
    $base = ['schema' => $schema, 'visit' => $visit->id, 'held' => $directory.'/'.$index.'/held', 'release' => $directory.'/'.$index.'/release'];
    mkdir(dirname($base['held']), 0777, true);
    $first = ['operation' => $case === 'payment before mode' ? 'payment' : ($case === 'salary before mode' ? 'salary' : 'mode'),
        'mode' => $case !== 'disable before payment'];
    $second = ['operation' => in_array($case, ['mode before payment', 'disable before payment']) ? 'payment' : 'mode',
        'mode' => $case !== 'salary before mode'];
    $jobs = $processes = [];
    try {
        foreach (['a' => $first, 'b' => $second] as $letter => $operation) {
            $job = [...$base, ...$operation, 'hold' => $letter === 'a', 'pid' => dirname($base['held']).'/'.$letter.'.pid',
                'result' => dirname($base['held']).'/'.$letter.'.result.json'];
            $file = dirname($base['held']).'/'.$letter.'.job.json';
            file_put_contents($file, json_encode($job, JSON_THROW_ON_ERROR));
            $process = proc_open([PHP_BINARY, __FILE__, 'worker', $file], [0 => ['pipe', 'r'],
                1 => ['file', $file.'.stdout', 'w'], 2 => ['file', $file.'.stderr', 'w']], $pipes);
            if (! is_resource($process)) {
                throw new RuntimeException('Cannot launch independent PostgreSQL session');
            }
            fclose($pipes[0]);
            $jobs[$letter] = $job;
            $processes[$letter] = $process;
            if ($letter === 'a') {
                modePgWait(fn () => file_exists($base['held']) || file_exists($job['result']));
                $check(file_exists($base['held']), 'First worker failed: '.@file_get_contents($job['result']));
            }
        }
        $a = (int) file_get_contents($jobs['a']['pid']);
        $b = (int) modePgWait(fn () => @file_get_contents($jobs['b']['pid']));
        $check($a !== $b, 'Shared PostgreSQL connection');
        modePgWait(fn () => DB::selectOne('SELECT ?::integer = ANY(pg_blocking_pids(?::integer)) AS blocked', [$a, $b])->blocked);
        $check(! file_exists($jobs['b']['result']), 'Second worker bypassed row lock');
    } finally {
        file_put_contents($base['release'], 'release');
    }
    $statuses = [];
    foreach ($jobs as $letter => $job) {
        modePgWait(fn () => file_exists($job['result']));
        $result = json_decode(file_get_contents($job['result']), true, flags: JSON_THROW_ON_ERROR);
        $check(proc_close($processes[$letter]) === 0, json_encode($result));
        $statuses[] = $result['status'];
    }
    $check($statuses === ($case === 'disable before payment' ? ['committed', 'committed'] : ['committed', 'rejected']), 'Wrong concurrent results: '.json_encode($statuses));
    $shouldPay = in_array($case, ['payment before mode', 'disable before payment']);
    $check(PartnerPatientPayment::count() === ($shouldPay ? 1 : 0), 'Missing or partial receipt');
    $check(Payment::count() === 0 && CashboxTransaction::count() === 0, 'Clinic cash changed');
    $check($visit->fresh()->israeli_without_payment === ! $shouldPay, 'Mode conflicts with receipt');
    $check(DB::table('salary_settlements')->count() === ($case === 'salary before mode' ? 1 : 0), 'Unexpected salary snapshot');
    $pairs[] = ['case' => $case, 'independent_pids' => [$a, $b], 'lock_wait_verified' => true, 'statuses' => $statuses];
    echo 'PASS concurrent '.$case.PHP_EOL;
}
$report = ['passed' => true, 'scenarios' => count($results), 'concurrent_pairs' => count($pairs),
    'checks' => $checks + array_sum(array_column($results, 'checks')), 'results' => $results, 'pairs' => $pairs,
    'fixture_constraints' => 'Native numeric columns; SQLite metadata does not clone other production foreign keys or indexes.'];
file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(array_intersect_key($report, array_flip(['passed', 'scenarios', 'concurrent_pairs', 'checks']))), PHP_EOL;
