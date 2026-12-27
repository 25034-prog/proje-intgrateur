<?php
// ============================================================
// CONFIGURATION SMTP UNIQUE (invitations d'équipe + jury)
// Le mot de passe se change ICI, une seule fois.
// ============================================================
if (!defined('SMTP_HOST'))   define('SMTP_HOST', 'smtp.gmail.com');
if (!defined('SMTP_USER'))   define('SMTP_USER', '');
if (!defined('SMTP_PASS'))   define('SMTP_PASS', '');   // mot de passe d'application Google (16 lettres, sans espaces)
if (!defined('SMTP_PORT'))   define('SMTP_PORT', 587);
if (!defined('SMTP_SECURE')) define('SMTP_SECURE', 'tls');
