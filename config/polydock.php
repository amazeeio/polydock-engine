<?php

declare(strict_types=1);
use App\PolydockServiceProviders\PolydockServiceProviderAmazeeAiBackend;
use App\PolydockServiceProviders\PolydockServiceProviderFTLagoon;

$serviceProviderSingletons = [
    'PolydockServiceProviderFTLagoon' => [
        'class' => PolydockServiceProviderFTLagoon::class,
        'debug' => true,
        'token_cache_dir' => env('FTLAGOON_TOKEN_CACHE_DIR', storage_path('ftlagoon/.tokencache/')),
        'ssh_private_key_file' => env('FTLAGOON_PRIVATE_KEY_FILE', 'tests/fixtures/lagoon-private-key'),
        'ssh_user' => env('FTLAGOON_SSH_USER', 'lagoon'),
        'ssh_server' => env('FTLAGOON_SSH_SERVER', 'ssh.lagoon.amazeeio.cloud'),
        'ssh_port' => env('FTLAGOON_SSH_PORT', '32222'),
        'endpoint' => env('FTLAGOON_ENDPOINT', 'https://api.lagoon.amazeeio.cloud/graphql'),
        'connect_timeout' => (float) env('FTLAGOON_CONNECT_TIMEOUT', 5.0),
        'timeout' => (float) env('FTLAGOON_TIMEOUT', 60.0),
    ],
];

if (env('PolydockServiceProviderAmazeeAiBackend', '') == 'true') {
    $serviceProviderSingletons['PolydockServiceProviderAmazeeAiBackend'] = [
        'class' => PolydockServiceProviderAmazeeAiBackend::class,
        'debug' => (bool) env('AMAZEE_AI_BACKEND_DEBUG', config('app.debug')),
        'base_url' => env('AMAZEE_AI_BACKEND_BASE_URL', 'https://backend.main.amazeeai.us2.amazee.io'),
        'token_file' => env('AMAZEE_AI_BACKEND_TOKEN_FILE', storage_path('amazee-ai-backend/token')),
    ];
}

$filterServiceProviders = explode(',', (string) env('POLYDOCK_DISABLED_SERVICE_PROVIDERS', ''));

foreach ($filterServiceProviders as $filterServiceProvider) {
    $filterServiceProvider = trim($filterServiceProvider);
    if ($filterServiceProvider !== '' && $filterServiceProvider !== '0' && isset($serviceProviderSingletons[$filterServiceProvider])) {
        unset($serviceProviderSingletons[$filterServiceProvider]);
    }
}

