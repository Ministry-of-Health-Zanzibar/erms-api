<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class HospitalUser extends Pivot
{
    protected $table = 'hospital_user';

    public $incrementing = true;

    public function hospitalRole(): BelongsTo
    {
        return $this->belongsTo(HospitalRole::class, 'hospital_role_id');
    }

    public function getRoleAttribute(): ?string
    {
        return $this->hospitalRole?->name;
    }
}
