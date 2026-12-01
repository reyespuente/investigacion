<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class GoogleIdentity
{
    public function resolve(object $identity): User
    {
        $email = $this->verifiedEmail($identity);
        $id = (string) $identity->getId();
        abort_unless($id !== '', 403);

        return DB::transaction(function () use ($identity, $email, $id) {
            $byId = User::where('google_id', $id)->first();
            if ($byId) {
                abort_unless($byId->email === $email && $byId->active, 403, 'La cuenta cambió o está desactivada. Contacta al administrador.');

                return $byId;
            }

            $user = User::where('email', $email)->lockForUpdate()->first() ?? new User(['email' => $email]);
            abort_unless($user->active && (! $user->google_id || $user->google_id === $id), 403);
            if (! $user->exists) {
                $user->fill(['name' => $identity->getName() ?: $email, 'password' => Hash::make(Str::random(64)), 'role' => 'member']);
            } elseif ($user->google_only && $user->name === $email) {
                $user->name = Str::limit(trim($identity->getName() ?? '') ?: $email, 250, '');
            }
            $user->fill(['google_id' => $id, 'email_verified_at' => now()]);
            $user->save();

            return $user;
        }, 3);
    }

    public function confirmsAccount(User $user, object $identity): bool
    {
        $email = $this->verifiedEmail($identity);

        return $user->google_id !== null && $user->google_id === (string) $identity->getId() && $user->email === $email;
    }

    private function verifiedEmail(object $identity): string
    {
        $email = mb_strtolower(trim($identity->getEmail() ?? ''));
        $raw = $identity->user;
        abort_unless(filter_var($email, FILTER_VALIDATE_EMAIL) && in_array(Str::afterLast($email, '@'), config('catalogue.domains'), true)
            && (($raw['email_verified'] ?? $raw['verified_email'] ?? false) === true), 403, 'Utiliza una cuenta verificada de un dominio institucional permitido.');

        return $email;
    }
}
