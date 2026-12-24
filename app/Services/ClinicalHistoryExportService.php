<?php
namespace App\Services;

use App\Models\Patient;
use Barryvdh\DomPDF\Facade\Pdf;
use FontLib\Font;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ClinicalHistoryExportService
{
    public function document(Patient $patient, array $options = []): array
    {
        Gate::authorize('exportClinicalHistory', $patient);
        $keys=$options['record_keys']??null;
        if($keys!==null)app(ClinicalExportSelection::class)->entries($patient,$keys);
        $options = $this->options($options); $language = $options['language'];
        $reader = app(ClinicalHistoryReader::class); $presenter = app(ClinicalHistoryPresentation::class);
        $query = $reader->query($patient->id)->orderBy('treatment_date')->orderBy('source_id')->orderBy('entry_key');
        if($keys!==null)$query->whereIn('entry_key',$keys);
        if ($options['period'] === 'range') $query->whereDate('treatment_date', '>=', $options['from'])->whereDate('treatment_date', '<=', $options['until']);
        $visits = [];
        $entries = $query->get();
        $details = $reader->detailsForEntries($patient, $entries->pluck('entry_key')->all());
        foreach ($entries as $entry) {
            $raw = $details[$entry->entry_key];
            if (collect($raw['procedures'])->contains(fn ($p) => !empty($p['source_changed']))) throw \Illuminate\Validation\ValidationException::withMessages(['procedures'=>__('clinical.confirm_inferred')]);
            $visit = $presenter->visit($raw, $language, true);
            if ($language === 'en' && $entry->treating_doctor) {
                $visit['doctor'] = trim(($entry->treating_doctor->first_name_en ?: $entry->treating_doctor->first_name).' '.($entry->treating_doctor->last_name_en ?: $entry->treating_doctor->last_name));
            }
            unset($visit['patient']); $visits[] = $visit;
        }
        $name = $language === 'en' ? trim(($patient->first_name_latin ?: $patient->first_name).' '.($patient->last_name_latin ?: $patient->last_name)) : $patient->full_name;
        return ['filename_name'=>app(ClinicalExportNames::class)->resolve($patient)['name'], 'language'=>$language, 'patient'=>['name'=>$name,'number'=>$patient->formatted_patient_number,'birth_date'=>$patient->birth_date?->format('d.m.Y')],
            'visits'=>$visits, 'labels'=>\Illuminate\Support\Arr::only(__('clinical', [], $language), ['title','clinic_identity','patient','history_number','birth_date','pdf_doctor','pdf_date','address','telephone','period','procedure','teeth_location','quantity','material_details','notes','recommendations','original_text','signature','empty_history','page']), 'period'=>$options['period'], 'from'=>$options['from'] ?? null, 'until'=>$options['until'] ?? null];
    }

    public function pdf(Patient $patient, array $options = []): \Illuminate\Http\Response
    {
        return $this->render($this->document($patient, $options));
    }

    public function render(array $data): \Illuminate\Http\Response
    {
        $font = $this->font();
        $svg = file_get_contents(public_path('renome-favicon.svg'));
        preg_match('/href="(data:image\/png;base64,[^"]+)"/', $svg, $logo);
        $data['logo'] = $logo[1] ?? null; $data['fontFamily'] = $font['family'];
        // Reuse the clinic contact details already used by ERP treatment-plan documents.
        $data['clinic'] = ['address'=>\App\Support\TreatmentPlanDocument::labels($data['language'])['address'],
            'telephone'=>trim(explode('|',\App\Support\TreatmentPlanDocument::CONTACT)[0])];
        $pdf = Pdf::loadView('exports.clinical-history', $data)->setPaper('a4');
        File::ensureDirectoryExists(storage_path('fonts'));
        $engine = $pdf->getDomPDF(); $settings = $engine->getOptions();
        $settings->setIsRemoteEnabled(false); $settings->setIsPhpEnabled(false);
        $settings->setChroot(array_unique([...(array)$settings->getChroot(),dirname($font['regular']),dirname($font['bold'])]));
        foreach (['normal'=>'regular','bold'=>'bold'] as $weight=>$key) {
            if (!$engine->getFontMetrics()->registerFont(['family'=>$font['family'],'style'=>'normal','weight'=>$weight], 'file://'.str_replace('\\','/',realpath($font[$key])))) {
                throw new \RuntimeException('Clinical PDF Unicode font registration failed.');
            }
        }
        $pdf->render();
        $engine->getCanvas()->page_script(function ($pageNumber, $pageCount, $canvas, $metrics) use ($data, $font): void {
            if ($pageNumber !== $pageCount) return;
            $face = $metrics->getFont($font['family']); $label = $data['labels']['signature'].':';
            $canvas->text(34,788,$label,$face,9,[.15,.2,.25]);
            $start = 42 + $metrics->getTextWidth($label,$face,9);
            $canvas->line($start,800,min($start+200,530),800,[.4,.45,.5],.5);
        });
        $engine->getCanvas()->page_text(460,815,$data['labels']['page'].' {PAGE_NUM} / {PAGE_COUNT}',$engine->getFontMetrics()->getFont($font['family']),8,[.35,.4,.45]);
        $name = preg_replace('/[^\p{Latin}\p{M}\d\s.\x{2019}\x{0027}-]/u', '', $data['filename_name'] ?? $data['patient']['name']);
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name), ' .-'), 0, 160);
        $filename = ($name !== '' ? $name.' - ' : '').'History.pdf';
        $disposition = \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', $filename, \Illuminate\Support\Str::ascii($filename));
        return response($pdf->output(),200,['Content-Type'=>'application/pdf','Content-Disposition'=>$disposition,
            'Cache-Control'=>'private, no-store, max-age=0','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff']);
    }

    public function options(array $options): array
    {
        return validator(['language'=>'ka','period'=>'all',...$options], ['language'=>['required',Rule::in(['ka','en'])], 'period'=>['required',Rule::in(['all','range'])],
            'from'=>'required_if:period,range|nullable|date_format:Y-m-d','until'=>'required_if:period,range|nullable|date_format:Y-m-d|after_or_equal:from'],
            array_fill_keys(['required','required_if','in','date_format','after_or_equal'],__('clinical.validation.invalid')))->validate();
    }

    private function font(): array
    {
        $candidates = array_filter([
            env('EXPORT_UNICODE_FONT_PATH') ? ['family'=>env('EXPORT_UNICODE_FONT_FAMILY','Unicode Export Font'),'regular'=>env('EXPORT_UNICODE_FONT_PATH'),'bold'=>env('EXPORT_UNICODE_BOLD_FONT_PATH',env('EXPORT_UNICODE_FONT_PATH'))] : null,
            ['family'=>'Segoe UI','regular'=>'C:/Windows/Fonts/segoeui.ttf','bold'=>'C:/Windows/Fonts/segoeuib.ttf'],
            ['family'=>'Noto Sans Georgian','regular'=>'/usr/share/fonts/truetype/noto/NotoSansGeorgian-Regular.ttf','bold'=>'/usr/share/fonts/truetype/noto/NotoSansGeorgian-Bold.ttf'],
            ['family'=>'DejaVu Sans','regular'=>'/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf','bold'=>'/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'],
        ]);
        foreach ($candidates as $font) {
            foreach (['regular','bold'] as $key) {
                if (!is_file($font[$key])) continue 2;
                $face=Font::load($font[$key]);$face?->parse();$map=$face?->getUnicodeCharMap() ?? [];$face?->close();
                if (empty($map[0x10DB]) || empty($map[0x41])) continue 2;
            }
            return $font;
        }
        throw new \RuntimeException('Configure a Georgian/Latin Unicode font pair using EXPORT_UNICODE_FONT_PATH and EXPORT_UNICODE_BOLD_FONT_PATH.');
    }
}
