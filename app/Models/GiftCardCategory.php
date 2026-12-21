<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class GiftCardCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'logo_path',
        'status',
    ];

    protected $appends = ['logo_url'];

    /**
     * Relationship: Sub-categories/Listings under this category.
     */
    public function subCategories(): HasMany
    {
        return $this->hasMany(GiftCardList::class, 'category_id');
    }

    /**
     * Accessor: Get full logo URL.
     */
    public function getLogoUrlAttribute(): ?string
    {
        if (!$this->logo_path) {
            return null;
        }

        if (filter_var($this->logo_path, FILTER_VALIDATE_URL)) {
            return $this->logo_path;
        }

        return rtrim(config('app.url'), '/') . '/storage/' . ltrim($this->logo_path, '/');
    }
}
