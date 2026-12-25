<?php
require __DIR__.'/IncrementalCompensationPostgresBootstrap.php';
set_exception_handler(function(Throwable $e){fwrite(STDERR,$e->getMessage()." at ".$e->getFile().":".$e->getLine());exit(1);});
use App\Services\DoctorCompensationCalculator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
function presentCheck(bool $pass,string $message): void {if(!$pass)throw new RuntimeException($message);}
$out=base_path('storage/framework/testing/compensation-presentation');
@mkdir($out,0700,true);
$style='/app.css';
$build=getenv('COMPENSATION_PRESENTATION_BUILD') ?: public_path('build');
$manifest=is_file($build.'/manifest.json') ? json_decode(file_get_contents($build.'/manifest.json'),true) : [];
if(isset($manifest['resources/css/filament/admin/theme.css']['file'])){
    @mkdir($out.'/assets',0700,true);
    foreach(glob($build.'/assets/*') as $asset)if(in_array(pathinfo($asset,PATHINFO_EXTENSION),['css','woff','woff2','ttf'],true))copy($asset,$out.'/assets/'.basename($asset));
    $style='/'.$manifest['resources/css/filament/admin/theme.css']['file'];
}
$row=['source_type'=>'visit','visit_id'=>1111,'source_key'=>'visit-1111','visit_date'=>'27.11.2026','patient'=>'Synthetic patient',
    'patient_group_name'=>'Clinic','currency'=>'GEL','total_value'=>14650,'work_total'=>14650,'final_payable'=>11720,'discount_total'=>2930,
    'paid_total'=>6720,'cumulative_paid_total'=>11720,'outstanding_total'=>0,'expense_total'=>0,'cumulative_expense_total'=>4200,'base_total'=>6720,
    'doctor_share'=>3359.99,'counterpart_share'=>3359.99,'receipt_based'=>true,'receipt_dates'=>['2026-11-27','2026-12-21'],
    'carry_forward_compensation'=>0,'period_compensation'=>3359.99,'period_mathematical_doctor_entitlement'=>3360,
    'owner_split'=>false,'owner_split_override'=>null,'owner_review_reasons'=>[],'historical_rounding_information'=>null,
    'accepted_expense_evidence'=>[['procedure_id'=>1231,'approval_id'=>1,'amount_minor'=>420000]],
    'items'=>[['id'=>1231,'name'=>'Synthetic implant work','quantity'=>7,'applied_percentage'=>50,'previous_compensation'=>400.01,
        'expenses'=>[['id'=>1,'name'=>'Synthetic expense','amount'=>4200]]]]];
$blocked=array_replace($row,['visit_id'=>635,'source_key'=>'visit-635','patient'=>'Synthetic review case','doctor_share'=>0,'counterpart_share'=>0,
    'period_compensation'=>0,'period_mathematical_doctor_entitlement'=>0,'owner_review_reasons'=>['procedure_eligibility_changed']]);
$info=array_replace($row,['visit_id'=>1045,'source_key'=>'visit-1045','patient'=>'Synthetic historical case','doctor_share'=>0,'counterpart_share'=>0,'owner_review_reasons'=>[],
    'period_compensation'=>0,'period_mathematical_doctor_entitlement'=>0,
    'historical_rounding_information'=>['doctor_difference_minor'=>1,'counterpart_difference_minor'=>1]]);
$settled=array_replace($row,['visit_id'=>9001,'source_key'=>'visit-9001','patient'=>'Synthetic settled case','doctor_share'=>0,'counterpart_share'=>0]);
$counterpart=array_replace($row,['visit_id'=>9002,'source_key'=>'visit-9002','patient'=>'Synthetic counterpart case','doctor_share'=>0,'counterpart_share'=>12.50]);
$approval=array_replace($settled,['visit_id'=>9003,'source_key'=>'visit-9003','patient'=>'Synthetic approval case',
    'items'=>[['id'=>9003,'name'=>'Approval work','requires_salary_approval'=>true,'potential_doctor_share'=>40]]]);
$report=['details'=>[$row,$blocked,$info,$settled,$counterpart,$approval],'patient_group'=>'clinic','percentage'=>50,'owner_split_preview'=>[],'owner_split_income'=>[],
    'totals'=>['GEL'=>['total_value'=>14650,'paid_total'=>11720,'outstanding_total'=>0,'expense_total'=>0,'base_total'=>6720,'doctor_share'=>3359.99]]];
$options=DoctorCompensationCalculator::selectableVisitRows($report)->mapWithKeys(fn($r)=>[$r['visit_id']=>$r['patient']])->all();
presentCheck(!isset($options[635]) && !isset($options[1045]) && isset($options[1111]) && isset($options[9002]),'Blocked/default selection changed');
$state=[
    'report'=>$report,'visitRows'=>$report['details'],'ownerSplitEligible'=>false,'cutoffVisitId'=>null,'lastSettled'=>[],
    'getStatePath'=>fn()=>'data.selected_visit_ids','getOptions'=>fn()=>$options,'applyStateBindingModifiers'=>fn($x)=>$x,
    'errors'=>(new ViewErrorBag)->put('default',new MessageBag),
    'approvalStatePath'=>'data.approved_full_discount_item_ids',
];
$staff=['key'=>'doctor-1','id'=>1,'type'=>'doctor','source'=>'clinic','name'=>'Synthetic doctor','role'=>'Doctor',
    'sources'=>['clinic'=>['GEL'=>3359.99],'israeli'=>['GEL'=>200]],'payday'=>null,'payment_method'=>'bank_transfer','compensation_review_required'=>true];
