<?php

namespace App\Oidc;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds or creates the local user of a person who signs in with single sign-on, and brings their name, email
 * address and role up to date (integration contract 1):
 *
 *  1. the user linked to the token's subject;
 *  2. otherwise the user with the token's email address (case-insensitive), if the provider has verified it;
 *  3. otherwise a new user without a password.
 *
 * The provider decides the role, so the last-administrator check of the user administration does not apply. A
 * deactivated user stays deactivated; the caller refuses them.
 */
final class UserLinker
{
    /** @throws LinkingRefused */
    public function link(Claims $claims, UserRole $role): User
    {
        $email = Str::lower($claims->email);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new LinkingRefused('no_email');
        }
        $name = mb_substr($claims->name !== '' ? $claims->name : $email, 0, 100);

        try {
            return $this->linkOnce($claims, $role, $email, $name);
        } catch (UniqueConstraintViolationException) {
            // Two first sign-ins of the same person at the same time: the other one created the user.
            return $this->linkOnce($claims, $role, $email, $name);
        }
    }

    private function linkOnce(Claims $claims, UserRole $role, string $email, string $name): User
    {
        return DB::transaction(function () use ($claims, $role, $email, $name): User {
            $user = User::query()->where('oidc_subject', $claims->subject)->first();
            if ($user !== null) {
                $attributes = ['name' => $name, 'role' => $role];
                // A changed email address is taken over unless another user has it.
                if ($email !== $user->email && User::query()->whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->id)->doesntExist()) {
                    $attributes['email'] = $email;
                }
                $user->forceFill($attributes)->save();

                return $user;
            }

            $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            if ($user !== null) {
                // Linked to another single sign-on account, the provider has not verified the address, or a person of
                // the example data (their addresses end in .invalid, so this is only a safeguard).
                if ($user->oidc_subject !== null || ! $claims->emailVerified || $user->demo) {
                    throw new LinkingRefused('email_conflict');
                }
                $user->forceFill(['oidc_subject' => $claims->subject, 'name' => $name, 'role' => $role])->save();

                return $user;
            }

            return User::query()->forceCreate([
                'name' => $name,
                'email' => $email,
                'email_verified_at' => $claims->emailVerified ? now() : null,
                'password' => null,
                'oidc_subject' => $claims->subject,
                'role' => $role,
                'locale' => app()->getLocale(),
                'is_active' => true,
            ]);
        });
    }
}
