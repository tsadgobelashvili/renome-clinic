<?php

namespace App\Models\Concerns;

use App\Services\CashboxWorkflow;

/** Keep source writes and their observer-created mirrors in the same closing lock. */
trait SerializesCashboxWrites
{
    public function save(array $options = [])
    {
        if (method_exists($this, 'usesCashboxLock') && ! $this->usesCashboxLock()) {
            return parent::save($options);
        }

        return CashboxWorkflow::transaction(fn () => parent::save($options));
    }

    public function delete()
    {
        if (method_exists($this, 'usesCashboxLock') && ! $this->usesCashboxLock()) {
            return parent::delete();
        }

        return CashboxWorkflow::transaction(fn () => parent::delete());
    }
}
