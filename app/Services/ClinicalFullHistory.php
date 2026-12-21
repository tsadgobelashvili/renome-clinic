<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Support\Facades\Gate;

final class ClinicalFullHistory
{
    public function visits(Patient $patient): array
    {
        Gate::authorize('view', $patient);
        $reader = app(ClinicalHistoryReader::class);
        return collect($reader->fullPatientDetails($patient))->map(function ($raw) {
            $raw['procedures'] = array_values($raw['procedures']);
            $visit = app(ClinicalHistoryPresentation::class)->visit($raw, app()->getLocale());
            foreach ($visit['procedures'] as $index => &$row) {
                $row['direction'] = $raw['procedures'][$index]['direction'];
            }
            unset($row);
            return $visit;
        })->all();
    }
}
