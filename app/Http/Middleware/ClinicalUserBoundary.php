<?php
namespace App\Http\Middleware;
final class ClinicalUserBoundary
{
 public function handle($request,\Closure $next){
  $u=auth()->user();if(!$u?->isClinicalUser())return $next($request);
  $access=$u->clinicalAccess()->first();
  if(!$u->hasClinicalAccess() || $request->session()->get('clinical_session_version')!==$access?->session_version){auth()->logout();$request->session()->invalidate();abort(403);}
  $path='/'.$request->path();
  if($request->is('livewire*/update')){
   foreach($request->input('components',[]) as $c){$snapshot=json_decode($c['snapshot']??'',true);$this->check('/'.ltrim($snapshot['memo']['path']??'', '/'));}
  }else $this->check($path);
  return $next($request);
 }
 private function check(string $path): void {abort_unless(preg_match('~^/(?:clinical-history|partner-patients(?:/\d+)?|patients/(?:[^/]+-)?\d+|patients/\d+/clinical-history/pdf|patients/\d+/clinical-record/[^/]+/pdf/(?:ka|en)|profile|logout)$~u',$path),403);}
}
