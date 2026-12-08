<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class User extends Authenticatable
{
    use SoftDeletes, HasApiTokens, HasFactory, Notifiable, HasRoles, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'first_name',
        'middle_name',
        'last_name',
        'address',
        'phone_no',
        'date_of_birth',
        'email',
        'gender',
        'password',
        'login_status',
        'is_blocked',
        'blocked_at',
        'blocked_by',
        'blocked_reason',
        'created_by'
    ];

    /**
     * The attributes that should be mutated to dates.
     *
     * @var array
     */
    protected $dates = ['deleted_at', 'blocked_at'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    public function medicalBoards()
    {
        return $this->belongsToMany(PatientList::class, 'medical_board_user', 'user_id', 'patient_list_id')->withTimestamps();
    }

    // App\Models\User.php
    public function hospitals()
    {
        return $this->belongsToMany(Hospital::class, 'hospital_user', 'user_id', 'hospital_id')
            ->using(HospitalUser::class)
            ->withPivot(['id', 'hospital_role_id', 'assigned_by'])
            ->withTimestamps();
    }

    public function hospitalRoles()
    {
        return $this->belongsToMany(HospitalRole::class, 'hospital_user', 'user_id', 'hospital_role_id')
            ->withPivot('hospital_id');
    }

    // In User.php
    public function getFullNameAttribute()
    {
        return "{$this->first_name} {$this->middle_name} {$this->last_name}";
    }

    // Add this so the name is always included in API responses
    protected $appends = ['full_name'];
    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'is_blocked' => 'boolean',
        'blocked_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'first_name',
                'middle_name',
                'last_name',
                'address',
                'phone_no',
                'date_of_birth',
                'email',
                'gender',
                'login_status',
                'is_blocked',
                'blocked_at',
                'blocked_by',
                'blocked_reason',
                'created_by',
            ]);
        // Chain fluent methods for configuration options
    }

}
