<?php
namespace App\Support;

final class ClinicalCatalog
{
    public const PROCEDURES = [
        'surgery' => ['extraction', 'implantation', 'sinus_lift', 'augmentation', 'implant_removal', 'check', 'other'],
        'therapy' => ['filling', 'root_canal', 'restoration', 'cleaning', 'check', 'other'],
        'orthopedics' => ['zirconia','temporary_crown','denture','implant_denture','preparation', 'scan', 'impression', 'fitting', 'temporary_fixation', 'permanent_fixation', 'removal', 'adjustment', 'check', 'other'],
    ];
    public static function directions(bool $withTherapy = true): array
    {
        return collect($withTherapy ? ['surgery', 'orthopedics', 'therapy'] : ['surgery', 'orthopedics'])
            ->mapWithKeys(fn ($key) => [$key => __('clinical.directions.'.$key)])->all();
    }
    public static function procedures(?string $direction): array
    {
        return collect(self::PROCEDURES[$direction] ?? [])->mapWithKeys(fn ($key) => [$key => __('clinical.procedures.'.$key)])->all();
    }
    public static function teeth(): array
    {
        $teeth = [];
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $quadrant) {
            foreach (range(1, $quadrant < 5 ? 8 : 5) as $position) {
                $number = (string) ($quadrant * 10 + $position);
                $teeth[$number] = $number;
            }
        }
        return $teeth;
    }
    public static function adultTeeth(): array
    {
        return array_filter(self::teeth(), fn ($n) => (int) $n < 50);
    }
    public static function isFixation(?string $type): bool { return in_array($type, ['temporary_fixation', 'permanent_fixation','zirconia','temporary_crown','denture','implant_denture'], true); }
    public static function stage(string $type): string { return in_array($type,['temporary_fixation','temporary_crown'],true) ? 'temporary' : 'permanent'; }
}
