<?php
namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\AuthorizesPageAccess;
use App\Filament\Support\ClinicalHistoryTable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class ClinicalHistory extends Page implements HasTable
{
    use AuthorizesPageAccess, InteractsWithTable, \App\Filament\Support\InteractsWithClinicalPatientContext;
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;
    protected static string|\UnitEnum|null $navigationGroup = 'კლინიკა';
    protected static ?int $navigationSort = 27;
    protected string $view = 'filament.clinical.page';
    public static function getNavigationLabel(): string { return __('clinical.title'); }
    public function getTitle(): string { return __('clinical.title'); }
    public function table(Table $table): Table { return ClinicalHistoryTable::configure($table); }
}
