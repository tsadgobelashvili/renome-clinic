<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Validation\ValidationException;

/** Visible GET export failures; clinical confirmation still uses the existing editor. */
final class ClinicalExportFailure
{
    public function response(Patient $patient, ValidationException $error, ?string $key = null)
    {
        $reader = app(ClinicalHistoryReader::class);
        $entries = $reader->query($patient->id)->when($key, fn ($q) => $q->where('entry_key', $key))->get();
        $details = $reader->detailsForEntries($patient, $entries->pluck('entry_key')->all());
        $reviews = [];
        foreach ($entries as $entry) {
            $canReview = $entry->source === 'visit'
                ? auth()->user()?->isOwner() && auth()->user()?->is_active
                : \Illuminate\Support\Facades\Gate::allows('update', \App\Models\ClinicalRecord::findOrFail($entry->source_id));
            if ($canReview && collect($details[$entry->entry_key]['procedures'])->contains(fn ($p) => !empty($p['inferred']) || !empty($p['source_changed']))) {
                $reviews[] = ['date' => $entry->treatment_date->format('d.m.Y'), 'url' => \App\Filament\Pages\ClinicalHistory::getUrl([
                    'tableAction' => 'editClinical', 'tableActionRecord' => $entry->entry_key,
                ])];
            }
        }
        return response()->view('exports.clinical-export-error', [
            'messages' => array_unique(\Illuminate\Support\Arr::flatten($error->errors())), 'reviews' => $reviews,
        ], 422)->header('Cache-Control', 'private, no-store');
    }
}
