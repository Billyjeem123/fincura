<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GiftCardList extends Model
{
    use HasFactory;

    protected $fillable = [
        'category_id',
        'name',
        'description',
        'rate',
        'logo_path',
        'status',
    ];

    protected $appends = ['logo_url'];

    /**
     * Relationship: Category this list belongs to.
     */
    public function category(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(GiftCardCategory::class, 'category_id');
    }

    /**
     * Relationship: Gift cards under this list type.
     */
    public function giftCards(): HasMany
    {
        return $this->hasMany(GiftCard::class, 'type_id');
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
