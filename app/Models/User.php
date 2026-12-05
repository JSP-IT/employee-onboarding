<?php

namespace App\Models;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserRole $role
 * @property string|null $locale
 * @property bool $is_active
 * @property int $failed_logins
 * @property CarbonImmutable|null $locked_until
 * @property CarbonImmutable|null $last_login_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['name', 'email', 'password', 'role', 'locale', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const MIN_PASSWORD_LENGTH = 10;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'locked_until' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function canSupervise(): bool
    {
        return $this->role->canSupervise();
    }

    /** @return HasMany<Plan, $this> */
    public function supervisedPlans(): HasMany
    {
        return $this->hasMany(Plan::class, 'supervisor_id');
    }

    /** @return HasMany<Plan, $this> */
    public function ownPlans(): HasMany
    {
        return $this->hasMany(Plan::class, 'employee_user_id');
    }

    /**
     * Active users who can be chosen as a supervisor.
     *
     * @param  Builder<User>  $query
     */
    public function scopeSupervisors(Builder $query): void
    {
        $query->where('is_active', true)->whereIn('role', [UserRole::Supervisor->value, UserRole::Admin->value])->orderBy('name');
    }

    public function preferredLocale(): string
    {
        return in_array($this->locale, config('app.supported_locales'), true) ? $this->locale : config('app.locale');
    }
}
