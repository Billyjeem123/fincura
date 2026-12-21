<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GiftCard extends Model
{
    use HasFactory;

    protected $fillable = [
        'type_id',
        'country',
        'value',
        'image_path',
        'code',
        'package',
        'evaluated_value',
        'status',
        'user_id',
        'currency',
        'issue_by',
        'issue_date',
        'expiration_date',
        'notes',
    ];

    protected $appends = ['logo_url'];

    /**
     * Relationships
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(GiftCardList::class, 'type_id');
    }

    /**
     * Accessor: Get full image URL.
     */
    public function getLogoUrlAttribute(): ?string
    {
        if (!$this->image_path) {
            return null;
        }

        if (filter_var($this->image_path, FILTER_VALIDATE_URL)) {
            return $this->image_path;
        }

        return rtrim(config('app.url'), '/') . '/storage/' . ltrim($this->image_path, '/');
    }

    public function getEvaluatedValueFormattedAttribute(): string
    {
        return $this->evaluated_value ? '₦' . number_format($this->evaluated_value, 2) : 'Pending';
    }

}
