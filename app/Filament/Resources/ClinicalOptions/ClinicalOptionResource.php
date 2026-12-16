<?php
namespace App\Filament\Resources\ClinicalOptions;

use App\Models\ClinicalOption;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;

class ClinicalOptionResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $model = ClinicalOption::class;
    protected static string|\UnitEnum|null $navigationGroup = 'კლინიკა';
    protected static ?int $navigationSort = 28;
    public static function getNavigationLabel(): string { return __('clinical.options'); }
    public static function getModelLabel(): string { return __('clinical.options'); }
    public static function form(Schema $schema): Schema
    {
        return $schema->components([Select::make('category')->label(__('clinical.option_category'))->options(__('clinical.option_categories'))->required()->in(['manufacturer', 'graft'])->disabled(fn ($record) => $record !== null)->dehydrated(),
            TextInput::make('name')->label(__('clinical.option_name'))->required()->maxLength(150), Toggle::make('is_active')->label(__('clinical.active'))->default(true)]);
    }
    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('category')->label(__('clinical.option_category'))->formatStateUsing(fn ($state) => __('clinical.option_categories.'.$state)),
            TextColumn::make('name')->label(__('clinical.option_name'))->searchable(), IconColumn::make('is_active')->label(__('clinical.active'))->boolean()])
            ->headerActions([CreateAction::make()])->recordActions([EditAction::make()]);
    }
    public static function getPages(): array { return ['index' => Pages\ManageClinicalOptions::route('/')]; }
}
