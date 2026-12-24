<?php
namespace App\Support;

/** Parse only explicit FDI tokens; never expand ranges or infer missing positions. */
final class ClinicalToothNumbers
{
    public static function parse(?string $value): array
    {
        if (str_starts_with(trim($value ?? ''),'[')) {
            $list=json_decode($value,true);
            if (!is_array($list) || !array_is_list($list) || collect($list)->contains(fn ($v)=>!is_scalar($v) || !preg_match('/^[1-8][1-8]$/D',(string)$v))) return [];
            $value=implode(',',$list);
        }
        // A comma within a quadrant token needs whitespace or another strong
        // separator around the token. Reject ambiguous chains such as 2,1,2,2.
        $value = preg_replace_callback('/(?<![\d.,])([1-8]),([1-8])(?![\d.,])/', fn ($m) => $m[1].$m[2], $value ?? '');
        if (!preg_match('/^\s*[1-8]\.?[1-8](?:[\s,;|\/]+[1-8]\.?[1-8])*\s*$/D', $value)) return [];
        $tokens = preg_split('/[\s,;|\/]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_map(fn ($token) => str_replace('.', '', $token), $tokens);
        if (collect($tokens)->contains(fn ($tooth) => !isset(ClinicalCatalog::teeth()[$tooth]))) return [];
        return array_values(array_unique($tokens));
    }

    public static function constrainLegacy($query, string $tooth): void
    {
        if (\Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql') {
            $query->whereRaw("COALESCE(i.teeth, '') ~ ?", ['(^|[^0-9])'.$tooth.'([^0-9]|$)']);
            return;
        }
        $expression = "COALESCE(i.teeth, '')";
        foreach ([',',';', '/', '|', '-', '.', '[', ']', '"', "\n", "\r", "\t"] as $separator) {
            $expression = "REPLACE($expression, '".str_replace("'", "''", $separator)."', ' ')";
        }
        $query->whereRaw("(' ' || $expression || ' ') LIKE ?", ['% '.$tooth.' %']);
    }
}
