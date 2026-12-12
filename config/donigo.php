<?php

return [
    'brand_name' => env('BRAND_NAME', 'Livraison'),
    'setup_token' => env('SETUP_TOKEN', ''),
    'deploy_token' => env('DEPLOY_TOKEN', ''),
    'cron_token' => env('CRON_TOKEN', ''),
    // Sessions des applications mobiles : fin après N jours SANS aucune utilisation (renouvelée à chaque usage).
    'mobile_session_idle_days' => (int) env('MOBILE_SESSION_IDLE_DAYS', 90),
    'invitation_ttl_hours' => (int) env('INVITATION_TTL_HOURS', 72),
    'documents_max_kb' => 8192,
    'documents_mimes' => ['pdf', 'jpg', 'jpeg', 'png'],
    'timezone_display' => 'Africa/Abidjan',
];
