@extends('layouts.app')
@section('title', 'Crear perfil de investigador')
@section('content')
<a class="back-link" href="{{ route('admin.users.index') }}">Usuarios</a>
<div class="page-heading">
    <h1>Crear perfil de investigador</h1>
    <p class="muted">El perfil aparecerá en el directorio público. Esto no crea una cuenta ni le concede acceso a nadie.</p>
</div>
<form method="post" action="{{ route('admin.researchers.store') }}" class="form-panel">
    @csrf
    @include('partials.field', ['name' => 'name', 'label' => 'Nombre público del investigador', 'required' => true])
    @include('partials.field', ['name' => 'department', 'label' => 'Departamento o área (opcional)'])
    <button class="button">Crear perfil</button>
</form>
@endsection
