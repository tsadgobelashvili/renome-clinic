<?php
use App\Support\ClinicalJawQuantities as J;
use Illuminate\Validation\ValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\{User,Patient,Doctor,ClinicalOption};
use App\Services\{ClinicalRecordWriter,ClinicalHistoryReader,ClinicalRecordExport,ClinicalHistoryExportService};
use Illuminate\Support\Str;
uses(RefreshDatabase::class);
test('optional free text implant and bone materials save reopen correct and export without catalog entries',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Products']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $writer=app(ClinicalRecordWriter::class);$rows=[
        ['direction'=>'surgery','type'=>'implantation','quantity'=>8,'manufacturer_name'=>'Original System Alpha'],
        ['direction'=>'surgery','type'=>'sinus_lift','side'=>'right','graft_name'=>'Original Bone Beta'],
        ['direction'=>'surgery','type'=>'augmentation','jaw'=>'upper'],
    ];
    $record=$writer->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>$rows]);
    expect(ClinicalOption::count())->toBe(0);
    $form=$writer->formData($record);expect($form['procedures'][0]['manufacturer_name'])->toBe('Original System Alpha')->and($form['procedures'][1]['graft_name'])->toBe('Original Bone Beta');
    $form['procedures'][2]['graft_name']='Original Material Gamma';$record=$writer->save($form,$record->id);
    $entry=app(ClinicalHistoryReader::class)->query($p->id)->sole();$export=app(ClinicalRecordExport::class);$context=$export->context($p,$entry->entry_key);
    foreach(['ka','en'] as $lang){
        $doc=$export->document($p,$entry->entry_key,$lang,['fingerprint'=>$context['fingerprint'],'confirmed'=>true,'patient_name'=>'Synthetic Products','doctor_name'=>'Synthetic Doctor']);
        $text=json_encode($doc);foreach(['Original System Alpha','Original Bone Beta','Original Material Gamma'] as $name)expect($text)->toContain($name);
        file_put_contents(storage_path('framework/testing/clinical-history/manual-products-'.$lang.'.pdf'),app(ClinicalHistoryExportService::class)->render($doc)->getContent());
    }
    $form=$writer->formData($record);$form['procedures'][0]['manufacturer_name']='';$form['procedures'][1]['graft_name']='';$writer->save($form,$record->id);
    expect($writer->formData($record->fresh())['procedures'][0]['manufacturer_name'])->toBe('')->and(ClinicalOption::count())->toBe(0);
});

