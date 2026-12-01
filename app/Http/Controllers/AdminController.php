<?php

namespace App\Http\Controllers;

use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use App\Services\AdminConfirmation;
use App\Services\Audit;
use App\Services\PublicationReview;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    private const USER_ROLES = ['member' => 'Investigador', 'admin' => 'Administrador'];

    private function admin()
    {
        abort_unless(auth()->user()?->role === 'admin', 403);
    }

    private function queue(Request $r)
    {
        $r->validate(['status' => 'nullable|in:review,incomplete,rejected,published', 'q' => 'nullable|string|max:200', 'researcher' => 'nullable|integer|exists:researchers,id', 'ready' => 'nullable|in:1,0,2', 'paper' => 'nullable|integer']);
        $q = Publication::query()->where('status', $r->input('status', 'review'));
        if ($r->filled('q')) {
            $q->where('search_text', 'like', '%'.mb_strtolower($r->q).'%');
        }
        if ($r->filled('researcher')) {
            $q->whereHas('researchers', fn ($query) => $query->where('researchers.id', $r->researcher)->whereIn('publication_researcher.state', ['confirmed', 'pending']));
        }
        if ($r->filled('ready')) {
            $condition = function ($query) {
                $query->whereNotNull('year')->where('title', '<>', '')->whereNotNull('venue')->where('venue', '<>', '')->where('authors', '<>', '[]');
            };
            if (in_array($r->ready, ['1', '2'], true)) {
                $q->where($condition);
            } else {
                $q->whereNot(fn ($query) => $condition($query));
            }
            if ($r->ready === '2') {
                $q->whereHas('researchers', fn ($query) => $query->where('publication_researcher.state', 'confirmed'))->whereDoesntHave('researchers', fn ($query) => $query->where('publication_researcher.state', 'pending'));
            }
        }

        return $q;
    }

    public function index(Request $r)
    {
        $this->admin();
        $q = $this->queue($r);
        $publications = (clone $q)->with('researchers')->orderBy('id')->paginate(25)->withQueryString();
        $selected = $r->filled('paper') ? (clone $q)->with('researchers')->findOrFail($r->paper) : $publications->first();

        return view('admin.index', ['publications' => $publications, 'selected' => $selected, 'counts' => Publication::selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'), 'researchers' => Researcher::orderBy('name')->get()]);
    }

    public function users(): View
    {
        $this->admin();

        return view('admin.users', [
            'users' => User::with('researcher')->orderByDesc('id')->paginate(20),
            'researchers' => Researcher::whereNull('user_id')->orderBy('name')->get(),
            'roles' => self::USER_ROLES,
        ]);
    }

    public function createResearcher(): View
    {
        $this->admin();

        return view('admin.researcher-create');
    }

    public function storeResearcher(Request $request): RedirectResponse
    {
        $this->admin();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:500'],
            'department' => ['nullable', 'string', 'max:250'],
        ], [
            'name.required' => 'Escribe el nombre público del investigador.',
            'name.string' => 'El nombre público debe ser texto.',
            'name.max' => 'El nombre público no puede superar los 500 caracteres.',
            'department.string' => 'El departamento debe ser texto.',
            'department.max' => 'El departamento no puede superar los 250 caracteres.',
        ]);

        $profile = DB::transaction(function () use ($request, $data) {
            $actorId = $request->user()->id;
            $this->lockManagedUser($actorId, $actorId);
            $researcher = Researcher::create($data + ['original_name' => $data['name'], 'origin' => 'manual']);
            Audit::record('researcher', $researcher->id, 'created', null, $researcher->toArray());

            return $researcher;
        });

        return redirect()->route('admin.researchers.edit', $profile)
            ->with('success', 'Perfil público creado. Puedes completar sus datos o vincularlo a una cuenta desde Usuarios.');
    }

    public function editUserProfile(User $user): View|RedirectResponse
    {
        $this->admin();
        if ($user->researcher) {
            return redirect()->route('admin.researchers.edit', $user->researcher);
        }

        return view('admin.user-profile', [
            'user' => $user,
            'researchers' => Researcher::whereNull('user_id')->orderBy('name')->orderBy('id')->get(),
        ]);
    }

    public function assignUserProfile(Request $request, User $user): RedirectResponse
    {
        $this->admin();
        $data = $request->validate([
            'researcher_id' => ['required', 'integer', 'exists:researchers,id'],
            'current_password' => AdminConfirmation::passwordRules($request),
        ], ['current_password.current_password' => 'La contraseña actual no es correcta.']);

        DB::transaction(function () use ($request, $user, $data) {
            $target = $this->lockManagedUser($request->user()->id, $user->id);
            $profile = Researcher::lockForUpdate()->findOrFail($data['researcher_id']);
            if ($profile->user_id === $target->id) {
                return;
            }
            if ($profile->user_id !== null || $target->researcher()->exists()) {
                throw ValidationException::withMessages([
                    'researcher_id' => 'El perfil o la cuenta ya tiene un vínculo. No se cambió ninguna asignación.',
                ])->redirectTo(route('admin.user.profile.edit', $target));
            }

            $profile->update(['user_id' => $target->id]);
            Audit::record('researcher', $profile->id, 'admin_assignment', null, ['user_id' => $target->id]);
        }, 3);

        return redirect()->route('admin.researchers.edit', $data['researcher_id'])
            ->with('success', 'Perfil vinculado a la cuenta.');
    }

    public function review(Request $r, Publication $publication, PublicationReview $review)
    {
        $this->admin();
        $review->decide($r, $publication, true);
        $filters = $r->only(['status', 'q', 'researcher', 'ready']);
        if ($r->input('intent') === 'next') {
            $q = $this->queue(new Request($filters));
            $next = (clone $q)->where('id', '>', $publication->id)->orderBy('id')->value('id') ?? $q->orderBy('id')->value('id');
            if ($next) {
                $filters['paper'] = $next;
            }
        } else {
            $filters['status'] = $r->decision;
            $filters['paper'] = $publication->id;
        }

        return redirect()->route('admin', $filters)->with('success', 'Decisión guardada con sus autorías.');
    }

    public function batch(Request $r, PublicationReview $review)
    {
        $this->admin();
        $data = $r->validate(['items' => 'required|array|min:1|max:25', 'items.*' => 'required|integer|min:1', 'checked' => 'accepted']);
        DB::transaction(function () use ($data, $r, $review) {
            $items = $data['items'];
            ksort($items, SORT_NUMERIC);
            foreach ($items as $id => $version) {
                abort_unless(ctype_digit((string) $id), 422);
                $paper = Publication::with('researchers')->lockForUpdate()->findOrFail($id);
                abort_unless($paper->batchReviewReady(), 422, 'Una referencia tiene datos incompletos o autorías pendientes. Revísala individualmente.');
                $single = new Request(['version' => $version, 'decision' => 'published', 'reason' => 'Revisión por lote: metadatos y autorías comprobados']);
                $single->setUserResolver(fn () => $r->user());
                $review->decide($single, $paper, true);
            }
        });

        return redirect()->route('admin', $r->only(['status', 'q', 'researcher', 'ready']))->with('success', (count($data['items']) === 1 ? 'Una referencia publicada' : count($data['items']).' referencias publicadas').' con historial individual.');
    }

    public function createUser(Request $r): RedirectResponse
    {
        $this->admin();
        $email = $r->input('email');
        if (is_string($email)) {
            $r->merge(['email' => Str::lower(trim($email))]);
        }
        $googleOnly = $r->input('login_method') === 'google';
        $d = $r->validate([
            'login_method' => ['sometimes', 'required', Rule::in(['password', 'google'])],
            'name' => [Rule::requiredIf(! $googleOnly), 'nullable', 'string', 'max:250'],
            'email' => 'required|email|max:254|unique:users',
            'password' => ['exclude_if:login_method,google', 'required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()],
            'role' => ['required', Rule::in(array_keys(self::USER_ROLES))],
            'researcher_id' => 'nullable|integer|exists:researchers,id',
        ], [
            'login_method.required' => 'Selecciona la forma de acceso de la nueva cuenta.',
            'login_method.in' => 'Selecciona Solo Google o Contraseña temporal.',
            'name.required' => 'Escribe el nombre si la cuenta usará una contraseña temporal.',
            'name.string' => 'El nombre de la cuenta debe ser texto.',
            'name.max' => 'El nombre de la cuenta no puede superar los 250 caracteres.',
            'email.required' => 'Escribe el correo de la nueva cuenta.',
            'email.email' => 'Escribe un correo electrónico válido.',
            'email.max' => 'El correo no puede superar los 254 caracteres.',
            'email.unique' => 'Ya existe una cuenta con ese correo. Búscala en Usuarios para cambiar su rol o vincular un perfil.',
            'password.required' => 'Escribe una contraseña temporal para la nueva cuenta o elige Solo Google.',
            'password.string' => 'La contraseña temporal debe ser texto.',
            'password.confirmed' => 'Las dos contraseñas temporales no coinciden.',
            'password.min' => 'La contraseña temporal debe tener al menos 12 caracteres.',
            'password.password.mixed' => 'La contraseña temporal debe incluir mayúsculas y minúsculas.',
            'password.password.letters' => 'La contraseña temporal debe incluir letras.',
            'password.password.numbers' => 'La contraseña temporal debe incluir un número.',
            'role.required' => 'Selecciona el rol de la nueva cuenta.',
            'role.in' => 'Selecciona Investigador o Administrador.',
            'researcher_id.integer' => 'Selecciona un perfil válido de la lista.',
            'researcher_id.exists' => 'Ese perfil ya no está disponible. Selecciona otro.',
        ]);
        if ($googleOnly && ! in_array(Str::afterLast($d['email'], '@'), config('catalogue.domains'), true)) {
            throw ValidationException::withMessages(['email' => 'Para ingresar con Google, usa un correo de un dominio institucional permitido.']);
        }
        if ($d['role'] === 'admin' || ! empty($d['researcher_id'])) {
            $r->validate(['current_password' => AdminConfirmation::passwordRules($r)], [
                'current_password.required' => 'Escribe tu contraseña actual de administrador para autorizar el alta o la vinculación. No es una contraseña para la nueva cuenta.',
                'current_password.current_password' => 'Tu contraseña actual de administrador no es correcta.',
            ]);
        }

        $actorId = $r->user()->id;
        DB::transaction(function () use ($actorId, $d, $googleOnly) {
            $this->lockManagedUser($actorId, $actorId);
            $u = User::create([
                'name' => $d['name'] ?? $d['email'],
                'email' => $d['email'],
                'password' => Hash::make($googleOnly ? Str::random(64) : $d['password']),
                'role' => $d['role'],
                'google_only' => $googleOnly,
                'must_change_password' => ! $googleOnly,
            ]);
            if (! empty($d['researcher_id'])) {
                $profile = Researcher::lockForUpdate()->find($d['researcher_id']);
                if (! $profile || $profile->user_id !== null) {
                    throw ValidationException::withMessages([
                        'researcher_id' => 'Ese perfil ya no está disponible. No se creó la cuenta.',
                    ]);
                }
                $profile->update(['user_id' => $u->id]);
                Audit::record('researcher', $profile->id, 'admin_assignment', null, ['user_id' => $u->id]);
            }
            Audit::record('user', $u->id, 'created', null, ['email' => $u->email, 'role' => $u->role, 'google_only' => $googleOnly]);
        });

        return back()->with('success', $googleOnly
            ? 'Cuenta creada. Su titular puede entrar con Google usando el correo registrado.'
            : 'Cuenta creada. Deberá cambiar su contraseña al entrar.');
    }

    public function updateUserRole(Request $request, User $user): RedirectResponse
    {
        $this->admin();
        $data = $request->validateWithBag('userRole'.$user->id, [
            'role' => ['required', Rule::in(array_keys(self::USER_ROLES))],
            'current_password' => AdminConfirmation::passwordRules($request),
        ], ['current_password.current_password' => 'La contraseña actual no es correcta.']);
        $actorId = $request->user()->id;
        abort_if($user->id === $actorId, 422, 'No puedes cambiar el rol de tu propia cuenta.');

        $changed = DB::transaction(function () use ($actorId, $user, $data) {
            $target = $this->lockManagedUser($actorId, $user->id);
            if ($target->role === $data['role']) {
                return false;
            }
            abort_if($target->isPrimaryAdministrator() && $data['role'] !== 'admin', 422, 'No puedes quitar el rol del administrador principal.');

            $previousRole = $target->role;
            $target->update(['role' => $data['role']]);
            Audit::record('user', $target->id, 'role_changed', ['role' => $previousRole], ['role' => $target->role]);

            return true;
        });

        return back()->with('success', $changed ? 'Rol actualizado.' : 'La cuenta ya tiene ese rol.');
    }

    private function lockManagedUser(int $actorId, int $userId): User
    {
        $accounts = User::whereIn('id', [$actorId, $userId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $actor = $accounts->get($actorId);
        abort_unless($actor && $actor->role === 'admin' && $actor->active && ! $actor->must_change_password, 403);
        $target = $accounts->get($userId);
        abort_unless($target, 404);

        return $target;
    }

    public function toggleUser(Request $r, User $user)
    {
        $this->admin();
        abort_if($user->id === $r->user()->id || $user->email === config('catalogue.admin_email'), 422, 'No puedes desactivar al administrador principal ni tu propia cuenta.');
        $user->update(['active' => ! $user->active, 'remember_token' => Str::random(60)]);
        if (! $user->active) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }Audit::record('user', $user->id, 'active_changed', null, ['active' => $user->active]);

        return back()->with('success', 'Acceso actualizado.');
    }

    public function history()
    {
        $this->admin();

        return view('admin.history', ['events' => DB::table('audit_events')->leftJoin('users', 'users.id', '=', 'audit_events.user_id')->select('audit_events.*', 'users.name as actor')->orderByDesc('audit_events.id')->paginate(40)]);
    }

    public function attribution(Request $r, Publication $publication)
    {
        $this->admin();
        $d = $r->validate(['researcher_id' => 'required|integer|exists:researchers,id', 'state' => 'required|in:confirmed,pending,rejected', 'reason' => 'required|string|max:2000']);
        DB::transaction(function () use ($publication, $d) {
            $paper = Publication::lockForUpdate()->findOrFail($publication->id);
            $before = $paper->researchers()->whereKey($d['researcher_id'])->first()?->pivot?->toArray();
            $paper->researchers()->syncWithoutDetaching([$d['researcher_id'] => ['state' => $d['state'], 'evidence' => 'admin_review']]);
            $paper->increment('revision');
            Audit::record('publication', $paper->id, 'attribution_review', $before, ['researcher_id' => $d['researcher_id'], 'state' => $d['state']], $d['reason']);
        });

        return back()->with('success', 'Atribución actualizada con su motivo de revisión.');
    }
}
