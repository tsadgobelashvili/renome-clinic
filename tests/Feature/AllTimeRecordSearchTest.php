<?php

use App\Support\AllTimeSearch;
use App\Models\{User,Patient,Doctor,Visit};
use App\Filament\Resources\Visits\Pages\ListVisits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('visit search finds historical matches and clearing restores calendar selection', function () {
    $this->actingAs(User::factory()->create(['role'=>'owner']));
    $patient=Patient::create(['first_name'=>'Historical','last_name'=>'Needle']);
    $doctor=Doctor::create(['first_name'=>'Synthetic','last_name'=>'Doctor']);
    $old=Visit::create(['patient_id'=>$patient->id,'doctor_id'=>$doctor->id,'visit_type'=>'treatment','visit_date'=>today()->subDays(90),'total_price'=>0,'currency'=>'GEL']);
    $dates=['from'=>today()->toDateString(),'until'=>today()->toDateString()];
    Livewire::test(ListVisits::class)->filterTable('visit_date',$dates)->assertCanNotSeeTableRecords([$old])
        ->searchTable('Needle')->assertCanSeeTableRecords([$old])->assertSet('tableFilters.visit_date.from',$dates['from'])
        ->searchTable('')->assertCanNotSeeTableRecords([$old])->assertSet('tableFilters.visit_date.from',$dates['from']);
});

test('date bypass preserves state and recognizes column and external patient search', function () {
    $component=(object)['tableSearch'=>'  ','tableColumnSearches'=>[]];
    $data=['from'=>'2026-01-01','until'=>'2026-01-31','source'=>'external','patient'=>''];
    expect(AllTimeSearch::date($data,'from',$component))->toBe('2026-01-01');
    $component->tableColumnSearches=['notes'=>'old match'];
    expect(AllTimeSearch::date($data,'from',$component))->toBeNull()->and($data['source'])->toBe('external');
    $component->tableColumnSearches=[];$data['patient']='Named patient';
    expect(AllTimeSearch::date($data,'until',$component))->toBeNull();
    $data['patient']='';
    expect(AllTimeSearch::date($data,'until',$component))->toBe('2026-01-31');
});