test('historical catalog product snapshots survive reopening and allow replacement with optional text',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Legacy']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $m=ClinicalOption::create(['category'=>'manufacturer','name'=>'Historical System']);$g=ClinicalOption::create(['category'=>'graft','name'=>'Historical Bone']);
    $writer=app(ClinicalRecordWriter::class);$record=$writer->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[
        ['direction'=>'surgery','type'=>'implantation','quantity'=>2,'manufacturer_id'=>$m->id],['direction'=>'surgery','type'=>'sinus_lift','side'=>'both','graft_id'=>$g->id],
    ]]);
    $form=$writer->formData($record);$form['notes']='Unrelated correction';$record=$writer->save($form,$record->id);
    expect($record->procedures[0]->details['manufacturer_id'])->toBe($m->id)->and($record->procedures[1]->details['graft_name'])->toBe('Historical Bone');
    $form=$writer->formData($record);$form['procedures'][0]['manufacturer_name']='Manual Replacement';$form['procedures'][1]['graft_name']='';$record=$writer->save($form,$record->id);
    expect($record->procedures[0]->details['manufacturer_name'])->toBe('Manual Replacement')->and($record->procedures[0]->details)->not->toHaveKey('manufacturer_id')
        ->and($record->procedures[1]->details)->not->toHaveKey('graft_id')->and(ClinicalOption::count())->toBe(2)->and($record->audits()->count())->toBe(3);
});
test('implant jaw totals handle one or both jaws without creating tooth positions',function($u,$l,$total){
    $row=J::normalize('implantation',['jaw_mode'=>true,'upper_quantity'=>$u,'lower_quantity'=>$l,'quantity'=>999,'teeth'=>[]]);
    expect($row['quantity'])->toBe($total)->and($row['teeth'])->toBe([]);
})->with([[2,null,2],[null,6,6],[4,4,8],[6,4,10]]);
test('implant and crown totals allow manual entry and derive from either jaw without inventing missing jaws',function(){
    expect(J::normalize('implantation',['quantity'=>8,'jaw_mode'=>true])['quantity'])->toBe(8);
    expect(J::normalize('zirconia',['quantity'=>24])['quantity'])->toBe(24);
    $r=J::normalize('zirconia',['quantity'=>24,'upper_quantity'=>12]);expect($r['quantity'])->toBe(12)->and($r)->not->toHaveKey('lower_quantity');
    expect(J::normalize('temporary_crown',['quantity'=>99,'upper_quantity'=>12,'lower_quantity'=>12])['quantity'])->toBe(24);
    expect(J::normalize('temporary_crown',['quantity'=>14,'upper_quantity'=>14])['quantity'])->toBe(14);
});
test('jaw quantities reject missing implants invalid values and inconsistent teeth',function($type,$input){
    expect(fn()=>J::normalize($type,$input))->toThrow(ValidationException::class);
})->with([
    ['implantation',['jaw_mode'=>true,'quantity'=>0]],['implantation',['jaw_mode'=>true,'upper_quantity'=>0]],['implantation',['upper_quantity'=>1.5]],
    ['zirconia',['quantity'=>0]],['implantation',['upper_quantity'=>1,'teeth'=>['14','15']]],['implantation',['upper_quantity'=>2,'teeth'=>['34']]],
    ['denture',[]],['implant_denture',['jaw'=>'custom']],['zirconia',['quantity'=>4,'upper_quantity'=>3,'teeth'=>['34','35']]],
]);
test('denture jaws determine one or two constructions',function($jaw,$q){
    foreach(['denture','implant_denture'] as $type)expect(J::normalize($type,['jaw'=>$jaw])['quantity'])->toBe($q);
})->with([['upper',1],['lower',1],['both',2]]);
test('new clinical procedures save and render consistent bilingual jaw data',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Jaw Demo']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $m=ClinicalOption::create(['category'=>'manufacturer','name'=>'System']);
    $record=app(ClinicalRecordWriter::class)->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[
        ['direction'=>'surgery','type'=>'implantation','jaw_mode'=>true,'upper_quantity'=>6,'lower_quantity'=>4,'manufacturer_id'=>$m->id],
        ['direction'=>'orthopedics','type'=>'zirconia','quantity'=>24,'upper_quantity'=>12,'lower_quantity'=>12],
        ['direction'=>'orthopedics','type'=>'temporary_crown','quantity'=>14,'upper_quantity'=>14],
        ['direction'=>'orthopedics','type'=>'denture','jaw'=>'upper'],['direction'=>'orthopedics','type'=>'implant_denture','jaw'=>'both'],
    ]]);
    expect($record->procedures->pluck('details.quantity')->all())->toBe([10,24,14,1,2]);
    $entry=app(ClinicalHistoryReader::class)->query($p->id)->sole();$export=app(ClinicalRecordExport::class);$context=$export->context($p,$entry->entry_key);
    foreach(['ka','en'] as $lang){
        $doc=$export->document($p,$entry->entry_key,$lang,['fingerprint'=>$context['fingerprint'],'patient_name'=>'Synthetic Jaw Demo','doctor_name'=>'Synthetic Doctor','confirmed'=>true,'translations'=>[]]);
        expect($doc['visits'][0]['procedures'][0]['quantity'])->toBe(10)->and(implode(' ',$doc['visits'][0]['procedures'][0]['details']))->toContain($lang==='ka'?'ზედა 6, ქვედა 4':'Upper 6, Lower 4');
        $pdf=app(ClinicalHistoryExportService::class)->render($doc);file_put_contents(storage_path('framework/testing/clinical-history/jaw-demo-'.$lang.'.pdf'),$pdf->getContent());
    }
});

test('unchanged historical partial jaw totals survive unrelated correction and an explicit jaw edit recalculates',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Historical']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $writer=app(ClinicalRecordWriter::class);$record=$writer->save(['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[
        ['direction'=>'orthopedics','type'=>'zirconia','quantity'=>24],
    ]]);
    $procedure=$record->procedures->sole();$procedure->update(['details'=>[...$procedure->details,'upper_quantity'=>12]]);
    $form=$writer->formData($record);$form['notes']='Unrelated correction';$record=$writer->save($form,$record->id);
    expect($record->procedures->sole()->details['quantity'])->toBe(24)->and($record->procedures->sole()->details)->not->toHaveKey('lower_quantity');
    $form=$writer->formData($record);$form['procedures'][0]['upper_quantity']=10;$record=$writer->save($form,$record->id);
    expect($record->procedures->sole()->details['quantity'])->toBe(10);
    $form=$writer->formData($record);$form['procedures'][0]['upper_quantity']='';$form['procedures'][0]['quantity']=24;
    $record=$writer->save($form,$record->id);expect($record->procedures->sole()->details['quantity'])->toBe(24)->and($record->procedures->sole()->details)->not->toHaveKey('upper_quantity');
});

