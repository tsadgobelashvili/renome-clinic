<!doctype html>
<html lang="{{ app()->getLocale() }}"><meta charset="utf-8"><title>{{ __('clinical.title') }}</title>
<body style="font-family:system-ui;max-width:760px;margin:40px auto;padding:20px">
<h1>{{ __('clinical.title') }} — PDF</h1>
@foreach($messages as $message)<p role="alert">{{ $message }}</p>@endforeach
@foreach($reviews as $review)
        <p><a href="{{ $review['url'] }}">{{ __('clinical.confirm_source') }} — {{ $review['date'] }}</a></p>
@endforeach
<p><a href="{{ \App\Filament\Pages\ClinicalHistory::getUrl() }}">{{ __('clinical.title') }}</a></p>
</body></html>
