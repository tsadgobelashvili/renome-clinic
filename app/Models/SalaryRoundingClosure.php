<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class SalaryRoundingClosure extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['original_outstanding_gel' => 'decimal:2', 'adjustment_gel' => 'decimal:2', 'approved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        $deny = fn () => throw ValidationException::withMessages(['closure' => 'დახურვის ჩანაწერი უცვლელია.']);
        static::updating($deny);
        static::deleting($deny);
    }
}
