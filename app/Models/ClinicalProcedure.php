<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClinicalProcedure extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array { return ['details' => 'array']; }
    public function labLinks(): HasMany { return $this->hasMany(ClinicalLabLink::class); }
}
