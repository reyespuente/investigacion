<?php

namespace App\Http\Controllers;

use App\Models\Researcher;
use App\Services\AdminConfirmation;
use App\Services\GoogleIdentity;
use App\Services\ResearcherClaim;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        $profileId = filter_var($r->query('perfil'), FILTER_VALIDATE_INT);
        $target = $profileId ? Researcher::find($profileId) : null;

        return view('auth.login', compact('target'));
    }

    public function authenticate(Request $r)
    {
        $d = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $d['email'] = mb_strtolower(trim($d['email']));
        $d['active'] = true;
        $d['google_only'] = false;
        if (! Auth::attempt($d, $r->boolean('remember'))) {
            return back()->withErrors(['email' => 'No fue posible iniciar sesión con esos datos.'])->onlyInput('email');
        }
        $r->session()->forget(['admin_google_sign_in', 'admin_google_confirmed', 'admin_google_pending']);
        $r->session()->regenerate();

        return redirect()->intended(route('account'));
    }

    public function google(Request $r)
    {
        abort_unless(config('services.google.client_id') && config('services.google.client_secret'), 503, 'El acceso institucional todavía no está disponible.');
        $profileId = filter_var($r->query('perfil'), FILTER_VALIDATE_INT);
        $r->session()->put('researcher_claim', $profileId ?: null);

        return Socialite::driver('google')->scopes(['openid', 'email', 'profile'])->with(['hd' => (count(config('catalogue.domains')) === 1 ? config('catalogue.domains')[0] : '*'), 'prompt' => 'select_account'])->redirect();
    }

    public function callback(Request $r, GoogleIdentity $resolver, ResearcherClaim $claim): RedirectResponse
    {
        if ($r->user()) {
            return $this->confirmGoogleCallback($r, $resolver);
        }
        try {
            $identity = Socialite::driver('google')->user();
        } catch (\Throwable) {
            return redirect()->route('login', ['perfil' => $r->session()->pull('researcher_claim')])
                ->withErrors(['google' => 'No se completó el acceso de Google. Intenta nuevamente.']);
        }$u = $resolver->resolve($identity);
        Auth::login($u);
        $r->session()->forget(['admin_google_confirmed', 'admin_google_pending']);
        $r->session()->regenerate();
        AdminConfirmation::recordGoogleSignIn($r);

        if ($profileId = $r->session()->pull('researcher_claim')) {
            $r->session()->forget('url.intended');
            $claim->link($u, Researcher::findOrFail($profileId));

            return redirect()->route('editor.create')->with('success', 'Perfil vinculado. Ya puedes agregar artículos.');
        }

        return redirect()->intended(route('account'));
    }

    public function confirmGoogle(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->role === 'admin' && AdminConfirmation::usesGoogle($request), 403);
        abort_unless(config('services.google.client_id') && config('services.google.client_secret'), 503, 'El acceso institucional todavía no está disponible.');
        $data = $request->validate(['volver' => 'required|in:usuarios,perfil,sistema', 'usuario' => 'required_if:volver,perfil|nullable|integer|min:1']);
        $returnTo = match ($data['volver']) {
            'usuarios' => route('admin.users.index', absolute: false),
            'perfil' => route('admin.user.profile.edit', $data['usuario'], absolute: false),
            'sistema' => route('admin.system', absolute: false),
        };
        $request->session()->forget('admin_google_confirmed');
        $request->session()->put('admin_google_pending', ['user_id' => $user->id, 'return_to' => $returnTo, 'at' => now()->timestamp]);

        return Socialite::driver('google')->scopes(['openid', 'email', 'profile'])
            ->with(['prompt' => 'select_account', 'login_hint' => $user->email])->redirect();
    }

    private function confirmGoogleCallback(Request $request, GoogleIdentity $resolver): RedirectResponse
    {
        $user = $request->user();
        $pending = $request->session()->pull('admin_google_pending');
        if (! is_array($pending)) {
            return redirect()->route('account');
        }
        $elapsed = now()->timestamp - $pending['at'];
        abort_unless($user->role === 'admin' && $user->active && ! $user->must_change_password && AdminConfirmation::usesGoogle($request)
            && $pending['user_id'] === $user->id && $elapsed >= 0 && $elapsed < 600, 403);
        try {
            $identity = Socialite::driver('google')->user();
        } catch (\Throwable) {
            return redirect()->to($pending['return_to'])->withErrors(['google_confirmation' => 'No se completó la confirmación con Google. Intenta nuevamente.']);
        }
        if (! $resolver->confirmsAccount($user, $identity)) {
            return redirect()->to($pending['return_to'])->withErrors(['google_confirmation' => 'Selecciona la misma cuenta de Google con la que iniciaste sesión.']);
        }
        $request->session()->regenerate();
        AdminConfirmation::recordGoogleConfirmation($request);

        return redirect()->to($pending['return_to'])->with('success', 'Identidad confirmada con Google durante cinco minutos.');
    }

    public function logout(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect()->route('home');
    }

    public function change(Request $request): View
    {
        abort_if($request->user()->google_only, 403);

        return view('auth.password', ['mode' => 'change']);
    }

    public function update(Request $r)
    {
        abort_if($r->user()->google_only, 403);
        $d = $r->validate(['current_password' => 'required|current_password', 'password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->mixedCase()->numbers()]]);
        $r->user()->update(['password' => Hash::make($d['password']), 'must_change_password' => false, 'remember_token' => Str::random(60)]);
        $r->session()->regenerate();

        return redirect()->route('account')->with('success', 'Contraseña actualizada.');
    }

    public function forgot()
    {
        return view('auth.password', ['mode' => 'forgot']);
    }

    public function sendReset(Request $r)
    {
        $r->validate(['email' => 'required|email']);
        Password::sendResetLink(['email' => mb_strtolower(trim($r->email)), 'active' => true, 'google_only' => false]);

        return back()->with('success', 'Si hay una cuenta habilitada con contraseña para ese correo, recibirás un enlace para restablecerla.');
    }

    public function reset(Request $r, string $token)
    {
        return view('auth.password', ['mode' => 'reset', 'token' => $token, 'email' => $r->query('email')]);
    }

    public function storeReset(Request $r)
    {
        $d = $r->validate(['token' => 'required', 'email' => 'required|email', 'password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->mixedCase()->numbers()]]);
        $status = Password::reset($d + ['active' => true, 'google_only' => false], function ($u, $password) {
            $u->forceFill(['password' => Hash::make($password), 'must_change_password' => false, 'remember_token' => Str::random(60)])->save();
        });

        return $status === Password::PASSWORD_RESET ? redirect()->route('login')->with('success', 'Contraseña restablecida.') : back()->withErrors(['email' => 'El enlace no es válido o ya venció.']);
    }
}
