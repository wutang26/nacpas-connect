<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Advertisement extends Model
{
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'organization_id',
        'site_id',

        'advertiser_name',
        'business_name',
        'contact_name',
        'contact_email',
        'contact_phone',

        'title',
        'message',
        'image_path',
        'images',
        'logo_path',
        'image_alt',
        'cta_text',
        'destination_url',

        'status',
        'is_active',

        'submitted_by',
        'reviewed_by',
        'approved_by',
        'published_by',

        'review_notes',
        'rejection_reason',

        'submitted_at',
        'reviewed_at',
        'approved_at',
        'published_at',

        'starts_at',
        'ends_at',

        'sort_order',
       
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'sort_order' => 'integer',
            'images' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /**
     * Only advertisements that have completed approval and publication.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_PUBLISHED)
            ->where('is_active', true);
    }

    /**
     * Advertisements eligible for display on a particular site's portal.
     *
     * A site-specific advertisement targets one site.
     * An organization-wide advertisement has a null site_id.
     */
    public function scopeForPortalSite(
        Builder $query,
        Site $site
    ): Builder {
        return $query
            ->published()
            ->where('organization_id', $site->organization_id)
            ->where(function (Builder $target) use ($site) {
                $target
                    ->whereNull('site_id')
                    ->orWhere('site_id', $site->id);
            })
            ->where(function (Builder $schedule) {
                $schedule
                    ->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', now());
            })
            ->where(function (Builder $schedule) {
                $schedule
                    ->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', now());
            })
            ->orderBy('sort_order')
            ->orderByDesc('published_at');
    }
}
