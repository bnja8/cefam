{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends(auth()->check() ? 'layouts.app' : 'layouts.error-guest')

@section('title', 'No se pudo cargar')

@section('content')
    @include('errors.partials.status', [
        'statusCode' => '403',
        'heading' => 'No se pudo cargar',
        'message' => 'No fue posible mostrar el contenido solicitado.',
        'icon' => 'fa-lock',
        'showStatusCode' => false,
    ])
@endsection
