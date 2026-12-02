<?php
/**
 * Copy this file to app/config/config.php (the web installer does this for you)
 * and fill in your cPanel MySQL details.
 */
return [
    'db' => [
        'host'     => 'localhost',
        'port'     => 3306,
        'name'     => 'cpaneluser_rms',
        'user'     => 'cpaneluser_rms',
        'pass'     => '',
        'charset'  => 'utf8mb4',
    ],
    // Absolute URL of the install, no trailing slash. Leave empty to auto-detect.
    'base_url' => '',
    // Set to false on production. Shows PHP errors in the browser when true.
    'debug' => false,
    // Where Tabler is loaded from. 'auto' uses /assets/tabler when a local copy
    // is present (assets/tabler/dist/css/tabler.min.css), otherwise the CDN.
    'tabler' => [
        'source'       => 'auto',   // auto | local | cdn
        'version'      => '1.7.5',
        'icons_version'=> '3.53.0',
        'cdn'          => 'https://cdn.jsdelivr.net/npm',
    ],
    'security' => [
        'session_name'        => 'rms_session',
        'session_idle_mins'   => 120,
        'login_max_attempts'  => 5,     // per email/IP inside the window below
        'login_window_mins'   => 15,
        'password_min_length' => 10,
        'force_https'         => true,  // redirect http -> https when not on localhost
    ],
    'uploads' => [
        'max_bytes'  => 20 * 1024 * 1024,
        'extensions' => ['pdf','png','jpg','jpeg','gif','webp','txt','csv','doc','docx','xls','xlsx','ppt','pptx','zip'],
    ],
];