$passes=0;
foreach(['ka'=>'ხელფასი','en'=>'Salary'] as $locale=>$salary){
    app()->setLocale($locale);
    $html=view('filament.resources.doctors.salary-calculation-modal',$state)->render();
    $doc=new DOMDocument;@$doc->loadHTML('<?xml encoding="UTF-8">'.$html);$xp=new DOMXPath($doc);
    presentCheck(str_contains($html,$salary) && !str_contains($html,'ექიმის წილი'),'Salary heading not localized');
    presentCheck($xp->query('//details[@data-salary-accounting-details and not(@open)]')->length===1,'Accounting details not collapsed');
    presentCheck($xp->query('//table/tbody/tr')->length===2,'Only payable rows should be visible');
    presentCheck(str_contains($html,'wire:key="salary-row-visit-1111"'),'Historical residual lost');
    presentCheck(str_contains($html,'wire:key="salary-row-visit-9002"'),'Counterpart obligation lost');
    presentCheck(str_contains($html,'Visit #635') && str_contains($html,'Visit #1045'),'Review or historical details lost');
    presentCheck(str_contains($html,'discount-salary-approval-9003') && !str_contains($html,'salary-row-visit-9003'),'Separate approval controls lost');
    presentCheck(!str_contains($html,'salary-row-visit-9001'),'Settled cash allocations should not appear as payable');
    foreach([1,2] as $index){
        $cell=$xp->query('//table/tbody/tr['.$index.']/td[last()]')->item(0);
        presentCheck($cell && $cell->getElementsByTagName('div')->length===0,'Salary cell contains expanded accounting breakdown');
        $receiptText=$xp->query('//table/tbody/tr['.$index.']/td[2]')->item(0)->textContent;
        presentCheck(!str_contains($receiptText,'2026-12-21'),'Receipt breakdown expands date cell');
    }
    presentCheck($xp->query('//table/tbody/tr[1]/td[1]//input[@disabled]')->length===0,'Eligible checkbox disabled');
    presentCheck($xp->query('//table/tbody/tr[2]/td[1]//input[@disabled]')->length===0,'Counterpart checkbox disabled');
    foreach([$blocked,$info] as $protected){
        $checkbox=view('filament.resources.doctors.visit-salary-checkbox',[...$state,'row'=>$protected])->render();
        presentCheck(str_contains($checkbox,'disabled'),'Hidden review rows must remain protected');
    }
    presentCheck(str_contains($xp->query('//table/tbody/tr[1]/td[8]/div/div[1]')->item(0)->textContent,'4,200.00')
        && str_contains($html,'saveSalaryExpense') && str_contains($html,'deleteSalaryExpense'),'Applicable expense or editor lost');
    presentCheck($xp->query('//table/tbody/tr//*[@role="img"]')->length===0,'Review warning leaked into payable list');
    $overview=view('filament.pages.partials.salary-staff-table',['staffTypeFilter'=>'doctors','staffRows'=>[$staff],'salaryTotals'=>null])->render();
    presentCheck(!str_contains($overview,'role="alert"') && str_contains($overview,'title="'.e(__('clinic-compensation.review')).'"'),'Overview warning is not a tooltip');
    presentCheck(str_contains($overview,'3,359.99') && str_contains($overview,'200.00'),'Clinic/Israeli totals changed');
    $employee=['key'=>'employee-2','id'=>2,'type'=>'employee','can_open'=>false,'source'=>'clinic','name'=>'Synthetic employee','role'=>'Employee',
        'salary_configured'=>true,'amounts'=>['GEL'=>800],'required_amounts'=>['GEL'=>1000],'payday'=>null,'payment_method'=>'bank_transfer'];
    $employeeHtml=view('filament.pages.partials.salary-staff-table',['staffTypeFilter'=>'employees','staffRows'=>[$employee],'salaryTotals'=>null])->render();
    presentCheck(str_contains($employeeHtml,'800.00') && str_contains($employeeHtml,'1,000.00'),'Employee layout lost amounts');
    file_put_contents($out.'/'.$locale.'.html','<!doctype html><html lang="'.$locale.'"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="'.$style.'"><style>body{background:#f3f4f6;margin:0;padding:24px}[x-cloak]{display:none!important} main{max-width:1232px;margin:auto;background:white;padding:24px;border-radius:12px} .preview-overview{margin-bottom:24px}</style><main><div class="preview-overview">'.$overview.'</div>'.$html.'</main></html>');
    echo "PASS $locale compact overview, modal, details, expenses and checkbox protections\n";$passes++;
}
copy(public_path('css/filament/filament/app.css'),$out.'/app.css');
echo "Passed $passes bilingual presentation scenarios; synthetic HTML: $out\n";
