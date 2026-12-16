<?php

namespace App\Filament\Resources\Patients;

use App\Filament\Resources\Concerns\HasReadablePersonUrls;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Filament\Resources\Patients\Pages\EditPatient;
use App\Filament\Resources\Patients\Pages\ListPatients;
use App\Filament\Resources\Patients\Pages\ManagePatientTreatmentPlans;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Filament\Resources\Patients\RelationManagers\LabCasesRelationManager;
use App\Filament\Resources\Patients\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\VisitsRelationManager;
use App\Filament\Resources\Patients\Schemas\PatientForm;
use App\Filament\Resources\Patients\Schemas\PatientInfolist;
use App\Filament\Resources\Patients\Tables\PatientsTable;
use App\Models\Patient;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class PatientResource extends Resource
{
    use HasReadablePersonUrls;

    protected static ?string $model = Patient::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|\UnitEnum|null $navigationGroup = 'კლინიკა';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'full_name';

    protected static ?string $modelLabel = 'პაციენტი';

    protected static ?string $pluralModelLabel = 'პაციენტები';

    protected static ?string $navigationLabel = 'პაციენტები';

    public static function form(Schema $schema): Schema
    {
        return PatientForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return PatientInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PatientsTable::configure($table);
    }

    public static function getRelations(): array
    {
        if(auth()->user()?->isClinicalUser())return [\App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager::class];
        return [
            VisitsRelationManager::class,
            PaymentsRelationManager::class,
            LabCasesRelationManager::class,
            \App\Filament\Resources\Patients\RelationManagers\ClinicalHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPatients::route('/'),
            'create' => CreatePatient::route('/create'),
            'view' => ViewPatient::route('/{record}'),
            'edit' => EditPatient::route('/{record}/edit'),
            'treatment-plans' => ManagePatientTreatmentPlans::route('/{record}/treatment-plans'),
        ];
    }
    public static function shouldRegisterNavigation(): bool {return !auth()->user()?->isClinicalUser() && parent::shouldRegisterNavigation();}
}
