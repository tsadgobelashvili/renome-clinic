<?php

// Isolated, synthetic local preview. Never loads the application's .env or database.
// Setup: php tests/Support/clinical-save-http.php setup
// Serve: php -S 127.0.0.1:8894 -t public tests/Support/clinical-save-http.php
if (! in_array(PHP_SAPI, ['cli', 'cli-server'], true)) { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$directory = $root.'/storage/framework/testing/clinical-save-http';
if (! is_dir($directory)) { mkdir($directory, 0700, true); }
if (! is_dir($directory.'/sessions')) { mkdir($directory.'/sessions', 0700, true); }
if (! is_dir($directory.'/environment')) { mkdir($directory.'/environment', 0700, true); }
$metadataFile = $directory.'/preview.json';
$databaseFile = $directory.'/clinical-preview.sqlite';
$setup = PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'setup';
$upgrade = PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'upgrade';
if ($setup && (file_exists($databaseFile) || file_exists($metadataFile))) {
    fwrite(STDERR, "Preview already exists; no database was reset.\n"); exit(1);
}
if ($setup) {
    $metadata = ['key' => 'base64:'.base64_encode(random_bytes(32)), 'token' => bin2hex(random_bytes(24))];
    file_put_contents($metadataFile, json_encode($metadata, JSON_THROW_ON_ERROR));
    touch($databaseFile);
} elseif (! file_exists($metadataFile) || ! file_exists($databaseFile)) {
    fwrite(STDERR, "Run setup first.\n"); exit(1);
}
$metadata = json_decode(file_get_contents($metadataFile), true, flags: JSON_THROW_ON_ERROR);
$variables = ['APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_URL' => 'http://127.0.0.1:8894', 'APP_KEY' => $metadata['key'],
    'APP_CONFIG_CACHE' => $directory.'/unused-config.php', 'APP_ROUTES_CACHE' => $directory.'/unused-routes.php',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $databaseFile, 'DB_URL' => '', 'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'file', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log', 'BACKUP_ENABLED' => 'false'];
foreach ($variables as $name => $value) { putenv($name.'='.$value); $_ENV[$name] = $value; $_SERVER[$name] = $value; }
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($directory.'/environment');
$app->loadEnvironmentFrom('.env.preview-only');
if ($setup || $upgrade) {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
} else {
    $previewRequest = Illuminate\Http\Request::capture();
    $app->instance('request', $previewRequest);
    $app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
}
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== $databaseFile) {
    throw new RuntimeException('Refusing access outside the owned clinical preview database.');
}
config(['session.files' => $directory.'/sessions', 'session.cookie' => 'renome_clinical_preview',
    'logging.channels.single.path' => $directory.'/preview.log', 'patient_identifiers.hash_key' => $metadata['key']]);
Illuminate\Support\Facades\Http::preventStrayRequests();
config(['cashbox.automatic_closing_enabled'=>false]);
if ($setup) {
    Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
    $owner=App\Models\User::create(['name'=>'Synthetic Owner','email'=>'owner@save.invalid','password'=>bin2hex(random_bytes(20)),'role'=>'owner','is_active'=>true,'locale'=>'en']);
    Illuminate\Support\Facades\Auth::login($owner);
    $doctor=App\Models\Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','is_active'=>true,'specialties'=>['surgery']]);
    $user=app(App\Services\ClinicalAccountManager::class)->save($doctor,['enabled'=>true,'email'=>'restricted@save.invalid','password'=>'SyntheticPassword42']);
    $user->update(['locale'=>'en']);
    $patient=App\Models\Patient::create(['first_name'=>'Synthetic','last_name'=>'Israeli','patient_group_id'=>App\Models\PatientGroup::israelPartnerId()]);
    $metadata += ['patient'=>$patient->id,'doctor'=>$doctor->id,'owner'=>$owner->id,'restricted'=>$user->id];
    file_put_contents($metadataFile,json_encode($metadata));
    echo "Isolated synthetic HTTP fixture ready.\n";exit;
}
if (PHP_SAPI==='cli') {
    if (($argv[1]??'')==='fresh') {
        foreach(['owner','restricted'] as $role){
            $patient=App\Models\Patient::create(['first_name'=>'Synthetic','last_name'=>'Browser '.$role.' '.bin2hex(random_bytes(3)), 'patient_group_id'=>App\Models\PatientGroup::israelPartnerId()]);
            $metadata[$role.'_patient']=$patient->id;
        }
        file_put_contents($metadataFile,json_encode($metadata));echo "Fresh synthetic patients ready.\n";exit;
    }
    echo App\Models\ClinicalRecord::with(['procedures','audits'])->get()->toJson(JSON_PRETTY_PRINT);exit;
}
if (!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(403);exit;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if ($path!=='/' && is_file($root.'/public'.$path) && str_starts_with(realpath($root.'/public'.$path),realpath($root.'/public').DIRECTORY_SEPARATOR))return false;
Illuminate\Support\Facades\Route::middleware('web')->get('/__save-test/{token}/{role}',function(string $token,string $role)use($metadata){
    abort_unless(hash_equals($metadata['token'],$token)&&in_array($role,['owner','restricted'],true),404);
    Illuminate\Support\Facades\Auth::logout();request()->session()->invalidate();request()->session()->regenerateToken();
    $user=App\Models\User::findOrFail($metadata[$role]);Illuminate\Support\Facades\Auth::login($user);
    if($user->isClinicalUser())session()->put('clinical_session_version',$user->clinicalAccess->session_version);
    request()->session()->regenerate();return redirect('/clinical-history');
})->withoutMiddleware([App\Http\Middleware\ClinicalUserBoundary::class]);
$app->handleRequest($previewRequest);
