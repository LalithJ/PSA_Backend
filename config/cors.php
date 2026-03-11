<?php

return [
    'paths' => ['api/*', 'sanctum/*', 'login', 'logout', 'register', 'csrf-cookie'],
    'allowed_origins' => ['http://localhost:3000', 'http://localhost:3001'],
    'allowed_methods' => ['*'],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
