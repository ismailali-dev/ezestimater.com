<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per call made to OpenAI (prompt sent, raw answer, tokens, timing, outcome).
 */
class OpenAiLog extends Model
{
    protected $table = 'openai_logs';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'success' => 'boolean',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(TakeoffProject::class, 'takeoff_project_id');
    }

    public function getRequestAttribute()
    {
        $decoded = json_decode((string) $this->request_body, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->request_body;
    }

    public function getResponseAttribute()
    {
        $decoded = json_decode((string) $this->response_body, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->response_body;
    }
}
