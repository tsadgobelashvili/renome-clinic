<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

test('production application exposes no synthetic clinical preview login route', function () {
    $this->app['env'] = 'production';
    config(['app.env' => 'production']);
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]));
    $this->get('/__clinical-preview/not-a-preview-token/owner')->assertNotFound();
    expect(collect(Route::getRoutes())->contains(fn ($route) => str_contains($route->uri(), '__clinical-preview')))->toBeFalse();
});

test('clinical production migrations do not provision synthetic test accounts', function () {
    expect(User::where('email', 'like', '%@clinical-preview.invalid')->count())->toBe(0);
    foreach (glob(database_path('migrations/*clinical*.php')) as $migration) {
        $source = file_get_contents($migration);
        expect($source)->not->toContain('clinical-preview.invalid', 'User::factory', 'Auth::login', '__clinical-preview');
    }
});
