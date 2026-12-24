<?php
namespace App\Services;

/** Clinical-only view model shared by the normal modal and PDF. No source/user metadata leaves here. */
final class ClinicalHistoryPresentation
{
    public function visit(array $raw, string $language = 'ka', bool $forExport = false): array
    {
        $t = fn ($key) => __('clinical.'.$key, [], $language);
        $original = $language === 'en' && empty($raw['translation_confirmed']) ? ' ('.$t('original_text').')' : '';
        $rows = [];
        foreach ($raw['procedures'] as $procedure) {
            $d = $procedure['details']; $links = $procedure['lab_links'];
            $label = isset($procedure['type']) ? $t('procedures.'.$procedure['type']) : $this->procedureName($procedure['label'], $language);
            if ($forExport && !empty($procedure['inferred']) && ($procedure['suggested_type'] ?? $procedure['type'] ?? null) === 'root_canal') $label = $t('endodontics');
            if (($procedure['type'] ?? null) === 'root_canal' && !empty($d['source_snapshot']['classification_inferred'])) $label = $t('endodontics');
            if (!empty($procedure['inferred']) && !$forExport) $label .= ' ('.$t('inferred').')';
            if (!empty($procedure['source_changed'])) $label .= ' ('.$t('source_changed').')';
            $teeth = $d['teeth'] ?? []; $location = is_array($teeth) ? implode(', ', $teeth) : $teeth;
            if (blank($location)) {
                $locations = [];
                foreach (['jaw' => 'jaws.', 'side' => 'sides.'] as $key => $prefix) { if (filled($d[$key] ?? null)) $locations[] = $t($prefix.$d[$key]); }
                if (filled($d['location'] ?? null)) $locations[] = $d['location'];
                foreach ($links as $link) { if (filled($link['snapshot']['jaw'] ?? null)) $locations[] = $t('jaws.'.$link['snapshot']['jaw']); }
                $location = implode(', ', array_unique($locations));
            }
            $quantity = count($links) ? array_sum(array_column($links, 'quantity')) : ($d['quantity'] ?? (is_array($teeth) && count($teeth) ? count($teeth) : '—'));
            $details = []; $notes = [];
            $jaws = \App\Support\ClinicalJawQuantities::description($d,$language);
            if ($jaws !== '') $details[] = $jaws;
            if (filled($d['manufacturer_name'] ?? null) || filled($d['diameter'] ?? null) || filled($d['length'] ?? null)) {
                $dimensions = implode(' × ', array_filter([$d['diameter'] ?? null, $d['length'] ?? null], fn ($v) => filled($v)));
                $details[] = implode(' · ', array_filter([$d['manufacturer_name'] ?? null, $dimensions ? $dimensions.' '.($language === 'ka' ? 'მმ' : 'mm') : null]));
            }
            foreach (['graft_name'=>'graft','material'=>'material','implant_sizes'=>'implant_sizes','description'=>'description'] as $field => $heading) {
                if (blank($d[$field] ?? null) || ($field === 'material' && count($links))) continue;
                $value = $field === 'material' ? $this->material($d[$field], $language) : $d[$field];
                $details[] = $t($heading).': '.$value;
            }
            foreach ($d['implant_overrides'] ?? [] as $size) {
                $diameter = filled($size['diameter'] ?? null) ? $size['diameter'] : ($d['diameter'] ?? null);
                $length = filled($size['length'] ?? null) ? $size['length'] : ($d['length'] ?? null);
                if (blank($diameter) && blank($length)) continue;
                $details[] = $size['tooth'].': '.(filled($diameter) ? 'Ø'.$diameter : '').(filled($diameter) && filled($length) ? ' × ' : '').(filled($length) ? $length : '').' mm';
            }
            foreach ($links as $link) {
                $material = $this->material($link['snapshot']['material'], $language);
                $details[] = $material.(count($links) > 1 ? ' × '.$link['quantity'] : '');
                if (filled($link['snapshot']['notes'] ?? null)) $notes[] = $link['snapshot']['notes'];
            }
            if (filled($d['notes'] ?? null)) $notes[] = $d['notes'];
            if ($notes) $details[] = $t('notes').$original.': '.implode('; ', array_unique($notes));
            $displayDetails = [];
            if (in_array($procedure['direction'] ?? $raw['direction'] ?? null, ['orthopedics', __('clinical.directions.orthopedics', [], 'ka'), __('clinical.directions.orthopedics', [], 'en')], true)) {
                foreach (['shade','cement'] as $field) {
                    if (filled($d[$field] ?? null)) {
                        $line = $t($field).': '.$d[$field];
                        $details[] = $line;
                        $displayDetails[] = $line;
                    }
                }
            }
            if (($procedure['type'] ?? null) === 'implantation' && filled($d['manufacturer_name'] ?? null)) {
                $displayDetails[] = $t('manufacturer').': '.$d['manufacturer_name'];
            }
            if (in_array($procedure['type'] ?? null, ['augmentation', 'sinus_lift'], true) && filled($d['graft_name'] ?? null)) {
                $displayDetails[] = $t('bone_graft_material').': '.$d['graft_name'];
            }
            if ($notes) $displayDetails[] = $t('notes').$original.': '.implode('; ', array_unique($notes));
            $rows[] = ['date' => isset($d['treatment_date']) ? \Carbon\Carbon::parse($d['treatment_date'])->format('d.m.Y') : $raw['date'], 'procedure' => $label, 'location' => filled($location) ? $location : '—', 'quantity' => $quantity, 'details' => $details, 'display_details' => $displayDetails, 'jaw_quantities' => $jaws,
                'provenance' => $forExport && !empty($procedure['inferred']) ? $t('derived_visit_provenance') : null];
        }
        return ['needs_confirmation'=>collect($raw['procedures'])->contains(fn ($p) => !empty($p['inferred']) || !empty($p['source_changed'])), 'patient'=>$raw['patient'], 'doctor'=>$raw['doctor'], 'date'=>$raw['date'], 'procedures'=>$rows,
            'notes'=>filled($raw['notes'] ?? null) ? $raw['notes'] : null, 'recommendations'=>filled($raw['recommendations'] ?? null) ? $raw['recommendations'] : null];
    }

    public function material(string $value, string $language): string
    {
        foreach (['zircon','pmma','other'] as $code) {
            if (in_array($value, [$code, __('clinical.materials.'.$code, [], 'ka'), __('clinical.materials.'.$code, [], 'en')], true)) return __('clinical.materials.'.$code, [], $language);
        }
        return $value;
    }

    private function procedureName(string $name, string $language): string
    {
        if ($name === __('clinical.endodontics', [], 'ka')) return __('clinical.endodontics', [], $language);
        foreach (array_unique(array_merge(...array_values(\App\Support\ClinicalCatalog::PROCEDURES))) as $code) {
            if ($name === __('clinical.procedures.'.$code, [], 'ka')) return __('clinical.procedures.'.$code, [], $language);
        }
        return $name.($language === 'en' ? ' ('.__('clinical.original_text', [], 'en').')' : '');
    }
}
