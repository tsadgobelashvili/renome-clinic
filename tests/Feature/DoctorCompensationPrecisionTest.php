<?php

use App\Models\User;
use App\Services\CompensationAllocation;
use Brick\Math\BigRational;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CompensationPrecisionScenarios;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-01 12:00:00');
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    // Optional hand-off of synthetic schema/seed data to the standalone PostgreSQL runner.
    if (($path = getenv('COMPENSATION_PRECISION_PG_FIXTURE')) && ! file_exists($path)) {
        $tables = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if ($name === 'sqlite_sequence') {
                continue;
            }
            if (! preg_match('/^[a-z_]+$/', $name)) {
                throw new RuntimeException('Unexpected synthetic table name');
            }
            $tables[$name] = ['columns' => DB::select('PRAGMA table_info("'.$name.'")'), 'rows' => DB::table($name)->get()->all()];
        }
        file_put_contents($path, json_encode($tables, JSON_THROW_ON_ERROR));
    }
});

test('exact compensation is conserved across previews snapshots and settlements', function (string $case) {
    $result = (new CompensationPrecisionScenarios)->run($case);
    expect($result['passed'])->toBeTrue()->and($result['checks'])->toBeGreaterThan(0);
})->with(CompensationPrecisionScenarios::CASES);

test('fractional tetri use stable item IDs and exact arithmetic beyond integer products', function () {
    $shares = [30 => BigRational::of('30000000000000.5'), 10 => BigRational::of('30000000000000.5')];
    expect(CompensationAllocation::allocate($shares))->toBe([30 => 30000000000000, 10 => 30000000000001]);
    expect(CompensationAllocation::allocate(array_reverse($shares, true)))->toBe([10 => 30000000000001, 30 => 30000000000000]);
});
