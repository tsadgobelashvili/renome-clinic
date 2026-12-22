<?php
namespace App\Filament\Support;
final class ClinicalAccountAction
{
 public static function make(): \Filament\Actions\Action
 {
  return \Filament\Actions\Action::make('clinicalAccount')->label('მკურნალობის ისტორიის მართვის უფლება')
   ->visible(fn($record)=>auth()->user()?->canManageOwnerModules()&&app(\App\Services\ClinicalAccountManager::class)->eligible($record))
   ->fillForm(function($record){abort_unless(auth()->user()?->canManageOwnerModules(),403);$a=app(\App\Services\ClinicalAccountManager::class)->access($record);return ['enabled'=>$a?->enabled??false,'email'=>$a?\App\Models\User::find($a->user_id)?->email:null];})
   ->schema([\Filament\Forms\Components\Checkbox::make('enabled')->label('წვდომის ჩართვა')->default(false),\Filament\Forms\Components\TextInput::make('email')->email()->required()->label('ელფოსტა'),\Filament\Forms\Components\TextInput::make('password')->password()->autocomplete('new-password')->label('პაროლი')->helperText(__('clinical.access_password_help'))->minLength(8)->maxLength(200)->required(fn ($record) => !app(\App\Services\ClinicalAccountManager::class)->access($record))->validationMessages(['min'=>__('clinical.access_password_min'),'required'=>__('clinical.access_password_required'),'max'=>__('clinical.access_password_max')])])
   ->action(fn($record,array $data)=>app(\App\Services\ClinicalAccountManager::class)->save($record,$data));
 }
}
