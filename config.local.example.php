<?php
// Copy to config.local.php (NOT committed) and fill in real values.
// On the server, keep DB_PATH outside public_html.
$OTS_SECRETS = [
    'SITE_URL'               => 'https://www.example.org',   // https, no trailing slash
    'DB_PATH'                => '/home/<account>/ots-data/ots.sqlite',
    'CLOUDINARY_CLOUD_NAME'  => '...',
    'CLOUDINARY_API_KEY'     => '...',
    'CLOUDINARY_API_SECRET'  => '...',
    'MAIL_PROVIDER'          => 'gmail',                     // gmail | resend | php | log
    'GMAIL_USER'             => '...',
    'GMAIL_APP_PASSWORD'     => '...',
    'RESEND_API_KEY'         => '',
    'ZEFFY_API_KEY'          => '...',
    // Only needed when starting from an empty database; remove after first admin login.
    // ADMIN_EMAIL must be a real mailbox the org controls (password resets go there).
    'ADMIN_EMAIL'            => 'ottawatamilsangam@gmail.com',
    'ADMIN_INITIAL_PASSWORD' => '',
];
