{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@props(['id', 'value' => null, 'name' => 'telefono', 'label' => 'Teléfono', 'identityField' => false, 'userProfessionalDetail' => false])
<div class="form-group" @if ($userProfessionalDetail) data-user-professional-details @endif>
    <label for="{{ $id }}">{{ $label }}</label>
    <div class="mobile-phone-input">
        <span aria-hidden="true">+56 9</span>
        <input
            class="form-control"
            id="{{ $id }}"
            name="{{ $name }}"
            type="text"
            inputmode="numeric"
            pattern="[0-9]{8}"
            maxlength="8"
            autocomplete="tel-national"
            placeholder="12345678"
            aria-label="{{ $label }}; ingresa los 8 dígitos después de +56 9"
            data-chilean-mobile-phone
            @if ($identityField) data-patient-identity-field @endif
            @if ($identityField) data-person-identity-field @endif
            @if ($identityField) data-person-field="{{ $name }}" @endif
            value="{{ \App\Support\People\ChileanMobilePhone::inputValue(old($name, $value)) }}"
        >
    </div>
    <small>Ingresa los 8 dígitos del número móvil.</small>
    @error($name)<small class="field-error">{{ $message }}</small>@enderror
</div>