return [
    'health_token' => env('POLYDOCK_HEALTH_TOKEN'),
    'trusted_ips' => array_filter(array_map(trim(...), explode(',', (string) env('POLYDOCK_TRUSTED_IPS', '')))),
    'lagoon_environment_type' => env('LAGOON_ENVIRONMENT_TYPE', 'development'),
    'default_user_group_id_for_unallocated_instances' => env('POLYDOCK_DEFAULT_USER_GROUP_ID_FOR_UNALLOCATED_INSTANCES', 1),
    'max_per_run_dispatch_midtrial_emails' => env('POLYDOCK_MAX_PER_RUN_DISPATCH_MIDTRIAL_EMAILS', 25),
    'max_per_run_dispatch_one_day_left_emails' => env('POLYDOCK_MAX_PER_RUN_DISPATCH_ONE_DAY_LEFT_EMAILS', 25),
    'max_per_run_dispatch_trial_complete_emails' => env('POLYDOCK_MAX_PER_RUN_DISPATCH_TRIAL_COMPLETE_EMAILS', 25),
    'max_per_run_dispatch_trial_complete_stage_removal' => env('POLYDOCK_MAX_PER_RUN_DISPATCH_TRIAL_COMPLETE_STAGE_REMOVAL', 5),
    'cleanup' => [
        // Operational instance logs (health pings, stage chatter) are pruned
        // after this many days; the durable who-did-what audit trail lives in
        // activity_log with its own retention (activitylog:clean).
        'instance_log_retention_days' => (int) env('POLYDOCK_INSTANCE_LOG_RETENTION_DAYS', 7),
        'project_grace_period_days' => (int) env('POLYDOCK_PROJECT_GRACE_DAYS', 14),
        'purge_poll_interval_minutes' => (int) env('POLYDOCK_PURGE_POLL_INTERVAL', 10),
        'purge_max_poll_attempts' => (int) env('POLYDOCK_PURGE_MAX_POLLS', 144),
        'purge_max_per_run' => (int) env('POLYDOCK_PURGE_MAX_PER_RUN', 25),
        // Failed instances (create/deploy/claim/remove failures) are swept
        // into the remove/purge pipeline after this many days.
        'failed_instance_retention_days' => (int) env('POLYDOCK_FAILED_RETENTION_DAYS', 7),
        'failed_sweep_max_per_run' => (int) env('POLYDOCK_FAILED_SWEEP_MAX_PER_RUN', 25),
    ],
    'deploy' => [
        // Max instances a single scheduled-redeploy tick will trigger. Combined
        // with the schedule frequency (hourly) this bounds the rate of new
        // Lagoon builds — 50 every 10 minutes overloaded the Lagoon core.
        'max_per_run' => (int) env('POLYDOCK_DEPLOY_MAX_PER_RUN', 10),
        // Max pre-warm instances refreshed (removed + recreated) or created
        // per store app per maintenance pass — refresh batches are also gated
        // to one batch per hour globally. Same Lagoon-pressure rationale.
        'prewarm_batch' => (int) env('POLYDOCK_PREWARM_BATCH', 10),
        // How often a run is re-polled for Lagoon deployment status.
        'poll_interval_minutes' => (int) env('POLYDOCK_DEPLOY_POLL_INTERVAL', 5),
        // Give up (mark the run failed) after this many polls without terminal state.
        'max_poll_attempts' => (int) env('POLYDOCK_DEPLOY_MAX_POLLS', 144),
        // Spread scheduled redeploys across this many minutes to avoid a herd.
        'schedule_jitter_minutes' => (int) env('POLYDOCK_DEPLOY_JITTER_MINUTES', 180),
    ],
    'registration' => [
        // POST /api/register has no captcha, so callers must send an API token.
        'require_token' => (bool) env('POLYDOCK_REGISTER_REQUIRE_TOKEN', true),
        // Defaults: System > Settings in the admin panel overrides the values below.
        // Most trials that signups may create in any 24 hours / 7 days, across
        // all forms and integrations. Extra signups are held. 0 = unlimited.
        'daily_cap' => (int) env('POLYDOCK_REGISTRATION_DAILY_CAP', 10),
        'weekly_cap' => (int) env('POLYDOCK_REGISTRATION_WEEKLY_CAP', 25),
        // Hold signups resembling one admitted in this many days. 0 = off.
        'lookalike_days' => (int) env('POLYDOCK_REGISTRATION_LOOKALIKE_DAYS', 30),
        // Most instances one API token may create through POST /api/instance in
        // 24 hours, so a leaked token can't flood the clusters. 0 = unlimited.
        'api_instance_daily_cap' => (int) env('POLYDOCK_REGISTRATION_API_INSTANCE_DAILY_CAP', 50),
    ],
    'redirect_landing_page_to' => env('POLYDOCK_REDIRECT_LANDING_PAGE_TO', 'https://freedomtech.hosting/'),
    'register_only_captures' => env('POLYDOCK_REGISTER_ONLY_CAPTURES', false),
    'register_simulate_round_robin' => env('POLYDOCK_REGISTER_SIMULATE_ROUND_ROBIN', false),
    'register_simulate_error' => env('POLYDOCK_REGISTER_SIMULATE_ERROR', false),
    'service_providers_singletons' => $serviceProviderSingletons,
    'lagoon_cores' => [
        'http://lagoon-api.172.22.0.240.nip.io/graphql' => [
            'lagoon_deploy_regions' => [
                '2001' => [
                    'id' => '1',
                    'code' => 'local',
                    'provider' => 'local',
                    'name' => 'Local Lagoon',
                    'pattern' => 'local.lagoon',
                    'country' => 'Local',
                    'country_code' => 'LO',
                ],
            ],
        ],
        'https://api.main.lagoon-core.test6.amazee.io/graphql' => [
            'lagoon_deploy_regions' => [
                '1' => [
                    'id' => '1',
                    'code' => 'test6',
                    'provider' => 'AWS',
                    'name' => 'Test Cluster (test6)',
                    'pattern' => 'lagoon-core.test6.amazee.io',
                    'country' => 'Switzerland',
                    'country_code' => 'CH',
                ],
            ],
        ],
        'https://api.lagoon.amazeeio.cloud/graphql' => [
            'lagoon_deploy_regions' => [
                '132' => [
                    'id' => '132',
                    'code' => 'AU2',
                    'provider' => 'AWS',
                    'name' => 'Australia',
                    'pattern' => 'au2.amazee.io',
                    'country' => 'Australia',
                    'country_code' => 'AU',
                ],
                '131' => [
                    'id' => '131',
                    'code' => 'CH4',
                    'provider' => 'GCP',
                    'name' => 'Switzerland',
                    'pattern' => 'ch4.amazee.io',
                    'country' => 'Switzerland',
                    'country_code' => 'CH',
                ],
                '115' => [
                    'id' => '115',
                    'code' => 'DE3',
                    'provider' => 'AWS',
                    'name' => 'Germany',
                    'pattern' => 'de3.amazee.io',
                    'country' => 'Germany',
                    'country_code' => 'DE',
                ],
                '135' => [
                    'id' => '135',
                    'code' => 'FI2',
                    'provider' => 'GCP',
                    'name' => 'Finland',
                    'pattern' => 'fi2.amazee.io',
                    'country' => 'Finland',
                    'country_code' => 'FI',
                ],
                '122' => [
                    'id' => '122',
                    'code' => 'UK3',
                    'provider' => 'AWS',
                    'name' => 'United Kingdom',
                    'pattern' => 'uk3.amazee.io',
                    'country' => 'United Kingdom',
                    'country_code' => 'UK',
                ],
                '126' => [
                    'id' => '126',
                    'code' => 'US2',
                    'provider' => 'AWS',
                    'name' => 'United States',
                    'pattern' => 'us2.amazee.io',
                    'country' => 'United States',
                    'country_code' => 'US',
                ],
                '141' => [
                    'id' => '141',
                    'code' => 'US3',
                    'provider' => 'GCP',
                    'name' => 'United States',
                    'pattern' => 'us3.amazee.io',
                    'country' => 'United States',
                    'country_code' => 'US',
                ],
                '183' => [
                    'id' => '183',
                    'code' => 'IE1',
                    'provider' => 'AWS',
                    'name' => 'Ireland',
                    'pattern' => 'ie1.amazee.io',
                    'country' => 'Ireland',
                    'country_code' => 'IE',
                ],
            ],
        ],
    ],
];
