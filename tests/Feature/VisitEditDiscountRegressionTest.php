<?php

use App\Models\{User, Patient, Doctor, Visit};
use App\Filament\Resources\Visits\Pages\EditVisit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('existing visit percentage uses gross and preserves payments when saved and reopened', function (string $currency) {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient = Patient::create(['first_name'=>'Synthetic','last_name'=>'Discount']);
    $doctor = Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor','is_active'=>true]);
    $visit = Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_type'=>'treatment','visit_date'=>today(),'total_price'=>14650,'currency'=>$currency]);
    $visit->treatmentCaseItems()->create(['custom_service_name'=>'Synthetic procedure','quantity'=>1,'unit_price'=>14650,'currency'=>$currency]);
    // Isolated historical receipt fixture. Do not generate cash movements.
    DB::table('payments')->insert(['visit_id'=>$visit->id,'amount'=>5000,'currency'=>$currency,'payment_method'=>'cash','payment_date'=>today()]);
    $before = DB::table('payments')->get()->toArray();
    $page = Livewire::test(EditVisit::class,['record'=>$visit->id])
        ->set('data.discount_type','percent')->set('data.discount_value',10);
    expect($page->instance()->getCurrentRemainingAmount())->toBe(8185.0);
    $page->call('save')->assertHasNoFormErrors();
    expect((float)$visit->fresh()->total_price)->toBe(14650.0)->and((float)$visit->fresh()->discount_amount)->toBe(1465.0);
    $page = Livewire::test(EditVisit::class,['record'=>$visit->id]);
    expect($page->instance()->getCurrentRemainingAmount())->toBe(8185.0);
    $page->set('data.discount_value',20);
    expect($page->instance()->getCurrentRemainingAmount())->toBe(6720.0);
    $page->set('data.discount_value',0)->call('save')->assertHasNoFormErrors();
    expect((float)$visit->fresh()->net_amount)->toBe(14650.0)->and(DB::table('payments')->get()->toArray())->toEqual($before);
    $page->set('data.discount_value',90)->call('save')->assertHasFormErrors(['discount_value']);
    expect((float)$visit->fresh()->net_amount)->toBe(14650.0)->and(DB::table('payments')->get()->toArray())->toEqual($before);
})->with(['GEL','USD']);

test('unpaid fully paid and historically overpaid visits keep existing overpayment protections', function (int $paid) {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient = Patient::create(['first_name'=>'Synthetic','last_name'=>'Payment boundary']);
    $visit = Visit::create(['patient_id'=>$patient->id,'visit_date'=>today(),'visit_type'=>'treatment','total_price'=>14650,'currency'=>'GEL']);
    if ($paid) DB::table('payments')->insert(['visit_id'=>$visit->id,'amount'=>$paid,'currency'=>'GEL','payment_method'=>'cash','payment_date'=>today()]);
    $before = DB::table('payments')->get()->toArray();
    if ($paid === 0) {
        $visit->update(['discount_type'=>'percent','discount_value'=>10]);
        expect($visit->net_amount)->toBe(13185.0);
    } else {
        try { $visit->update(['discount_type'=>'percent','discount_value'=>10]); $this->fail('Payment would exceed net amount'); }
        catch (\Illuminate\Validation\ValidationException $error) { expect($error->errors())->toHaveKey('discount_amount'); }
        expect((float)$visit->fresh()->discount_amount)->toBe(0.0);
    }
    expect(DB::table('payments')->get()->toArray())->toEqual($before);
})->with([0,14650,15000]);

test('patient profile uses the standard editor and expenses occupy a separate full width section', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient = Patient::create(['first_name'=>'Synthetic','last_name'=>'Layout']);
    $doctor = Doctor::create(['first_name'=>'Synthetic','last_name'=>'Layout','is_active'=>true]);
    $visit = Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_date'=>today(),'visit_type'=>'treatment','total_price'=>1000,'currency'=>'GEL']);
    $item = $visit->treatmentCaseItems()->create(['custom_service_name'=>'Synthetic procedure','quantity'=>1,'unit_price'=>1000,'currency'=>'GEL']);
    $direction = \App\Models\ExpenseCategory::forceCreate(['name'=>'Synthetic direction','active'=>true,'classification_dimension'=>'direction']);
    $type = \App\Models\ExpenseCategory::forceCreate(['name'=>'Synthetic type','active'=>true,'classification_dimension'=>'type','parent_id'=>$direction->id]);
    foreach (['First material','Second material'] as $name) $item->directExpenses()->create(['name'=>$name,'quantity'=>2,'amount'=>100,'currency'=>'GEL','expense_direction_id'=>$direction->id,'expense_type_id'=>$type->id]);
    app(\App\Services\ExpenseDimensions::class)->reset();
    $relation = Livewire::test(\App\Filament\Resources\Patients\RelationManagers\VisitsRelationManager::class,
        ['ownerRecord'=>$patient,'pageClass'=>\App\Filament\Resources\Patients\Pages\ViewPatient::class])->mountTableAction('visitDetails',$visit);
    $action = $relation->instance()->getMountedAction()->getExtraModalFooterActions()['editVisit'];
    expect($action->getUrl())->toBe(\App\Filament\Resources\Visits\VisitResource::getUrl('edit',['record'=>$visit]));
    $page = Livewire::test(EditVisit::class,['record'=>$visit->id]);
    $fields = $page->instance()->form->getFlatFields();
    $repeater = collect($fields)->first(fn ($field) => $field->getName()==='treatmentCaseItems');
    expect($repeater->getTableColumns())->toBeNull();
    $html = $page->html();
    expect($html)->toContain('First material','Second material','renome-visit-expenses');
    $before = $item->directExpenses()->orderBy('id')->get()->map->only(['id','name','quantity','amount','currency','expense_direction_id','expense_type_id'])->all();
    $page->call('save')->assertHasNoFormErrors();
    expect($item->directExpenses()->orderBy('id')->get()->map->only(['id','name','quantity','amount','currency','expense_direction_id','expense_type_id'])->all())->toBe($before);
    $this->actingAs(User::factory()->create(['role'=>'lab_technician']));
    $this->get(\App\Filament\Resources\Visits\VisitResource::getUrl('edit',['record'=>$visit]))->assertForbidden();
});
