<?php
// Dedicated local PostgreSQL only; never load deployment .env or cached configuration.
$root = dirname(__DIR__,2);
$testRoot = $root.'/storage/framework/testing/compensation-pg';
$expected = realpath($testRoot.'/data');
if (PHP_SAPI !== 'cli' || getenv('CLINIC_COMPENSATION_DISPOSABLE_PG') !== 'yes' || !$expected) {
    throw new RuntimeException('Explicit opt-in and the owned disposable PostgreSQL cluster are required.');
}
@mkdir($testRoot.'/environment',0700,true);
if (!is_file($testRoot.'/test-key')) file_put_contents($testRoot.'/test-key','base64:'.base64_encode(random_bytes(32)));
foreach ([
    'APP_ENV'=>'testing','APP_KEY'=>trim(file_get_contents($testRoot.'/test-key')),
    'APP_CONFIG_CACHE'=>$testRoot.'/no-config.php','APP_ROUTES_CACHE'=>$testRoot.'/no-routes.php',
    'DB_CONNECTION'=>'pgsql','DB_HOST'=>'127.0.0.1','DB_PORT'=>'55474','DB_DATABASE'=>'renome_incremental_test',
    'DB_USERNAME'=>'codex_incremental','DB_PASSWORD'=>'','DB_URL'=>'','CACHE_STORE'=>'array',
    'SESSION_DRIVER'=>'array','QUEUE_CONNECTION'=>'sync','MAIL_MAILER'=>'array','LOG_CHANNEL'=>'null',
] as $key=>$value) { putenv($key.'='.$value); $_ENV[$key]=$_SERVER[$key]=$value; }
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->useEnvironmentPath($testRoot.'/environment');
$app->loadEnvironmentFrom('.env.synthetic-only');
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$connection = \Illuminate\Support\Facades\DB::connection();
$config = $connection->getConfig();
if ($config['host'] !== '127.0.0.1' || (int)$config['port'] !== 55474 || $config['database'] !== 'renome_incremental_test' || !empty($config['url'])
    || strcasecmp(str_replace('\\','/',$expected),str_replace('\\','/', $connection->selectOne('SHOW data_directory')->data_directory)) !== 0) {
    throw new RuntimeException('Refusing to run outside the owned disposable database.');
}
$connection->statement("SET lock_timeout = '15s'");
$connection->statement("SET statement_timeout = '30s'");
config(['clinic_compensation.incremental_receipts'=>true,'cashbox.automatic_closing_enabled'=>false,'patient_identifiers.hash_key'=>random_bytes(32)]);
\Illuminate\Support\Facades\Http::preventStrayRequests();
\Illuminate\Support\Carbon::setTestNow('2026-12-24 12:00:00');
