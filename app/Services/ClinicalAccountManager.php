<?php
namespace App\Services;
use App\Models\{User,Employee,Doctor,ClinicalUserAccess};
use Illuminate\Support\Facades\{DB,Hash};
final class ClinicalAccountManager
{
 public function eligible($person): bool{return $person instanceof Doctor || ($person instanceof Employee && $person->is_active);}
 public function access($person){return ClinicalUserAccess::where($person instanceof Doctor?'doctor_id':'employee_id',$person->id)->first();}
 public function save($person,array $input): User
 {
  abort_unless(auth()->user()?->canManageOwnerModules()&&$this->eligible($person),403);
  return DB::transaction(function()use($person,$input){
   $person=$person->newQuery()->lockForUpdate()->findOrFail($person->id);
   abort_unless($this->eligible($person),403);
   $access=$this->access($person);
   if($person instanceof Employee && $person->user_id && (!$access || $access->user_id!=$person->user_id))throw \Illuminate\Validation\ValidationException::withMessages(['email'=>'არსებული ERP ანგარიში მოითხოვს მფლობელის ცალკე განხილვას. როლი არ შეიცვლება.']);
   $user=$access?User::lockForUpdate()->findOrFail($access->user_id):null;
   if($user && $user->role!==User::ROLE_CLINICAL)abort(409,'არსებული ERP ანგარიშის უფლებები არ შეიცვლება.');
   $input['email']=mb_strtolower(trim($input['email']??''));
   if(User::whereRaw('LOWER(email) = ?',[$input['email']])->when($user,fn($q)=>$q->whereKeyNot($user->id))->exists())throw \Illuminate\Validation\ValidationException::withMessages(['email'=>'ელფოსტა უკვე გამოიყენება; არსებული ანგარიშის ცალკე განხილვაა საჭირო.']);
   $data=validator($input,['enabled'=>'required|boolean','email'=>['required','email','max:255',\Illuminate\Validation\Rule::unique('users')->ignore($user?->id)],'password'=>[$user?'nullable':'required','string','min:8','max:200']],['password.min'=>__('clinical.access_password_min'),'password.required'=>__('clinical.access_password_required'),'password.max'=>__('clinical.access_password_max')])->validate();
   if(filled($data['password']??null) && strlen($data['password'])>72)throw \Illuminate\Validation\ValidationException::withMessages(['password'=>'პაროლი არ უნდა აღემატებოდეს 72 ბაიტს.']);
   $attributes=['email'=>mb_strtolower(trim($data['email']))];
   if(filled($data['password']??null))$attributes['password']=Hash::make($data['password']);
   if(!$user)$user=User::create([...$attributes,'name'=>$person->full_name,'role'=>User::ROLE_CLINICAL,'is_active'=>true,'locale'=>'ka']);
   else $user->update($attributes);
   $user->forceFill(['remember_token'=>\Illuminate\Support\Str::random(60)])->save();
   $access??=new ClinicalUserAccess(['user_id'=>$user->id,$person instanceof Doctor?'doctor_id':'employee_id'=>$person->id]);
   $access->enabled=$data['enabled'];$access->session_version=($access->session_version??0)+1;$access->save();
   if($person instanceof Employee && !$person->user_id)$person->update(['user_id'=>$user->id]);
   if(config('session.driver')==='database')DB::table(config('session.table','sessions'))->where('user_id',$user->id)->delete();
   return $user;
  });
 }
}
