<?php

return [
    // Stable rollout boundary, inclusive. Set once to the effective release time;
    // never derive this from now(), salary month, or the selected payment date.
    'finance_warning_from' => env('TECHNICIAN_SALARY_FINANCE_WARNING_FROM', '2026-12-22T18:39:36+04:00'),
];
