<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ClinicExpenseBasisApproval extends Model {
    protected $guarded=['id'];
    protected function casts(): array {return ['evidence'=>'array','invalidation'=>'array','amount_minor'=>'integer','invalidated_at'=>'datetime'];}
    protected static function booted(): void {
        static::updating(fn()=>throw new \LogicException('Approval evidence is immutable.'));
        static::deleting(fn()=>throw new \LogicException('Approval evidence is immutable.'));
    }
}
