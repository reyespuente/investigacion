@if(\App\Services\AdminConfirmation::usesGoogle(request()))
    @if(\App\Services\AdminConfirmation::googleIsConfirmed(request()))
        <p class="small muted">Identidad confirmada con Google.</p>
    @else
        <p class="small muted"><a href="{{ route('auth.google.confirm', ['volver' => $confirmFor, 'usuario' => $confirmUser ?? null]) }}">Confirmar identidad con Google</a> antes de continuar.</p>
    @endif
@else
    @include('partials.field', [
        'name' => 'current_password', 'label' => $confirmationLabel ?? 'Tu contraseña actual de administrador',
        'type' => 'password', 'required' => $confirmationRequired ?? true, 'autocomplete' => 'current-password',
    ])
@endif
