<?php

return [
    'refresh_profiles' => json_decode((string) env('MCP_ARCHIVE_REFRESH_PROFILES', '[]'), true),
    'retention_days' => (int) env('MCP_ARCHIVE_RETENTION_DAYS', 365),
];
