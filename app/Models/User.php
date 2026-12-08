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
 * @property bool $demo Added by the example data of JSP-IT Business Suite (see App\Demo\SuiteDemo).
 * @property string $name
 * @property string $email
 * @property string|null $password Null for users created by single sign-on: they cannot sign in with a password.
 * @property string|null $oidc_subject The single sign-on subject of a linked user.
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
            'demo' => 'boolean',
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

    /** Whether the user can sign in with a password. Users created by single sign-on cannot. */
    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    /** Whether the user is linked to a single sign-on account. */
    public function usesSingleSignOn(): bool
    {
        return $this->oidc_subject !== null;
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
