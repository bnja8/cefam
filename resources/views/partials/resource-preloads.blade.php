@php
    $buildManifestPath = public_path('build/manifest.json');
    $buildManifest = is_file($buildManifestPath)
        ? json_decode(file_get_contents($buildManifestPath), true)
        : [];
    $preloadFontFiles = [
        'node_modules/@fontsource-variable/inter/files/inter-latin-wght-normal.woff2',
        'node_modules/@fortawesome/fontawesome-free/webfonts/fa-solid-900.woff2',
        'node_modules/@fortawesome/fontawesome-free/webfonts/fa-regular-400.woff2',
    ];
@endphp
@foreach ($preloadFontFiles as $manifestKey)
    @if (isset($buildManifest[$manifestKey]['file']))
        <link rel="preload" href="{{ asset('build/'.$buildManifest[$manifestKey]['file']) }}" as="font" type="font/woff2" crossorigin>
    @endif
@endforeach
