<?php
// Copy to thugil-config.php OUTSIDE public_html, then edit it privately. Never commit the filled file.
return [
    // Set a unique password (at least 12 characters) BEFORE going live. The first login
    // initializes a password hash in the private store. Thereafter change it in Store details.
    'initial_admin_password' => '',
    // Supabase PostgreSQL Session pooler (port 5432); NOT the transaction pooler on 6543.
    // Get the host from Supabase > Connect > Session pooler. Use a restricted DB login.
    'db_host' => '',
    'db_port' => 5432,
    'db_name' => 'postgres',
    'db_user' => '', // custom role, e.g. thugil_app.PROJECT_REF for Session pooler
    'db_password' => '',
    // Download your Supabase database root certificate. Use an absolute path outside public_html.
    'db_sslrootcert' => '',

    'site_url' => '', // e.g. https://your-domain.com/ (include any subdirectory)
    // Email: leave disabled until the authenticated sender is ready.
    // Use SMTP with PHPMailer (recommended), or the host's PHP mail() transport.
    'email_mode' => 'off', // smtp | mail | off
    'email_from' => '',    // mailbox on your verified store domain
    'email_to' => '',      // blank = email in Store details
    'smtp_host' => '', 'smtp_port' => 587, 'smtp_secure' => 'tls', // tls or ssl
    'smtp_user' => '', 'smtp_password' => '',
    // WhatsApp Business Cloud API: approved utility template with 3 body variables:
    // order reference, total (INR), payment method. Recipient must be opted in.
    'wa_token' => '', 'wa_phone_number_id' => '', 'wa_api_version' => '',
    'wa_template' => '', 'wa_language' => 'en', 'wa_to' => '', // blank = Store details WhatsApp
    // Optional browser Web Push (install Composer dependencies and generate VAPID keys).
    'vapid_subject' => '', // e.g. mailto:owner@example.com
    'vapid_public' => '', 'vapid_private' => '',
];
