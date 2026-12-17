{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f6f8;font-family:Arial,sans-serif;color:#17212b">
    <main style="max-width:600px;margin:0 auto;padding:28px;background:#fff;border-radius:8px">
        <h1 style="font-size:22px;margin-top:0">{{ $title }}</h1>
        <p style="line-height:1.6">{!! nl2br(e($message)) !!}</p>
        @if ($actionUrl && $actionLabel)
            <p style="margin:28px 0">
                <a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 18px;background:#176b55;color:#fff;text-decoration:none;border-radius:5px">{{ $actionLabel }}</a>
            </p>
        @endif
        <p style="font-size:12px;color:#59636e">Mensaje automático de Farmacia Asistencial. Si no reconoces esta acción, contacta a tu establecimiento.</p>
    </main>
</body>
</html>
