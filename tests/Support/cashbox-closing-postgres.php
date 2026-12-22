<?php

/** Standalone, real PostgreSQL races. Refuses every database except the new disposable test DB. */
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Models\CashboxClosingAudit;
use App\Models\CashboxDay;
use App\Models\User;
use App\Services\AutomaticCashboxClosing;
use App\Services\CashboxCorrection;
use App\Support\CashboxManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

$expectedDirectory = realpath(dirname(__DIR__, 2).'/storage/framework/testing/cashbox-closing-pg-data');
if (getenv('CASHBOX_DISPOSABLE_PG') !== 'yes' || ! $expectedDirectory) {
    throw new RuntimeException('Disposable local cluster required.');
}
$testDatabase = 'renome_cashbox_closing_test';
foreach (['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => dirname(__DIR__, 2).'/storage/framework/testing/cashbox-no-config.php',
    'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55462', 'DB_DATABASE' => $testDatabase,
    'DB_USERNAME' => 'codex_cashbox_test', 'DB_PASSWORD' => '', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    'LOG_CHANNEL' => 'null'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$configuration = DB::connection()->getConfig();
if ($configuration['host'] !== '127.0.0.1' || (int) $configuration['port'] !== 55462
    || $configuration['database'] !== $testDatabase || ! empty($configuration['url'])) {
    throw new RuntimeException('Unsafe test connection.');
}
$directory = DB::selectOne('SHOW data_directory')->data_directory;
if (strcasecmp(str_replace('\\', '/', $directory), str_replace('\\', '/', $expectedDirectory)) !== 0) {
    throw new RuntimeException('Unexpected cluster.');
}
DB::statement("SET lock_timeout = '15s'");
DB::statement("SET statement_timeout = '20s'");
config(['cashbox.automatic_closing_enabled' => true, 'app.timezone' => 'Asia/Tbilisi']);

function cashRaceAuth(): void
{
    Auth::setUser((new User)->forceFill(['id' => 1, 'name' => 'Synthetic Owner', 'role' => 'owner', 'is_active' => true]));
}

if (($argv[1] ?? '') === 'worker') {
    [$script, $mode, $scenario, $actor, $barrier] = $argv;
    Carbon::setTestNow($scenario === 'correction' ? '2026-12-23 23:59:00' : '2026-12-22 23:59:00');
    cashRaceAuth();
    $manager = app(CashboxManager::class);
    $day = CashboxDay::whereDate('date', '2026-12-22')->sole();
    file_put_contents($barrier.'.'.$actor.'.ready', 'ready');
    $deadline = microtime(true) + 12;
    while (! is_file($barrier.'.go')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Barrier timeout.');
        } usleep(20000);
    }
    try {
        if ($actor === 'manual') {
            $manager->close($day, 100, 0);
        } elseif ($actor === 'correction') {
            app(CashboxCorrection::class)->correctClosing($day, [
                'actual_closing_balance' => 100, 'actual_closing_balance_usd' => 0, 'carry_forward_balance' => 30,
                'carry_forward_balance_usd' => 0, 'correction_reason' => 'Synthetic concurrent carry review', 'review_manual_closing' => true,
            ]);
        } elseif ($actor === 'posting') {
            $day->transactions()->create(['type' => 'other_income', 'amount' => 25, 'currency' => 'GEL',
                'payment_method' => 'cash', 'transaction_date' => now()]);
        } else {
            app(AutomaticCashboxClosing::class)->run();
        }
        echo "completed\n";
    } catch (ValidationException $exception) {
        // Only a losing manual close/post may fail. Corrections and scheduled calls must complete.
        if (! in_array($actor, ['manual', 'posting']) || $day->fresh()->status !== 'closed') {
            throw $exception;
        }
        echo "closed_before_action\n";
    }
    exit(0);
}

// Actual drawer schema comes from its migration. Other tables are empty synthetic
// dependencies containing only the columns read by the real closing services.
if (Schema::hasTable('cashbox_days')) {
    throw new RuntimeException('Refusing to reuse an existing test database. Create a fresh disposable database.');
}
Schema::create('users', function (Blueprint $t) {
    $t->id();
    $t->string('name');
});
Schema::create('patients', fn (Blueprint $t) => $t->id());
Schema::create('visits', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('patient_id')->nullable();
});
Schema::create('payments', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('visit_id')->nullable();
    $t->date('payment_date');
    $t->boolean('is_historical')->default(false);
    $t->decimal('amount', 14, 2);
    $t->string('currency');
    $t->string('payment_method');
    $t->unsignedBigInteger('created_by')->nullable();
    $t->timestamps();
    $t->softDeletes();
});
Schema::create('payment_splits', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('payment_id');
    $t->string('payment_method');
    $t->string('currency');
    $t->decimal('amount', 14, 2);
});
(require dirname(__DIR__, 2).'/database/migrations/2026_08_23_080000_create_cashbox_tables.php')->up();
Schema::table('cashbox_days', function (Blueprint $t) {
    foreach (['opening_balance', 'expected_closing_balance', 'actual_closing_balance', 'cash_withdrawal_total', 'carry_forward_balance'] as $column) {
        $field = $t->decimal($column.'_usd', 14, 2);
        if ($column === 'actual_closing_balance') {
            $field->nullable();
        } else {
            $field->default(0);
        }
    }
});
Schema::table('cashbox_transactions', function (Blueprint $t) {
    foreach (['payment_split_id', 'finance_transaction_id', 'product_sale_id', 'cash_transfer_id', 'employee_advance_id'] as $column) {
        $t->unsignedBigInteger($column)->nullable();
    }
    foreach (['cash_usage_source', 'cash_usage_closed_source', 'employee_advance_key'] as $column) {
        $t->string($column)->nullable();
    }
});
Schema::create('finance_opening_balances', function (Blueprint $t) {
    $t->id();
    $t->string('source');
    $t->string('currency');
    $t->date('effective_date');
    $t->decimal('amount', 14, 2);
});
Schema::create('finance_transactions', function (Blueprint $t) {
    $t->id();
    foreach (['cash_source', 'payment_method', 'currency', 'type'] as $column) {
        $t->string($column)->nullable();
    }
    $t->timestamp('transaction_date')->nullable();
    $t->decimal('amount', 14, 2)->nullable();
    $t->decimal('clinic_cash_gel', 14, 2)->nullable();
});
Schema::create('partner_finance_transactions', function (Blueprint $t) {
    $t->id();
    foreach (['source', 'type', 'currency', 'from_account'] as $column) {
        $t->string($column)->nullable();
    }
    $t->timestamp('transacted_at')->nullable();
    $t->decimal('amount', 14, 2)->nullable();
});
(require dirname(__DIR__, 2).'/database/migrations/2026_12_22_120000_create_cashbox_closing_audits.php')->up();
DB::table('users')->insert(['id' => 1, 'name' => 'Synthetic Owner']);
cashRaceAuth();

