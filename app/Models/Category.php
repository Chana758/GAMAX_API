<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Category extends Model
{
    use HasFactory, LogsActivity;

    /** Changes to these fields made in the admin are written to Admin > Activity log. */
    public const LOGGED = ['name', 'slug', 'icon', 'sort_order'];

    protected $fillable = [
        'name',
        'slug',
        'icon',
        'sort_order',
    ];

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order', 'asc') 
                     ->orderBy('name', 'asc');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}