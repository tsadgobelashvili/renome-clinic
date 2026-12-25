<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicCompensationAllocation extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['policy_snapshot'=>'array','basis_snapshot'=>'array','receipt_cutoff'=>'date',
            'allocated_minor'=>'integer','counterpart_minor'=>'integer','cumulative_entitlement_minor'=>'integer'];
    }
    protected static function booted(): void
    {
        $deny = fn () => throw new \LogicException('Confirmed compensation allocations cannot be changed or deleted.');
        static::updating($deny);
        static::deleting($deny);
    }
    public function item(): BelongsTo { return $this->belongsTo(SalarySettlementItem::class,'salary_settlement_item_id'); }
}
