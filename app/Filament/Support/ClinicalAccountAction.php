<?php
namespace App\Filament\Support;
final class ClinicalAccountAction
{
 public static function make(): \Filament\Actions\Action
 {
  return \Filament\Actions\Action::make('clinicalAccount')->label('მკურნალობის ისტორიის მართვის უფლება')
   ->visible(fn($record)=>auth()->user()?->canManageOwnerModules()&&app(\App\Services\ClinicalAccountManager::class)->eligible($record))
   ->fillForm(function($record){abort_unless(auth()->user()?->canManageOwnerModules(),403);$a=app(\App\Services\ClinicalAccountManager::class)->access($record);return ['enabled'=>$a?->enabled??false,'email'=>$a?\App\Models\User::find($a->user_id)?->email:null];})
   ->schema([\Filament\Forms\Components\Checkbox::make('enabled')->label('წვდომის ჩართვა')->default(false),\Filament\Forms\Components\TextInput::make('email')->email()->required()->label('ელფოსტა'),\Filament\Forms\Components\TextInput::make('password')->password()->autocomplete('new-password')->label('პაროლი')->helperText('მინიმუმ 12 სიმბოლო. არსებული ანგარიშის ცარიელი პაროლი უცვლელი რჩება.')])
   ->action(fn($record,array $data)=>app(\App\Services\ClinicalAccountManager::class)->save($record,$data));
 }
}
