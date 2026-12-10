<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiLog extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'request_headers' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * Decoded request body when it was stored as JSON, otherwise the raw string.
     */
    public function getRequestAttribute()
    {
        $decoded = json_decode((string) $this->request_body, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->request_body;
    }

    /**
     * Decoded response body when it was stored as JSON, otherwise the raw string.
     */
    public function getResponseAttribute()
    {
        $decoded = json_decode((string) $this->response_body, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $this->response_body;
    }
}
