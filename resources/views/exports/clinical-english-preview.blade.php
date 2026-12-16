<!doctype html><html lang="ka"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ __('clinical.english_preview') }}</title>
<style>body{font:14px/1.5 "Segoe UI",sans-serif;color:#24313d;background:#f6f8f8;margin:0}main{max-width:960px;margin:24px auto;padding:24px;background:white;border:1px solid #d8e2e6;border-radius:8px}label{display:block;margin:14px 0;font-weight:600}input,textarea{display:block;box-sizing:border-box;width:100%;padding:8px;border:1px solid #aebfc4;border-radius:4px;font:inherit}textarea{min-height:85px}pre{white-space:pre-wrap;font:inherit;background:#f1f7f7;padding:10px;font-weight:400}button{padding:8px 14px;border:0;border-radius:5px;background:#159b8d;color:white;cursor:pointer}.error{color:#b91c1c}.confirmation{display:flex;gap:8px}.confirmation input{width:auto}h1{font-size:20px}</style></head><body><main>
<h1>{{ __('clinical.english_preview') }}</h1><p>{{ __('clinical.manual_translation_hint') }}</p>
@if($errors->any())<ul class="error" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<form method="post" action="{{ !empty($fullHistory) ? route('patients.clinical-history.pdf',['patient'=>$patient,'language'=>'en']) : route('patients.clinical-record.pdf',[$patient,$entry,'en']) }}">@csrf
<input type="hidden" name="fingerprint" value="{{ $context['fingerprint'] }}">
@foreach($recordKeys ?? [] as $recordKey)<input type="hidden" name="record_keys[]" value="{{ $recordKey }}">@endforeach
<label>{{ __('clinical.patient') }} — {{ $patient->full_name }}<input name="patient_name" value="{{ old('patient_name',$context['patientName']) }}" required maxlength="200" autocomplete="off"></label>
@if(!empty($fullHistory))
@foreach($context['doctors'] as $key=>$doctor)
<label>{{ __('clinical.doctor') }} — {{ $doctor['original'] }}<input name="doctor_names[{{ $key }}]" value="{{ old('doctor_names.'.$key,$doctor['name']) }}" required maxlength="200" autocomplete="off"></label>
@endforeach
@else
<label>{{ __('clinical.doctor') }} — {{ $context['raw']['doctor'] }}<input name="doctor_name" value="{{ old('doctor_name',$context['doctorName']) }}" required maxlength="200" autocomplete="off"></label>
@endif
<p>{{ __('clinical.latin_name_hint') }}</p>
<p>დადასტურებული სახელები შეინახება პაციენტისა და ექიმის პროფილებში მომავალი ექსპორტებისთვის.</p>
@foreach($context['texts'] as $id=>$source)
<label>{{ __('clinical.original_text') }}<pre>{{ $source }}</pre>English<textarea name="translations[{{ $id }}]" required maxlength="10000">{{ old('translations.'.$id) }}</textarea></label>
@endforeach
<label class="confirmation"><input type="checkbox" name="confirmed" value="1" required>{{ __('clinical.confirm_translation') }}</label>
<button type="submit">PDF — English</button>
</form>
</main></body></html>