test('new orthopedic links preserve confirmation capacity audit and source laboratory rows',function(){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Linked']);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $case=\App\Models\LabCase::create(['patient_id'=>$p->id,'doctor_id'=>$d->id,'case_date'=>today()->toDateString(),'status'=>'completed','source'=>'clinic']);
    $job=$case->mainWorks()->create(['material'=>'zircon','quantity'=>24]);
    $before=\Illuminate\Support\Facades\DB::table('lab_main_works')->where('id',$job->id)->first();
    $input=['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[
        ['direction'=>'orthopedics','type'=>'zirconia','quantity'=>24,'upper_quantity'=>12,'lower_quantity'=>12,'lab_links'=>[
            ['lab_main_work_id'=>$job->id,'quantity'=>24,'material'=>'ცირკონი','confirmed'=>false],
        ]],
    ]];
    $writer=app(ClinicalRecordWriter::class);
    expect(fn()=>$writer->save($input))->toThrow(ValidationException::class);
    $input['procedures'][0]['lab_links'][0]['confirmed']=true;$record=$writer->save($input);
    expect($record->procedures->sole()->labLinks->sole()->stage)->toBe('permanent');
    $duplicate=$input;$duplicate['request_key']=(string)Str::uuid();expect(fn()=>$writer->save($duplicate))->toThrow(ValidationException::class);
    $form=$writer->formData($record);$form['procedures'][0]['upper_quantity']=10;$form['procedures'][0]['lower_quantity']=14;
    $updated=$writer->save($form,$record->id);
    expect($updated->procedures->sole()->details['upper_quantity'])->toBe(10)
        ->and(\App\Models\ClinicalRecordAudit::where('clinical_record_id',$record->id)->count())->toBe(2)
        ->and(\Illuminate\Support\Facades\DB::table('lab_main_works')->where('id',$job->id)->first())->toEqual($before);
});

test('shared main and patient forms create and correct jaw quantities for both patient groups',function($group){
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $g=\App\Models\PatientGroup::firstOrCreate(['slug'=>$group],['name'=>$group]);
    $p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Profile','patient_group_id'=>$g->id]);$d=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $m=ClinicalOption::create(['category'=>'manufacturer','name'=>'System']);
    $input=['patient_id'=>$p->id,'doctor_id'=>$d->id,'treatment_date'=>today()->toDateString(),'request_key'=>(string)Str::uuid(),'procedures'=>[
        ['direction'=>'surgery','type'=>'implantation','jaw_mode'=>true,'upper_quantity'=>2,'manufacturer_id'=>$m->id],
    ]];
    $main=\Livewire\Livewire::test(\App\Filament\Pages\ClinicalHistory::class);
    $main->callTableAction('addClinical',data:$input)->assertHasNoTableActionErrors();
    $record=\App\Models\ClinicalRecord::where('patient_id',$p->id)->sole();
    $entry=app(ClinicalHistoryReader::class)->query($p->id)->sole();
    $profile=\Livewire\Livewire::test(\App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager::class,['ownerRecord'=>$p,'pageClass'=>\App\Filament\Resources\Patients\Pages\ViewPatient::class]);
    $profile->assertCanSeeTableRecords([$entry])->mountTableAction('viewClinical',$entry);
    expect($profile->instance()->getMountedAction()->getModalContent()->render())->toContain('data-clinical-details-table');
    $profile->unmountTableAction();
    $form=app(ClinicalRecordWriter::class)->formData($record);$form['procedures'][0]['lower_quantity']=3;
    $profile->callTableAction('editClinical',$entry,data:$form)->assertHasNoTableActionErrors();
    expect($record->fresh()->procedures->sole()->details['quantity'])->toBe(5);
    $input['request_key']=(string)Str::uuid();$input['procedures']=[['direction'=>'orthopedics','type'=>'denture','jaw'=>'both']];
    $profile->callTableAction('addClinical',data:$input)->assertHasNoTableActionErrors();
    expect(\App\Models\ClinicalRecord::where('patient_id',$p->id)->count())->toBe(2);
    $entry=app(ClinicalHistoryReader::class)->query($p->id)->where('source_id',$record->id)->sole();
    $main->mountTableAction('viewClinical',$entry);
    expect($main->instance()->getMountedAction()->getModalContent()->render())->toContain('data-clinical-details-table');
})->with(['clinic','israel-partner']);
