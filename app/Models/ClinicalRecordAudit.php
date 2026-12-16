<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ClinicalRecordAudit extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array { return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime']; }
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Clinical audit entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Clinical audit entries are immutable.'));
    }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
}
