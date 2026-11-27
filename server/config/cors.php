<?php
// Tắt CORS: API chỉ phục vụ chính trang web (cùng nguồn). Mặc định của Laravel mở "*" cho api/* — không cần và dễ bị lợi dụng.
return [
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
