<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClinicalOption extends Model
{
    protected $fillable = ['category', 'name', 'is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
    protected static function booted(): void
    {
        static::saving(function (self $option): void {
            if ($option->exists && $option->isDirty('category')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['category' => __('clinical.identity_locked')]);
            }
            validator($option->getAttributes(), ['category' => 'required|in:manufacturer,graft', 'name' => 'required|string|max:150'])->validate();
            $option->name = trim($option->name);
        });
        static::deleting(fn () => throw \Illuminate\Validation\ValidationException::withMessages(['option' => __('clinical.no_delete')]));
    }
}
