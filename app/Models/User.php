<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $table = 'users';

    public static $snakeAttributes = false;

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! $model->getKey()) {
                $model->{$model->getKeyName()} = (string) str()->ulid();
            }
        });
    }

    protected $hidden = [
        'passwordHash',
        'pin',
        'twoFaSecret',
    ];

    protected $rememberTokenName = '';

    public function getAuthPassword(): string
    {
        return (string) $this->passwordHash;
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'roleId');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branchId');
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenantId');
    }

    public function homePath(): string
    {
        return $this->isPlatformAdmin() ? route('admin.home') : route('dashboard');
    }

    public function isPlatformAdmin(): bool
    {
        return $this->isSuperAdmin || $this->role?->role === 'SUPER_ADMIN';
    }

    /**
     * Where to go after signing in: the page they were on before, unless it belongs to the other kind of account.
     */
    public function landingUrl(?string $intended): string
    {
        $path = trim((string) parse_url((string) $intended, PHP_URL_PATH), '/');
        $page = str($path);
        $fits = $this->isPlatformAdmin()
            ? $page->is(['admin', 'admin/*', 'profile', 'profile/*'])
            : $path !== '' && ! $page->is(['admin', 'admin/*', 'unauthorized', 'not-eligible', 'suspended']);

        return $fits ? $intended : $this->homePath();
    }

    /**
     * Only the shop owner fills in the business details after signup; staff are never asked.
     */
    public function mustCompleteProfile(): bool
    {
        if ($this->isSuperAdmin || ! $this->tenantId) {
            return false;
        }

        $tenant = $this->tenant;

        return $tenant
            && $tenant->profileCompletedAt === null
            && strcasecmp((string) $tenant->email, (string) $this->email) === 0;
    }

    protected function casts(): array
    {
        return [
            'pinIsDefault' => 'boolean',
            'isSuperAdmin' => 'boolean',
            'isActive' => 'boolean',
            'twoFaEnabled' => 'boolean',
            'lastLoginAt' => 'datetime',
            'shiftStartedAt' => 'datetime',
            'createdAt' => 'datetime',
            'updatedAt' => 'datetime',
        ];
    }
}
