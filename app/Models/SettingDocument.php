<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;


class SettingDocument extends Model
{
    use HasFactory;
    use softDeletes;

    protected $guarded = [];

    protected $casts = [
        'fields' => 'array',
        'signature_required' => 'boolean',
        'signed_at' => 'datetime',
    ];


    protected static function booted()
    {
        static::addGlobalScope('notDeleted', function (Builder $builder) {
            $builder->whereNull('deleted_at');
        });
    }

    // ✅ relation with user
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // optional
    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
