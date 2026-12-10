<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TakeoffItem extends Model
{
    const STATUS_PENDING = 'pending';
    const STATUS_APPROVED = 'approved';
    const STATUS_REJECTED = 'rejected';
    const STATUS_TRANSFERRED = 'transferred';

    const MEASUREMENT_TYPES = ['count', 'length', 'area', 'volume', 'lump_sum'];

    protected $guarded = ['id'];

    protected $casts = [
        'quantity' => 'float',
        'confidence' => 'float',
        'suggested_labor_cost' => 'float',
        'suggested_material_cost' => 'float',
        'is_assumption' => 'boolean',
        'code_generated' => 'boolean',
        'approved_at' => 'datetime',
        'transferred_at' => 'datetime',
    ];

    /**
     * Ids of the company's codes that AI transfers created (code_generated = true). They carry the
     * AI's suggested market prices, not the contractor's, so the prompt and the matcher leave them out
     * (services.openai.hide_generated_codes); a later run must never "match" them as real codes.
     */
    public static function generatedCodeIds(int $companyId)
    {
        return static::query()
            ->where('code_generated', true)
            ->whereNotNull('code_id')
            ->whereIn('takeoff_project_id', TakeoffProject::where('company_id', $companyId)->select('id'))
            ->select('code_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(TakeoffProject::class, 'takeoff_project_id');
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(Code::class);
    }

    public function estimateSheet(): BelongsTo
    {
        return $this->belongsTo(EstimateSheet::class);
    }
}
