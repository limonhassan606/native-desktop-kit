<?php

return [
    /*
    | The id of the main window (NativePHP's default is "main"). The window title is pushed to this window, and
    | close-to-tray applies to it.
    */
    'window_id' => 'main',

    /*
    | Icon used for every window when the app has no logo (BrandingSource::logoContents() returns null), e.g.
    | public_path('icons/icon-512.png'). Null = leave NativePHP's own icon.
    */
    'default_icon' => null,

    /* Edge length of the square PNG built from the logo (Windows icons go up to 256). */
    'icon_size' => 256,

    'tunnel' => [
        /* Full paths of the tunnel programs when they are not on PATH (null = look them up). */
        'binaries' => ['cloudflared' => null, 'ngrok' => null],
        /* Extra folders searched after PATH (null = the usual install folders of the OS; [] = none). */
        'search_dirs' => null,
        /* Local port where cloudflared reports its status (used to discover the public address). */
        'cloudflared_metrics_port' => (int) env('NATIVE_TUNNEL_METRICS_PORT', 49312),
        /* ngrok's local inspection API. */
        'ngrok_api' => env('NATIVE_NGROK_API', 'http://127.0.0.1:4040'),
    ],

    'lan' => [
        /* Default port of the listener that lets other devices on the network open the app. */
        'port' => (int) env('NATIVE_LAN_PORT', 8800),
    ],
];
