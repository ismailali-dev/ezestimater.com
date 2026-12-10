<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TemplateUserSync extends Model
{
    use HasFactory;

    protected $table = 'template_user_syncs';

    protected $fillable = [
        'user_id',
        'template_id',
        'cloned_template_id',
        'status',
        'synced_at',
    ];

    public function scopeWithExistingCopy($query)
    {
        return $query->whereExists(function ($copies) {
            $copies->selectRaw('1')->from('templates as copies')
                ->whereColumn('copies.user_id', 'template_user_syncs.user_id')
                ->where(function ($match) {
                    $match->whereColumn('copies.id', 'template_user_syncs.cloned_template_id')
                        ->orWhere(function ($legacy) {
                            // Older syncs only identify their copy by its original name.
                            $legacy->whereNull('template_user_syncs.cloned_template_id')
                                ->whereColumn('copies.id', '<>', 'template_user_syncs.template_id')
                                ->whereExists(function ($source) {
                                    $source->selectRaw('1')->from('templates as source')
                                        ->whereColumn('source.id', 'template_user_syncs.template_id')
                                        ->whereColumn('source.template_name', 'copies.template_name');
                                });
                        });
                });
        });
    }

    // Relationships
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function template()
    {
        return $this->belongsTo(Template::class);
    }
}
