<?php

namespace App\Models\Concerns;

use App\Models\Visit;
use App\Services\VisitWithoutPayment;
use Illuminate\Support\Facades\DB;

trait GuardsVisitPaymentMode
{
    public function save(array $options = [])
    {
        if (! $this->visit_id) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options) {
            // Shares the visit row with mode changes, including legacy direct model writes.
            app(VisitWithoutPayment::class)->assertPaymentAllowed(Visit::withCancelled()->whereKey($this->visit_id)->lockForUpdate()->first());

            return parent::save($options);
        });
    }
}
