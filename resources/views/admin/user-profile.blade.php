@extends('layouts.app')
@section('title', 'Vincular perfil')
@section('content')
<a class="back-link" href="{{ route('admin.users.index') }}">Usuarios</a>
<div class="page-heading">
    <h1>Vincular perfil</h1>
    <p>{{ $user->name }} · {{ $user->email }}</p>
</div>
@if($researchers->isEmpty())
    <p class="muted">No hay perfiles libres para vincular a esta cuenta.</p>
@else
    <form method="post" action="{{ route('admin.user.profile.assign', $user) }}" class="form-panel">
        @csrf
        @method('PATCH')
        <p>Selecciona el perfil público que corresponde a esta cuenta. El titular de la cuenta podrá administrarlo.</p>
        @include('admin.confirmation', ['confirmFor' => 'perfil', 'confirmUser' => $user->id])
        <label class="field"><span>Perfil de investigador</span>
            <select name="researcher_id" required>
                <option value="">Selecciona un perfil</option>
                @foreach($researchers as $researcher)
                    <option value="{{ $researcher->id }}" @selected((string) old('researcher_id') === (string) $researcher->id)>{{ $researcher->name }}@if($researcher->department) · {{ $researcher->department }}@endif · #{{ $researcher->id }}</option>
                @endforeach
            </select>
        </label>
        <p class="small muted">Si el correo de la cuenta es institucional, el perfil puede mostrarlo como contacto público cuando no tenga otro correo público configurado.</p>
        <button class="button">Vincular perfil</button>
    </form>
@endif
@endsection
