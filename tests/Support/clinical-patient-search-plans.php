<?php

// Bounded plans on the disposable local synthetic cluster only. Never loads .env.
$root = dirname(__DIR__, 2);
$pdo = new PDO('pgsql:host=127.0.0.1;port=55459;dbname=postgres', 'clinical_search_test', '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$actual = str_replace('\\','/',$pdo->query('SHOW data_directory')->fetchColumn());
$expected = str_replace('\\','/',realpath($root.'/storage/framework/testing/clinical-search-pg-data'));
if (strcasecmp($actual,$expected)!==0) throw new RuntimeException('Not the disposable search cluster');
$pdo->exec("SET statement_timeout='5s'");
$phase=$argv[1] ?? 'baseline';
if (!in_array($phase,['baseline','after'],true)) throw new RuntimeException('Invalid phase');
$pdo->exec('CREATE SCHEMA IF NOT EXISTS clinical_search_fixture');
$pdo->exec('SET search_path=clinical_search_fixture');
if (!$pdo->query("SELECT to_regclass('patients')")->fetchColumn()) {
    $pdo->exec('CREATE TABLE patients (id BIGINT PRIMARY KEY, patient_number BIGINT UNIQUE, first_name VARCHAR(255), last_name VARCHAR(255), first_name_latin VARCHAR(255), last_name_latin VARCHAR(255), lab_display_name VARCHAR(255), phone VARCHAR(255), personal_id_hash VARCHAR(64) UNIQUE, patient_group_id BIGINT, birth_date DATE)');
    foreach (['first_name','last_name','phone','patient_group_id'] as $column) $pdo->exec("CREATE INDEX patients_{$column}_index ON patients ({$column})");
    $pdo->exec("INSERT INTO patients (id,patient_number,first_name,last_name,lab_display_name,patient_group_id,birth_date) SELECT n+1,n+1,'Synthetic'||n,'SearchFixture','Alias'||n,1,'1990-01-01'::date FROM generate_series(0,4999) n");
    $pdo->exec('ANALYZE patients');
}
$results=[];
foreach (json_decode(file_get_contents($root.'/storage/framework/testing/clinical-patient-search-plans-'.$phase.'.json'),true) as $input) {
    $times=[];
    for ($i=0;$i<7;$i++) {
        $statement=$pdo->prepare('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$input['sql']);
        $statement->execute($input['bindings']);
        $plan=json_decode($statement->fetchColumn(),true)[0];
        $times[]=$plan['Execution Time'];
    }
    sort($times);
    $results[]=['median_execution_ms'=>$times[3],'plan'=>$plan];
}
$indexes=$pdo->query("SELECT indexname,indexdef FROM pg_indexes WHERE schemaname='clinical_search_fixture' AND tablename='patients'")->fetchAll(PDO::FETCH_ASSOC);
file_put_contents($root.'/storage/framework/testing/clinical-search-pg-'.$phase.'.json',json_encode(['indexes'=>$indexes,'queries'=>$results],JSON_PRETTY_PRINT));
echo json_encode(array_column($results,'median_execution_ms')).PHP_EOL;
