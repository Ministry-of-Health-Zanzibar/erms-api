<?php

namespace App\Models;

use Spatie\Activitylog\LogOptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Hospital extends Model
{
    use LogsActivity, HasFactory, SoftDeletes;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'hospitals';

    /**
     * The primary key associated with the table.
     *
     * @var string
     */
    protected $primaryKey = 'hospital_id';

    /**
     * Indicates if the model's ID is not auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = true;

    /**
     * The data type of the auto-incrementing ID.
     *
     * @var string
     */
    protected $keyType = 'integer';


    protected $fillable = [
        'hospital_name',
        'hospital_address',
        'contact_number',
        'hospital_email',
        'created_by',
        'referral_type_id',
    ];

    protected $dates = [
        'deleted_at',
    ];

    // e.g., A hospital has many referrals
    public function referrals()
    {
        return $this->hasMany(Referral::class, 'hospital_id', 'hospital_id');
    }

    public function referralType()
    {
        return $this->belongsTo(ReferralType::class, 'referral_type_id', 'referral_type_id');
    }

    public function billFiles()
    {
        return $this->hasMany(BillFile::class, 'hospital_id', 'hospital_id');
    }

    // App\Models\Hospital.php

    public function users()
    {
        return $this->belongsToMany(User::class, 'hospital_user', 'hospital_id', 'user_id')
            ->using(HospitalUser::class)
            ->withPivot(['id', 'hospital_role_id', 'assigned_by'])
            ->withTimestamps();
    }

    // Automatically generate hospital_code before creating
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($hospitalCodeNumber) {
            if (empty($hospitalCodeNumber->hospital_code)) {
                $hospitalCodeNumber->hospital_code = self::generateHospitalCodeNumber();
            }
        });
    }

    // Generate random unique hospital_code
    private static function generateHospitalCodeNumber()
    {
        do {
            $hospitalCodeNumber = strtoupper(Str::random(10)); // Generates a 10-character random string
        } while (self::where('hospital_code', $hospitalCodeNumber)->exists());

        return $hospitalCodeNumber;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['*']);
    }
}
