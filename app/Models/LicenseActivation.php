<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One Envato purchase code and the live site it is activated on (licence server only). */
class LicenseActivation extends Model
{
    protected $fillable = ['purchase_code', 'domain', 'buyer', 'license_type', 'supported_until', 'activated_at'];

    protected function casts(): array
    {
        return ['supported_until' => 'datetime', 'activated_at' => 'datetime'];
    }
}
