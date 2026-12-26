import path from 'node:path';

const port = process.env.E2E_PORT ?? '8010';

export const baseURL = `http://127.0.0.1:${port}`;

/**
 * Environment for the app under test. Real environment variables take precedence over .env,
 * so everything that could touch the developer's data or an outside service is pinned here.
 * HTTPS_PROXY/HTTP_PROXY point at a closed port, so any outbound call (Shopify, ShipStation,
 * Slack...) fails fast instead of leaving the machine.
 */
export const appEnv = {
    E2E_PORT: port,
    APP_ENV: 'local',
    APP_DEBUG: 'true',
    APP_URL: baseURL,
    APP_LOCALE: 'en',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: path.resolve('database/e2e.sqlite'),
    DB_URL: '',
    CACHE_STORE: 'database',
    SESSION_DRIVER: 'database',
    SESSION_SECURE_COOKIE: 'false',
    HSTS_ENABLED: 'false',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'array',
    BROADCAST_CONNECTION: 'null',
    LOG_CHANNEL: 'stderr',
    PULSE_ENABLED: 'false',
    TELESCOPE_ENABLED: 'false',
    NIGHTWATCH_ENABLED: 'false',
    SENTRY_LARAVEL_DSN: '',
    GOOGLE_CLIENT_ID: '',
    GOOGLE_CLIENT_SECRET: '',
    GOOGLE_LOGIN_ONLY: 'false',
    SHOPIFY_STORE: '',
    SHOPIFY_ACCESS_TOKEN: '',
    SS_API_KEY: '',
    SS_API_SECRET: '',
    SLACK_NOTIFICATION_WEBHOOK_URL: '',
    DISCORD_NOTIFICATION_WEBHOOK_URL: '',
    HEALTH_NOTIFICATIONS_ENABLED: 'false',
    BACKUP_NOTIFICATIONS_ENABLED: 'false',
    INSTALLATION_TOKEN: '',
    HTTPS_PROXY: 'http://127.0.0.1:9',
    HTTP_PROXY: 'http://127.0.0.1:9',
    NO_PROXY: '127.0.0.1,localhost',
};
