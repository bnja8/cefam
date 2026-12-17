{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends(auth()->check() ? 'layouts.app' : 'layouts.error-guest')

@section('title', 'Página no encontrada')

@section('content')
    @include('errors.partials.status', [
        'statusCode' => '404',
        'heading' => 'Página no encontrada',
        'message' => 'Puede que ya no esté disponible o que la dirección haya cambiado.',
        'icon' => 'fa-circle-question',
        'showStatusCode' => false,
    ])
@endsection
