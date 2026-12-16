<?php
namespace App\Support;

final class ClinicalJawQuantities
{
    public static function normalize(string $type, array $input, bool $preserveHistoricalTotal = false): array
    {
        if (!in_array($type,['implantation','zirconia','temporary_crown','denture','implant_denture'],true)) return $input;
        $q=ClinicalValidation::make($input,['upper_quantity'=>'nullable|integer|min:1|max:1000','lower_quantity'=>'nullable|integer|min:1|max:1000'])->validate();
        foreach(['upper_quantity','lower_quantity'] as $key) { if (blank($q[$key] ?? null)) { unset($q[$key],$input[$key]); } else $q[$key]=(int)$q[$key]; }
        $input=array_replace($input,$q);
        $upper=$q['upper_quantity'] ?? 0; $lower=$q['lower_quantity'] ?? 0;
        if (in_array($type,['denture','implant_denture'],true)) {
            ClinicalValidation::make($input,['jaw'=>'required|in:upper,lower,both'])->validate();
            $input['quantity']=$input['jaw']==='both'?2:1;
            unset($input['upper_quantity'],$input['lower_quantity']);
            return $input;
        }
        // Unchanged historical partial distributions retain their originally saved total.
        if (($upper || $lower) && !$preserveHistoricalTotal) $input['quantity']=$upper+$lower;
        $data=ClinicalValidation::make($input,['quantity'=>'required|integer|min:1|max:'.($type==='implantation'?100:1000)])->validate();
        $input['quantity']=(int)$data['quantity'];
        if ($upper+$lower>$input['quantity']) self::reject();
        $teeth=$input['teeth'] ?? [];
        if(is_array($teeth) && count($teeth)>$input['quantity']) self::reject();
        if (is_array($teeth) && ($upper || $lower)) {
            $top=count(array_filter($teeth,fn($t)=>(int)$t<30));$bottom=count($teeth)-$top;
            if ($top>$upper && ($type==='implantation' || $upper) || $bottom>$lower && ($type==='implantation' || $lower) || max($upper,$top)+max($lower,$bottom)>$input['quantity']) self::reject();
        }
        return $input;
    }
    private static function reject(): never { throw \Illuminate\Validation\ValidationException::withMessages(['procedures'=>__('clinical.jaw_quantity_invalid')]); }
    public static function description(array $details,string $language='ka'): string
    {
        $parts=[];foreach(['upper','lower'] as $jaw)if(!empty($details[$jaw.'_quantity']))$parts[]=__('clinical.short_'.$jaw,[],$language).' '.$details[$jaw.'_quantity'];
        return implode(', ',$parts);
    }
}
