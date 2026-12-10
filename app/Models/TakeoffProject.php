<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TakeoffProject extends Model
{
    use SoftDeletes;

    const STATUS_UPLOADED = 'uploaded';
    const STATUS_PROCESSING = 'processing';
    const STATUS_REVIEW = 'review';
    const STATUS_GENERATING = 'generating';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';

    protected $guarded = ['id'];

    protected $hidden = ['provider_response', 'file_path'];

    protected $casts = [
        'project_info' => 'array',
        'geometry' => 'array',
        'conflicts' => 'array',
        'warnings' => 'array',
        'consensus_notes' => 'array',
        'provider_response' => 'array',
        'submitted_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
        'transferred_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(TakeoffItem::class);
    }

    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function getItemCountsAttribute(): array
    {
        $counts = $this->items()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        return [
            'total' => (int) array_sum($counts),
            'pending' => (int) ($counts[TakeoffItem::STATUS_PENDING] ?? 0),
            'approved' => (int) ($counts[TakeoffItem::STATUS_APPROVED] ?? 0),
            'rejected' => (int) ($counts[TakeoffItem::STATUS_REJECTED] ?? 0),
            'transferred' => (int) ($counts[TakeoffItem::STATUS_TRANSFERRED] ?? 0),
        ];
    }
}
