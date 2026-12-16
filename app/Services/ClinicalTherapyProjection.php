<?php
namespace App\Services;

use App\Support\ClinicalToothNumbers;

/** Conservative, read-only interpretation of clinical service text, never financial fields. */
final class ClinicalTherapyProjection
{
    public function describe(object $item): array
    {
        $name = trim($item->name ?? $item->custom_service_name ?? '');
        $comment = trim($item->comment ?? '');
        $teeth = ClinicalToothNumbers::parse($item->teeth ?? null);
        if (!$teeth) $teeth = $this->extract($item->teeth ?? '');
        if (!$teeth) $teeth = $this->extract($name) ?: $this->extract($comment);
        $onlyNumbers = $name === '' || ClinicalToothNumbers::parse($name) !== [];
        $type = null;
        $text = mb_strtolower($name.' '.$comment);
        if (preg_match('/ენდოდონტ|არხის|არხების|endodont|root canal/u',$text)) $type = 'root_canal';
        elseif (preg_match('/რესტავრ|restorat/u',$text)) $type = 'restoration';
        elseif (preg_match('/დაბჟენ|ბჟენი|filling/u',$text)) $type = 'filling';
        // A meaningful explicitly written name always wins over the numeric-only default.
        $inferred = $onlyNumbers && $type === null && $teeth !== [] && ($comment === '' || ClinicalToothNumbers::parse($comment) !== []);
        $label = $inferred ? __('clinical.endodontics') : ($name ?: ($type ? __('clinical.procedures.'.$type) : ($comment ?: __('clinical.procedures.other'))));
        if ($onlyNumbers && $type) $label = __('clinical.procedures.'.$type);
        return ['label'=>$label,'type'=>$type ?? ($inferred ? 'root_canal' : 'other'), 'inferred'=>$inferred,'teeth'=>$teeth];
    }

    private function extract(string $text): array
    {
        if ($list = ClinicalToothNumbers::parse($text)) return $list;
        if (preg_match('/(?:კბილ(?:ები|ი|ებზე|ზე)?|teeth|tooth|FDI)\s*[:#-]?\s*((?:[1-4][1-8])(?:[\s,;]+[1-4][1-8])*)(?![\d.\/])/iu',$text,$m)) return ClinicalToothNumbers::parse($m[1]);
        if (preg_match('/^(?:ენდოდონტია|რესტავრაცია|დაბჟენა|endodontic treatment|restoration|filling)\s*[:—-]?\s*([\d\s,;]+)$/iu',$text,$m)) return ClinicalToothNumbers::parse($m[1]);
        return [];
    }
}
