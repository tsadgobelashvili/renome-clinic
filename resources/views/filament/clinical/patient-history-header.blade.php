<style>.clinical-patient-history .fi-ta-header .fi-ta-actions{margin-inline-start:auto}</style>
<div class="fi-ta-header"><div class="fi-ta-actions">
@foreach($clinicalHeaderActions as $action)@if($action->isVisible()){{ $action }}@endif@endforeach
</div></div>
