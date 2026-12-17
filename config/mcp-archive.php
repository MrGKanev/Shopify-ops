<?php

return [
    'refresh_profiles' => json_decode((string) env('MCP_ARCHIVE_REFRESH_PROFILES', '[]'), true),
    'attempt_retention_days' => env('MCP_ARCHIVE_ATTEMPT_RETENTION_DAYS'),
    'retention_days' => (int) env('MCP_ARCHIVE_RETENTION_DAYS', 365),
    'catalog_transition_retention_days' => env('MCP_ARCHIVE_CATALOG_TRANSITION_RETENTION_DAYS'),
    'shipment_transition_retention_days' => env('MCP_ARCHIVE_SHIPMENT_TRANSITION_RETENTION_DAYS'),
    'daily_rollup_retention_days' => env('MCP_ARCHIVE_DAILY_ROLLUP_RETENTION_DAYS'),
];
