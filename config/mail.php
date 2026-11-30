<?php

$_envFile = __DIR__ . '/.env.php';
if (file_exists($_envFile) && !defined('MAIL_HOST')) {
    require_once $_envFile;
}

return [
    'driver'     => 'smtp',
    'host'       => defined('MAIL_HOST')       ? MAIL_HOST       : 'smtp.gmail.com',
    'port'       => defined('MAIL_PORT')       ? MAIL_PORT       : 587,
    'encryption' => defined('MAIL_ENCRYPTION') ? MAIL_ENCRYPTION : 'tls',
    'username'   => defined('MAIL_USERNAME')   ? MAIL_USERNAME   : '',
    'password'   => defined('MAIL_PASSWORD')   ? MAIL_PASSWORD   : '',
    'from_email' => defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : 'noreply@tshs.edu.ph',
    'from_name'  => defined('MAIL_FROM_NAME')  ? MAIL_FROM_NAME  : 'TSHS Work Immersion Portal',
    'timeout'    => defined('MAIL_TIMEOUT')    ? MAIL_TIMEOUT    : 15,
];
