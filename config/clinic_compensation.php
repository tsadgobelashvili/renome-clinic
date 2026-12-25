<?php
return [
    // Enable only after the additive migration and Owner review of legacy flags.
    'incremental_receipts' => env('CLINIC_INCREMENTAL_COMPENSATION', false),
];
