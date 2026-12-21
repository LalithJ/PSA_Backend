<?php

return [
    'paths' => ['api/*', 'sanctum/*', 'login', 'logout', 'register', 'csrf-cookie'],
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000,http://localhost:3001'))
    ))),
    'allowed_methods' => ['*'],
    'allowed_headers' => ['*'],
    // Content-Disposition is read by the SPA to name downloaded exports
    // (ExportManager fetches the file as a Blob with a bearer token).
    'exposed_headers' => ['Content-Disposition'],
    'max_age' => 0,
    'supports_credentials' => true,
];
