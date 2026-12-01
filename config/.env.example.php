<?php
// ============================================================
// TSHS Work Immersion Portal — Environment Secrets TEMPLATE
// ============================================================
// Copy this file to .env.php and fill in real values.
// Never commit .env.php to version control.
// ============================================================

// Database Credentials (uncomment and set for production deployment)
// define('DB_HOST', 'localhost');
// define('DB_PORT', '3306');
// define('DB_NAME', 'tshs_portal');
// define('DB_USER', 'root');
// define('DB_PASS', '');

// SMTP Email Credentials
define('MAIL_HOST',       'smtp.gmail.com');
define('MAIL_PORT',       587);
define('MAIL_USERNAME',   'your-email@gmail.com');   // <- Your Gmail address
define('MAIL_PASSWORD',   'xxxx xxxx xxxx xxxx');    // <- Your 16-char Google App Password
define('MAIL_FROM_EMAIL', 'noreply@yourdomain.edu.ph');
define('MAIL_FROM_NAME',  'TSHS Work Immersion Portal');
define('MAIL_ENCRYPTION', 'tls');
define('MAIL_TIMEOUT',    15);

// Setup endpoint protection token
// Set this to a long random string before use.
define('SETUP_TOKEN', 'change-me-to-something-long-and-random');

// Allowed CORS origin(s) for separated web/api deployment.
// Supports a single origin or comma-separated list, e.g.:
//   define('CORS_ORIGIN', 'https://portal.yourdomain.edu.ph,https://www.portal.yourdomain.edu.ph');
define('CORS_ORIGIN', 'https://tshsimmersion.site,https://www.tshsimmersion.site');

// Public URL of the deployed `web/index.html` (used in credential emails)
// define('PORTAL_URL', 'https://tshsimmersion.site/index.html');
