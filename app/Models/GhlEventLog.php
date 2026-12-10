<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per attempt to send an app event to the Make.com / GoHighLevel webhook:
 * the payload that went out, the HTTP response that came back, timing and outcome.
 */
class GhlEventLog extends Model
{
    protected $table = 'ghl_event_logs';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'response_headers' => 'array',
        'success' => 'boolean',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** Decoded payload when stored as JSON, otherwise the raw string. */
    public function getRequestAttribute()
    {
        $decoded = json_decode((string) $this->request_payload, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->request_payload;
    }

    /** Decoded response when the webhook returned JSON, otherwise the raw string. */
    public function getResponseAttribute()
    {
        $decoded = json_decode((string) $this->response_body, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->response_body;
    }
}