$results = [];
foreach (['scheduled' => ['scheduled-a', 'scheduled-b'], 'manual' => ['manual', 'scheduled'],
    'correction' => ['correction', 'scheduled'], 'posting' => ['posting', 'scheduled']] as $scenario => $actors) {
    // Every row is owned by this newly created disposable test DB.
    DB::statement('TRUNCATE cashbox_closing_audits, cashbox_transactions, cashbox_days RESTART IDENTITY CASCADE');
    Carbon::setTestNow('2026-12-22 23:59:00');
    $manager = app(CashboxManager::class);
    $day = $manager->dayFor('2026-12-22');
    $day->transactions()->create(['type' => 'other_income', 'amount' => 100, 'currency' => 'GEL', 'payment_method' => 'cash', 'transaction_date' => now()]);
    if ($scenario === 'correction') {
        $manager->close($day, 100, 20);
        Carbon::setTestNow('2026-12-23 23:59:00');
        $manager->dayFor('2026-12-23');
    }
    $barrier = dirname(__DIR__, 2).'/storage/framework/testing/cashbox-race-'.bin2hex(random_bytes(6));
    $workers = array_map(fn ($actor) => new Process([PHP_BINARY, __FILE__, 'worker', $scenario, $actor, $barrier], dirname(__DIR__, 2), null, null, 35), $actors);
    foreach ($workers as $worker) {
        $worker->start();
    }
    $deadline = microtime(true) + 15;
    while (! is_file($barrier.'.'.$actors[0].'.ready') || ! is_file($barrier.'.'.$actors[1].'.ready')) {
        foreach ($workers as $worker) {
            if (! $worker->isRunning()) {
                throw new RuntimeException('Worker failed: '.$worker->getErrorOutput().$worker->getOutput());
            }
        }
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Workers did not reach barrier.');
        }
        usleep(20000);
    }
    file_put_contents($barrier.'.go', 'go');
    foreach ($workers as $worker) {
        $worker->wait();
        if (! $worker->isSuccessful()) {
            throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }
    }
    $closed = CashboxDay::where('status', 'closed')->count();
    $closingAudits = CashboxClosingAudit::whereIn('action', ['automatic_close', 'manual_close'])->count();
    if ($closed !== ($scenario === 'correction' ? 2 : 1) || $closingAudits !== $closed) {
        throw new RuntimeException('Duplicate or missing closing.');
    }
    if ($scenario === 'correction') {
        if (CashboxDay::whereDate('date', '2026-12-23')->sole()->actual_closing_balance !== '30.00'
            || $manager->retainedCashByCurrency()['GEL'] !== 100.0 || $day->fresh()->actual_closing_balance !== '100.00') {
            throw new RuntimeException('Concurrent correction was not reconciled.');
        }
    } elseif ($scenario === 'posting') {
        if ($day->fresh()->actual_closing_balance !== number_format($day->fresh()->summary()['expected'], 2, '.', '')) {
            throw new RuntimeException('Closing missed a committed posting.');
        }
    } elseif ($day->fresh()->actual_closing_balance !== '100.00') {
        throw new RuntimeException('Incorrect closing balance.');
    }
    $results[] = $scenario.': passed';
    foreach ([$barrier.'.go', $barrier.'.'.$actors[0].'.ready', $barrier.'.'.$actors[1].'.ready'] as $file) {
        unlink($file);
    }
}
echo json_encode(['database' => 'dedicated disposable PostgreSQL', 'races' => $results], JSON_PRETTY_PRINT)."\n";
