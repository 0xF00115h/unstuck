<?php
// DOCUMENTATION ONLY — never overwrite the existing live mail configuration.
// Illustrates keys consumed by cv-request-handler.php; actual host config may vary.
return [
    'enabled' => true,
    'sender' => 'REPLACE_WITH_SENDER_ADDRESS',
    'smtp_host' => 'mail.1984.is',
    'smtp_port' => 475,
    'smtp_username' => 'REPLACE_WITH_SMTP_USERNAME',
    'smtp_password' => 'REPLACE_WITH_SMTP_PASSWORD',
    'rate_salt' => 'REPLACE_WITH_OPTIONAL_PRIVATE_SALT',
];
