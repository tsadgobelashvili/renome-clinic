<?php

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\SalarySettlement;
use App\Services\IsraeliSalaryPayoutService;
use App\Services\SalaryRoundingClosureService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

$approval = ['confirmed' => true, 'expected_adjustment' => 20, 'reason' => 'Synthetic Owner approval', 'large_confirmed' => true];
$operation = function ($mode, $id) use ($approval) {
    if ($mode === 'pay') {
        return app(IsraeliSalaryPayoutService::class)->payRemaining($id, [['source' => 'israeli', 'currency' => 'USD', 'amount' => 8, 'exchange_rate' => 2.5]], (string) Str::uuid(), auth()->user());
    }

    return app(SalaryRoundingClosureService::class)->closeOutstanding($id, $approval, auth()->user());
};
if (getenv('THERAPY_PG_WORKER')) {
    file_put_contents($argv[4].'.ready', 'ready');
    $deadline = microtime(true) + 20;
    while (! is_file($argv[5])) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Barrier timeout');
        }usleep(20000);
    }
    try {
        $operation($argv[2], (int) $argv[3]);
        $r = ['ok' => true];
    } catch (ValidationException $e) {
        $r = ['ok' => false];
    }
    file_put_contents($argv[4], json_encode($r));
    exit;
}
$doctor = Doctor::create(['first_name' => 'Synthetic', 'last_name' => 'Rounding', 'compensation_percentage' => 40]);
$patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Funding', 'patient_group_id' => PatientGroup::israelPartnerId()]);
$patient->partnerPayments()->create(['amount' => 20000, 'currency' => 'USD', 'payment_method' => 'cash', 'paid_at' => '2026-11-01']);
$checks = 0;
foreach ([['close', 'close'], ['pay', 'close']] as $pair) {
    $s = SalarySettlement::create(['doctor_id' => $doctor->id, 'period_start' => '2026-11-01', 'period_end' => '2026-12-01', 'settled_at' => now(), 'currency' => 'GEL', 'patient_group_slug' => 'israel-partner', 'uses_allocations' => true, 'status' => 'confirmed', 'salary_total' => 3920, 'performed_total' => 3920, 'paid_amount' => 0, 'outstanding_amount' => 0, 'direct_expense_total' => 0, 'base_total' => 3920, 'percentage' => 40]);
    app(IsraeliSalaryPayoutService::class)->payRemaining($s->id, [['source' => 'israeli', 'currency' => 'USD', 'amount' => 1560, 'exchange_rate' => 2.5]], (string) Str::uuid(), auth()->user());
    $artifactDir = dirname(__DIR__,2).'/storage/framework/testing/rounding-concurrency';
    if (!is_dir($artifactDir)) mkdir($artifactDir,0700,true);
    $base = $artifactDir.'/rounding-race-'.bin2hex(random_bytes(4));
    $go = $base.'.go';
    $workers = [];
    foreach ($pair as $i => $mode) {
        $file = $base.'.'.$i;
        $p = new Process([PHP_BINARY, getenv('THERAPY_PG_RUNNER'), 'worker', $mode, (string) $s->id, $file, $go], null, ['THERAPY_PG_WORKER' => 'yes', 'THERAPY_PG_SCHEMA' => $schema]);
        $p->start();
        $workers[] = [$p, $file];
    }
    $deadline = microtime(true) + 20;
    foreach ($workers as [$p,$file]) {
        while (! is_file($file.'.ready')) {
            if (! $p->isRunning() || microtime(true) > $deadline) {
                throw new RuntimeException($p->getErrorOutput().$p->getOutput());
            }usleep(20000);
        }
    }
    file_put_contents($go, 'go');
    $results = [];
    foreach ($workers as [$p,$file]) {
        $p->wait();
        if (! $p->isSuccessful()) {
            throw new RuntimeException($p->getErrorOutput().$p->getOutput());
        }$results[] = json_decode(file_get_contents($file), true);
    }
    if (count(array_filter($results, fn ($r) => $r['ok'])) !== 1) {
        throw new RuntimeException('Concurrent conflicting operations succeeded');
    }$checks++;
    if (app(IsraeliSalaryPayoutService::class)->remaining($s) !== 0.0) {
        throw new RuntimeException('Remaining not zero');
    }$checks++;
    $closures = $s->roundingClosure()->count();
    $payouts = $s->payouts()->count();
    if (! ($closures === 1 && $payouts === 1) && ! ($closures === 0 && $payouts === 2)) {
        throw new RuntimeException('Duplicate closure/cash');
    }$checks++;
    echo 'PASS '.implode('/', $pair).' race'.PHP_EOL;
}
file_put_contents(getenv('COMPENSATION_PRECISION_PG_OUTPUT'), json_encode(['passed' => true, 'checks' => $checks, 'concurrency_pairs' => 2, 'schema' => $schema, 'actual_closure_migration' => true], JSON_PRETTY_PRINT));
