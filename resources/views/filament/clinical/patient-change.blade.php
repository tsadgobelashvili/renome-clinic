<div role="alert" style="font-size:13px;padding:8px 10px;border:1px solid #e0b96b;border-radius:6px">
    <p>{{ __('clinical.patient_change_explanation') }}</p>
    <div style="display:flex;gap:12px;margin-top:6px">
        <button type="button" wire:click="confirmClinicalPatientChange" style="color:#128578">{{ __('clinical.patient_change_confirm') }}</button>
        <button type="button" wire:click="cancelClinicalPatientChange">{{ __('clinical.patient_change_cancel') }}</button>
    </div>
</div>
