<?php

return [
    'retention_days' => env('SECURITY_AUDIT_RETENTION_DAYS', 365),
    'alert_email' => env('SECURITY_AUDIT_ALERT_EMAIL'),
];
