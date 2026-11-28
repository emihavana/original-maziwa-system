<?php
require_once __DIR__ . '/db.php';

return [
    'host'         => $env['MAIL_HOST'] ?? '',
    'port'         => (int)($env['MAIL_PORT'] ?? 465),
    'username'     => $env['MAIL_USERNAME'] ?? '',
    'password'     => $env['MAIL_PASSWORD'] ?? '',
    'from_address' => $env['MAIL_FROM_ADDRESS'] ?? '',
    'from_name'    => $env['MAIL_FROM_NAME'] ?? 'Dairyfarm',
];