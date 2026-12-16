<?php
use App\Models\{User,Patient,ClinicalRecord,ClinicalOption};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager;
use App\Filament\Resources\Patients\Pages\ViewPatient;
uses(RefreshDatabase::class);
test('temporary clinical isolation preserves underlying permissions and existing patient access',function($role){
    $u=User::factory()->create(['role'=>$role]);$this->actingAs($u);$p=Patient::create(['first_name'=>'Synthetic','last_name'=>'Isolation']);
    $owner=$role===User::ROLE_OWNER;
    expect(Gate::allows('viewAny',ClinicalRecord::class))->toBe($owner)
        ->and(Gate::allows('create',ClinicalRecord::class))->toBe($owner)
        ->and(Gate::allows('viewAny',ClinicalOption::class))->toBe($owner)
        ->and(Gate::allows('exportClinicalHistory',$p))->toBe($owner)
        ->and(ClinicalHistoryRelationManager::canViewForRecord($p,ViewPatient::class))->toBe($owner);
    if(!$owner){$this->get('/clinical-history')->assertForbidden();$this->get('/clinical-options')->assertForbidden();$this->get(route('patients.clinical-history.pdf',$p))->assertForbidden();}
    if(in_array($role,['owner','administrator','assistant']))expect(Gate::allows('view',$p))->toBeTrue();
    if($role==='assistant')expect($u->canWriteClinicalHistory())->toBeTrue();
})->with(['owner','administrator','assistant','lab_technician']);

test('a mounted clinical editor rejects requests after owner access is revoked', function () {
    $owner = User::factory()->create(['role' => User::ROLE_OWNER]);
    $page = \Livewire\Livewire::actingAs($owner)->test(\App\Filament\Pages\ClinicalHistory::class)
        ->mountTableAction('addClinical');
    $owner->update(['role' => User::ROLE_ASSISTANT]);
    \Livewire\Livewire::actingAs($owner->fresh());
    $page->call('callMountedAction')->assertForbidden();
    expect(ClinicalRecord::count())->toBe(0);
});

test('inactive owners cannot enter clinical history or export it', function () {
    $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER, 'is_active' => false]));
    $patient = Patient::create(['first_name' => 'Synthetic', 'last_name' => 'Inactive owner']);
    expect(Gate::allows('create', ClinicalRecord::class))->toBeFalse()
        ->and(Gate::allows('viewAny', ClinicalOption::class))->toBeFalse();
    $this->get('/clinical-history')->assertForbidden();
    $this->get('/clinical-options')->assertForbidden();
    $this->get(route('patients.clinical-history.pdf', $patient))->assertForbidden();
});
