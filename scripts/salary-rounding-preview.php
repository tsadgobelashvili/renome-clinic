<?php

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientGroup;
use App\Models\TreatmentCase;
use App\Models\User;
use App\Models\Visit;
use App\Services\IsraeliSalaryPayoutService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// Synthetic localhost-only preview. Never loads the regular ERP environment/database.
$root = dirname(__DIR__);
$dir = $root.'/storage/framework/testing/rounding-preview-pg';
if (! is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$setup = PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'setup';
$meta = $dir.'/preview.json';
$db = $dir.'/schema.marker';
if ($setup) {
    if (file_exists($meta) || file_exists($db)) {
        throw new RuntimeException('Existing preview is preserved.');
    }
    file_put_contents($meta, json_encode(['key' => 'base64:'.base64_encode(random_bytes(32)), 'token' => bin2hex(random_bytes(24)), 'schema' => 'rounding_preview_'.bin2hex(random_bytes(6)), 'owned_directory' => getenv('ROUNDING_PREVIEW_PG_DATA')]));
    touch($db);
}
if (! is_file($meta) || ! is_file($db)) {
    throw new RuntimeException('Run setup first.');
}
$data = json_decode(file_get_contents($meta), true);
$environment = $dir.'/environment';
if (! is_dir($environment)) {
    mkdir($environment, 0700);
}
foreach (['APP_ENV' => 'local', 'APP_KEY' => $data['key'], 'APP_URL' => 'http://127.0.0.1:8894', 'APP_CONFIG_CACHE' => $dir.'/absent.php', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55448', 'DB_DATABASE' => 'renome_payment_concurrency', 'DB_USERNAME' => 'codex_payment_test', 'DB_PASSWORD' => '', 'DB_SSLMODE' => 'disable', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'file', 'SESSION_COOKIE' => 'renome_rounding_preview', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log'] as $k => $v) {
    putenv($k.'='.$v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}
$pdo = new PDO('pgsql:host=127.0.0.1;port=55448;dbname=renome_payment_concurrency', 'codex_payment_test', '');
$actual = str_replace(chr(92), '/', $pdo->query('SHOW data_directory')->fetchColumn());
if (empty($data['owned_directory']) || strcasecmp($actual, str_replace(chr(92), '/', realpath($data['owned_directory']) ?: '')) !== 0 || ! preg_match('/^rounding_preview_[a-f0-9]{12}$/', $data['schema'])) {
    throw new RuntimeException('Not the owned disposable preview cluster.');
}
require $root.'/vendor/autoload.php';
spl_autoload_register(function ($class) use ($root) {
    if (str_starts_with($class, 'App\\')) {
        $p = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($p)) {
            require $p;
        }
    }
}, true, true);
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($environment);
$app->loadEnvironmentFrom('.env.preview');
if ($setup) {
    $app->make(Kernel::class)->bootstrap();
    config(['database.connections.pgsql.search_path' => $data['schema']]);
    DB::statement('CREATE SCHEMA '.$data['schema']);
    Artisan::call('migrate', ['--force' => true]);
    $owner = User::create(['name' => 'Synthetic Rounding Owner', 'email' => 'owner@rounding-preview.invalid', 'password' => bin2hex(random_bytes(32)), 'role' => 'owner', 'locale' => 'ka', 'is_active' => true]);
    Auth::login($owner);
    $doctor = Doctor::create(['first_name' => 'დემო', 'last_name' => 'დამრგვალება', 'compensation_percentage' => 40, 'specialties' => ['therapy'], 'israeli_visit_salary_type' => 'percent', 'israeli_visit_salary_rate' => 40, 'israeli_salary_payment_method' => 'cash']);
    $patient = Patient::create(['first_name' => 'სინთეზური', 'last_name' => 'პაციენტი', 'patient_group_id' => PatientGroup::israelPartnerId()]);
    foreach (['cash', 'card'] as $method) {
        $patient->partnerPayments()->create(['amount' => 20000, 'currency' => 'USD', 'payment_method' => $method, 'paid_at' => today()]);
    }
    $case = TreatmentCase::create(['name' => 'Synthetic therapy', 'category' => 'therapy', 'is_active' => true]);
    $visits = [];
    foreach ([2, 1] as $days) {
        $v = Visit::create(['doctor_id' => $doctor->id, 'patient_id' => $patient->id, 'visit_date' => today()->subDays($days), 'currency' => 'GEL', 'total_price' => 9800]);
        $v->treatmentCaseItems()->create(['treatment_case_id' => $case->id, 'quantity' => 1, 'unit_price' => 9800]);
        $visits[] = $v;
    }
    app(IsraeliSalaryPayoutService::class)->finalizeAndPay($doctor->id, today()->subDays(3)->toDateString(), today()->toDateString(), [], [['source' => 'israeli', 'currency' => 'USD', 'amount' => 1560, 'exchange_rate' => 2.5]], (string) Str::uuid(), $owner, selectedVisitIds: [$visits[0]->id]);
    echo 'Preview ready: http://127.0.0.1:8894/__rounding-preview/'.$data['token'].PHP_EOL;
    exit;
}
if (PHP_SAPI !== 'cli-server' || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'])) {
    http_response_code(403);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($root.'/public'.$path) && str_starts_with(realpath($root.'/public'.$path), realpath($root.'/public').DIRECTORY_SEPARATOR)) {
    return false;
}
$request = Request::capture();
$app->instance('request', $request);
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
config(['database.connections.pgsql.search_path' => $data['schema']]);
Cache::put('nbg:official-rate:USD:'.today()->toDateString(), 2.5, now()->endOfDay());
Route::middleware('web')->get('/__rounding-preview/{token}', function ($token) use ($data) {
    abort_unless(hash_equals($data['token'], $token), 404);
    Auth::login(User::where('role', 'owner')->firstOrFail());
    request()->session()->regenerate();

    return redirect('/doctor-compensation');
});
$app->handleRequest($request);
