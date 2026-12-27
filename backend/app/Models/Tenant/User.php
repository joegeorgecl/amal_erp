<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    // is_owner is deliberately not fillable: no API request can set it.
    protected $fillable = ['name', 'username', 'email', 'phone', 'employee_code', 'password', 'is_active', 'last_login_at'];

    protected $hidden = ['password'];

    protected $casts = ['password' => 'hashed', 'is_owner' => 'boolean', 'is_active' => 'boolean', 'last_login_at' => 'datetime'];

    protected $attributes = ['is_active' => true, 'is_owner' => false];

    public function assignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /** Creates a single-use token with which the user sets a password. Older links stop working. */
    public function issueActivationToken(): string
    {
        $token = Str::random(48);
        DB::table('user_activations')->where('user_id', $this->id)->delete();
        DB::table('user_activations')->insert([
            'user_id' => $this->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(config('platform.activation_hours')),
        ]);

        return $token;
    }
}
