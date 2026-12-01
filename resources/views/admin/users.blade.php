@extends('layouts.app')
@section('title','Usuarios')
@section('content')
<div class="workspace-heading"><div><p class="eyebrow">ACCESO Y PERFILES</p><h1>Usuarios</h1><p class="muted">Cuentas del portal y asignación de perfiles.</p></div><div class="button-row">
    <a class="button secondary" href="{{ route('admin.researchers.create') }}">Crear perfil de investigador</a>
    <a class="button" href="#crear-usuario">Crear usuario</a>
</div></div>
<div class="table-scroll"><table><thead><tr><th>Nombre</th><th>Correo privado</th><th>Perfil público</th><th>Rol</th><th>Acceso</th></tr></thead><tbody>
@foreach($users as $user)
    <tr>
        <td>{{ $user->name }}</td>
        <td>{{ $user->email }}@if($user->google_only)<div class="small muted">Solo Google</div>@endif</td>
        <td>
            @if($user->researcher)
                <a class="button secondary small-button" href="{{ route('admin.researchers.edit', $user->researcher) }}">Editar perfil</a>
            @else
                <a class="button secondary small-button" href="{{ route('admin.user.profile.edit', $user) }}">Vincular perfil</a>
                <div class="small muted">Sin perfil vinculado</div>
            @endif
        </td>
        <td>
            <span>{{ $roles[$user->role] ?? $user->role }}</span>
            @if($user->id !== auth()->id() && !($user->role === 'admin' && $user->isPrimaryAdministrator()))
                @php($roleErrors = $errors->getBag('userRole'.$user->id))
                <details @if($roleErrors->any()) open @endif>
                    <summary>Cambiar rol <span class="sr-only">de {{ $user->name }}</span></summary>
                    <form method="post" action="{{ route('admin.user.role', $user) }}">
                        @csrf
                        @method('PATCH')
                        <label class="field"><span>Nuevo rol</span>
                            <select name="role" required>
                                @foreach($roles as $role => $label)
                                    <option value="{{ $role }}" @selected(($roleErrors->any() ? old('role', $user->role) : $user->role) === $role)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        @include('admin.confirmation', ['confirmFor' => 'usuarios'])
                        @if($roleErrors->any())
                            <ul role="alert" class="small">
                                @foreach($roleErrors->all() as $error)<li>{{ $error }}</li>@endforeach
                            </ul>
                        @endif
                        <button class="button small-button">Guardar rol</button>
                    </form>
                </details>
            @endif
        </td>
        <td><form method="post" action="{{ route('admin.user.toggle', $user) }}">@csrf<button class="button secondary small-button">{{ $user->active ? 'Desactivar' : 'Activar' }}</button></form></td>
    </tr>
@endforeach
</tbody></table></div>{{ $users->links() }}
<section id="crear-usuario">
    <h2>Crear cuenta</h2>
    <p class="muted">Con Solo Google, registra el correo institucional exacto y elige el rol. No tienes que asignar una contraseña ni se envía una invitación por correo.</p>
    <form method="post" action="{{ route('admin.users') }}" class="form-panel">
        @csrf
        @include('partials.field', ['name' => 'login_method', 'label' => 'Forma de acceso', 'type' => 'select', 'value' => 'google', 'options' => ['google' => 'Solo Google', 'password' => 'Contraseña temporal']])
        @include('partials.field', ['name' => 'email', 'label' => 'Correo electrónico', 'type' => 'email', 'required' => true])
        @include('partials.field', ['name' => 'name', 'label' => 'Nombre', 'help' => 'Con Solo Google, puedes dejarlo vacío y se completará al iniciar sesión.'])
        <label class="field"><span>Rol</span><select name="role" required>
            @foreach($roles as $role => $label)
                <option value="{{ $role }}" @selected((session()->hasOldInput('login_method') ? old('role', 'member') : 'member') === $role)>{{ $label }}</option>
            @endforeach
        </select></label>
        <label class="field"><span>Perfil a asignar</span><select name="researcher_id">
            <option value="">Sin asignar</option>
            @foreach($researchers as $person)<option value="{{ $person->id }}" @selected(session()->hasOldInput('login_method') && (string) old('researcher_id') === (string) $person->id)>{{ $person->name }}</option>@endforeach
        </select></label>
        <details @if(old('login_method') === 'password') open @endif>
            <summary>Solo si elegiste contraseña temporal</summary>
            @include('partials.field', ['name' => 'password', 'label' => 'Contraseña temporal de la nueva cuenta', 'type' => 'password', 'autocomplete' => 'new-password'])
            @include('partials.field', ['name' => 'password_confirmation', 'label' => 'Repetir contraseña temporal', 'type' => 'password', 'autocomplete' => 'new-password'])
        </details>
        <fieldset>
            <legend>Confirmación del administrador</legend>
            <p class="small muted">Se requiere al dar de alta otro administrador o vincular un perfil. Esta confirmación es tuya, no de la nueva cuenta.</p>
            @include('admin.confirmation', ['confirmFor' => 'usuarios', 'confirmationRequired' => false])
        </fieldset>
        <button class="button">Crear usuario</button>
    </form>
</section>
@endsection
