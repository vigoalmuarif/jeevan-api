<?php

namespace Modules\User\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use Modules\Core\Traits\BelongsToMerchant;
use Modules\Merchant\Models\Merchant;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use BelongsToMerchant, HasApiTokens, HasRoles, Notifiable, SoftDeletes;

    protected $fillable = ['merchant_id', 'name', 'email', 'username', 'phone', 'avatar', 'signature_path', 'signature_title', 'password', 'is_active', 'is_all_branches'];

    protected string $guard_name = 'merchant';

    protected function getDefaultGuardName(): string
    {
        return $this->guard_name;
    }

    protected $hidden = [
        'password',
        'pos_pin',
        'remember_token',
        'active_session_id',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'pos_pin_updated_at' => 'datetime',
        'active_session_started_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
        'is_all_branches' => 'boolean',
        'pos_pin_enabled' => 'boolean',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(
            Branch::class,
            'user_branches'
        )->withPivot('merchant_id')->withTimestamps();
    }

    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(
            Warehouse::class,
            'user_warehouses'
        )->withPivot('merchant_id')->withTimestamps();
    }

    public function currentActiveBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'current_active_branch',
            'id'
        );
    }

    public function isActive(): bool
    {
        return $this->is_active === true;
    }

    public function hasPosPin(): bool
    {
        return filled($this->pos_pin);
    }

    /**
     * Hanya akun Owner atau yang memiliki izin transaksi/otorisasi POS
     * (kasir / admin POS) yang boleh membuat PIN POS & bertransaksi di kasir.
     */
    public function canUsePos(): bool
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('model_has_roles')) {
            return true;
        }

        $registrar = app(PermissionRegistrar::class);
        $previousTeamId = $registrar->getPermissionsTeamId();

        try {
            if ($this->merchant_id) {
                $registrar->setPermissionsTeamId($this->merchant_id);
            }

            if ($this->hasRole('owner')) {
                return true;
            }

            foreach (['sales.create', 'sales.void', 'sales.shift.manage'] as $permission) {
                if ($this->hasPermissionTo($permission, $this->guard_name)) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            return false;
        } finally {
            $registrar->setPermissionsTeamId($previousTeamId);
        }
    }

    public function canAccessBranch(int $branchId): bool
    {
        if ($this->is_all_branches) {
            return true;
        }

        return $this->branches()
            ->where('branches.id', $branchId)
            ->exists();
    }
}
