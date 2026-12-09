<?php

// Reuse the guarded native schema fixture, mode checks and real concurrency checks.
// This harness never boots Laravel, reads .env or accesses the application database.
require __DIR__.'/visit-without-payment-postgres.php';

use Tests\Support\VisitClinicPaymentScenarios;

$routingOutput = getenv('VISIT_CLINIC_PAYMENT_PG_OUTPUT');
if (! $routingOutput || file_exists($routingOutput)) {
    throw new RuntimeException('Requires a fresh routing output file');
}
$schema = modePgSchema($fixture);
$migration()->up();
// The schema fixture copies column metadata; enforce receipt/request identities too.
\Illuminate\Support\Facades\Schema::table('visit_payment_submissions', function ($table): void {
    $table->unique('request_key');
});
\Illuminate\Support\Facades\Schema::table('visit_payment_allocations', function ($table): void {
    $table->unique('payment_id');
    $table->unique('partner_patient_payment_id');
    $table->foreign('submission_id')->references('id')->on('visit_payment_submissions')->restrictOnDelete();
    $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
    $table->foreign('partner_patient_payment_id')->references('id')->on('partner_patient_payments')->restrictOnDelete();
});
app()->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
    public function report(Throwable $e) {
        if ($e->getMessage() !== 'Synthetic posting failure') { throw $e; }
    }
    public function shouldReport(Throwable $e) { return true; }
    public function render($request, Throwable $e) { throw $e; }
    public function renderForConsole($output, Throwable $e) { throw $e; }
});
$routingResults = [];
foreach (VisitClinicPaymentScenarios::CASES as $case) {
    $routingResults[] = (new VisitClinicPaymentScenarios)->run($case);
    echo 'PASS Clinic routing '.$case.PHP_EOL;
}
$routingReport = ['passed' => true, 'scenarios' => count($routingResults),
    'checks' => array_sum(array_column($routingResults, 'checks')), 'results' => $routingResults];
file_put_contents($routingOutput, json_encode($routingReport, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(array_intersect_key($routingReport, array_flip(['passed', 'scenarios', 'checks']))), PHP_EOL;
