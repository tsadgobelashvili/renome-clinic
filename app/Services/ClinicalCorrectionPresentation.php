<?php
namespace App\Services;

final class ClinicalCorrectionPresentation
{
    public function present(array $audits): array
    {
        $result=[];
        foreach($audits as $audit){
            if($audit['action']==='created'||empty($audit['before']))continue;
            $before=$this->fields($audit['before']);$after=$this->fields($audit['after']??[]);$changes=[];
            foreach(array_unique([...array_keys($before),...array_keys($after)]) as $field)
                if(($before[$field]??'')!==($after[$field]??''))$changes[]=['field'=>$field,'before'=>$before[$field]??'—','after'=>$after[$field]??'—'];
            if($audit['action']==='association_correction' && str_starts_with($audit['after']['reason']??'',__('clinical.association_released')))
                $changes[]=['field'=>'ლაბორატორიული კავშირი','before'=>'დადასტურებული','after'=>'გაუქმებული'];
            if($changes)$result[]=['date'=>$audit['date'],'actor'=>$audit['actor']?:'არ არის მითითებული','reason'=>preg_replace('/#\d+/u','',$audit['after']['reason']??'მიზეზი არ არის მითითებული'),'changes'=>$changes];
        }
        return $result;
    }
    private function fields(array $data): array
    {
        $fields=[];
        foreach(['patient_id'=>['პაციენტი',\App\Models\Patient::class],'doctor_id'=>['ექიმი',\App\Models\Doctor::class]] as $key=>[$label,$model])
            if(isset($data[$key]))$fields[$label]=$model::find($data[$key])?->full_name??'არ არის ხელმისაწვდომი';
        if(isset($data['treating_employee_id'])) $fields[__('clinical.doctor', [], 'ka')] = \App\Models\Employee::find($data['treating_employee_id'])?->full_name ?? '—';
        foreach(['treatment_date'=>'თარიღი','notes'=>'კლინიკური შენიშვნები','recommendations'=>'შემდგომი რეკომენდაციები'] as $key=>$label)
            if(filled($data[$key]??null))$fields[$label]=$key==='treatment_date'?\Carbon\Carbon::parse($data[$key])->format('d.m.Y'):(string)$data[$key];
        foreach($data['procedures']??[] as $index=>$p){
            $prefix='პროცედურა '.($index+1).' · ';
            $fields[$prefix.'სახეობა']=__('clinical.procedures.'.$p['type'],[],'ka');
            if(isset($p['direction']))$fields[$prefix.'მიმართულება']=__('clinical.directions.'.$p['direction'],[],'ka');
            $d=$p['details']??[];
            if(array_key_exists('source_confirmed',$d))$fields[$prefix.'თერაპიის კლასიფიკაციის დადასტურება']=$d['source_confirmed']?'დიახ':'არა';
            foreach(['treatment_date'=>'თარიღი','quantity'=>'რაოდენობა','upper_quantity'=>'ზედა ყბა','lower_quantity'=>'ქვედა ყბა','teeth'=>'კბილები','manufacturer_name'=>'იმპლანტის სისტემა','graft_name'=>'ძვლის შემცვლელი მასალა','material'=>'მასალა','notes'=>'კლინიკური შენიშვნები','description'=>'აღწერა','location'=>'მდებარეობა','diameter'=>'დიამეტრი','length'=>'სიგრძე','implant_sizes'=>'ზომები'] as $key=>$label){
                if(!filled($d[$key]??null))continue;
                $v=$d[$key];if($key==='teeth')$v=implode(', ',$v);
                if($key==='treatment_date')$v=\Carbon\Carbon::parse($v)->format('d.m.Y');
                $fields[$prefix.$label]=(string)$v;
            }
            foreach(['jaw'=>'jaws','side'=>'sides'] as $key=>$group)if(filled($d[$key]??null))$fields[$prefix.($key==='jaw'?'ყბა':'მხარე')]=__('clinical.'.$group.'.'.$d[$key],[],'ka');
            foreach($p['lab_links']??[] as $i=>$link){$s=$link['snapshot']??[];$fields[$prefix.'ლაბორატორიული სამუშაო '.($i+1)]=implode(' · ',array_filter([$s['material']??null,filled($s['jaw']??null)?__('clinical.jaws.'.$s['jaw'],[],'ka'):null,$link['quantity']??null,$s['notes']??null]));}
            foreach($d['implant_overrides']??[] as $size)foreach(['diameter'=>'დიამეტრი','length'=>'სიგრძე'] as $key=>$label)if(filled($size[$key]??null))$fields[$prefix.'კბილი '.$size['tooth'].' · '.$label]=(string)$size[$key];
        }
        return $fields;
    }
}
