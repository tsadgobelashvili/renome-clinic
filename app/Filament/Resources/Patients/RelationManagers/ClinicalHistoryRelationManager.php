<?php
namespace App\Filament\Resources\Patients\RelationManagers;

use App\Filament\Support\ClinicalHistoryTable;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ClinicalHistoryRelationManager extends RelationManager
{
    use \App\Filament\Support\InteractsWithClinicalPatientContext;
    protected static string $relationship = 'clinicalRecords';
    public ?string $clinicalTooth = null;
    public function updatedClinicalTooth(): void { $this->resetPage($this->getTablePaginationPageName()); }
    public static function getTitle(Model $ownerRecord, string $pageClass): string { return __('clinical.title'); }
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool { return auth()->user() && \App\Support\ClinicalFeatureAccess::allows(auth()->user()) && auth()->user()->canViewClinicalHistory(); }
    public function table(Table $table): Table
    {
        \Illuminate\Support\Facades\Gate::authorize('view',$this->getOwnerRecord());
        return ClinicalHistoryTable::configure($table->relationship(null), $this->getOwnerRecord())->header(fn()=>view('filament.clinical.patient-history-header',['clinicalHeaderActions'=>$this->getTable()->getHeaderActions()]));
    }
}
