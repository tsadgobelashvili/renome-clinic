<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\IsraeliSalaryWithdrawnCashScenarios;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-03 12:00:00');
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
});

test('Israeli salary selected-source accounting persists exactly', function (string $case) {
    $result = (new IsraeliSalaryWithdrawnCashScenarios)->run($case);
    expect($result['checks'])->toBeGreaterThanOrEqual(10);
})->with(IsraeliSalaryWithdrawnCashScenarios::CASES);
