<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClinicalLabLink extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected function casts(): array { return ['snapshot' => 'array', 'quantity' => 'integer']; }
}
