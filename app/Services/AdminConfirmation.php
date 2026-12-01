<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminConfirmation
{
    private const VALID_SECONDS = 300;

    public static function recordGoogleConfirmation(Request $request): void
    {
        $request->session()->put('admin_google_confirmed', [
            'user_id' => $request->user()->id,
            'google_id' => $request->user()->google_id,
            'at' => now()->timestamp,
        ]);
    }

    public static function googleIsConfirmed(Request $request): bool
    {
        $user = $request->user();
        $confirmation = $request->session()->get('admin_google_confirmed');
        if (! $user?->google_only || ! $user->google_id || ! is_array($confirmation)
            || ($confirmation['user_id'] ?? null) !== $user->id || ($confirmation['google_id'] ?? null) !== $user->google_id
            || ! is_int($confirmation['at'] ?? null)) {
            return false;
        }
        $elapsed = now()->timestamp - $confirmation['at'];

        return $elapsed >= 0 && $elapsed < self::VALID_SECONDS;
    }

    /** @return list<string> */
    public static function passwordRules(Request $request): array
    {
        if (! $request->user()->google_only) {
            return ['required', 'current_password'];
        }
        if (! self::googleIsConfirmed($request)) {
            throw ValidationException::withMessages(['google_confirmation' => 'Confirma tu identidad con Google antes de continuar.']);
        }

        return ['exclude'];
    }
}
