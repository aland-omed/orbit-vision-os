<?php

declare(strict_types=1);
use App\Modules\Costs\Application\ReconcileUsage;
use App\Modules\Evals\Application\MonthlyEvals;
use App\Modules\Lessons\Application\IngestLessonRuns;
use App\Modules\Occasions\Application\OpenVerificationTasks;
use App\Modules\Radar\Application\IngestRadar;
use App\Modules\Radar\Application\StartWeeklyRadar;
use App\Modules\Workflows\Infrastructure\ProofScheduleTick;

return [
    // The agency that runs this installation. Role and Director prompts say
    // "You are the <role> of {name}, a digital marketing agency in {location}."
    'agency' => [
        'name' => env('ORBIT_AGENCY_NAME', 'Orbit Studio'),
        'location' => env('ORBIT_AGENCY_LOCATION', 'Kurdistan Region of Iraq'),
    ],
    'execution_mode' => env('ORBIT_EXECUTION_MODE', 'subscription_only'),
    'native_subscriptions_enabled' => (bool) env('ORBIT_NATIVE_SUBSCRIPTIONS_ENABLED', false),
    'service_token' => env('ORBIT_SERVICE_TOKEN'),
    'capability_jwt_secret' => env('ORBIT_CAPABILITY_JWT_SECRET'),
    'capability_ttl_seconds' => (int) env('ORBIT_CAPABILITY_TTL_SECONDS', 3600),
    'agent_service_url' => env('ORBIT_AGENT_SERVICE_URL', 'http://127.0.0.1:4100'),
    // Laravel → agent service calls (docs/API-CONTRACTS.md section C). Short: the dispatcher waits on them.
    'agent_service_timeout_seconds' => (int) env('ORBIT_AGENT_SERVICE_TIMEOUT_SECONDS', 10),
    // Global cap on running step sessions (docs/WORKFLOWS.md, parallelism rules).
    // Budget of one consulted child step (p2.engine_full); its turns are fixed at 3.
    'consult_budget_usd' => env('ORBIT_CONSULT_BUDGET_USD', '0.50'),
    'max_concurrent_steps' => (int) env('ORBIT_MAX_CONCURRENT_STEPS', 3),
    'render_service_url' => env('ORBIT_RENDER_SERVICE_URL', 'http://127.0.0.1:4200'),
    'seed_owner_password' => env('ORBIT_SEED_OWNER_PASSWORD'),
    // Local-only test endpoints (docs/API-CONTRACTS.md A.1); also need APP_ENV local or testing.
    'testing_endpoints' => (bool) env('ORBIT_TESTING_ENDPOINTS', false),

    // Runtime roles from docs/AGENTS.md. Persisted role definitions replace this in p1.roles_v0.
    'roles' => require __DIR__.'/../database/roles/roles.php',

    // The agency's own timezone: "today" in the top bar and other agency-level day boundaries.
    'agency_timezone' => env('ORBIT_AGENCY_TIMEZONE', 'Asia/Baghdad'),

    // Budgets (docs/PRINCIPLES.md rule 7). Run budgets come from the workflow definition; this is the
    // default per-client monthly AI ceiling when `clients.monthly_ai_budget_usd` is null.
    'budgets' => [
        'client_monthly_usd' => env('ORBIT_CLIENT_MONTHLY_BUDGET_USD', '100.00'),
        'agency_monthly_usd' => env('ORBIT_AGENCY_MONTHLY_BUDGET_USD', '100.00'),
        // p3.image_tool: image spend across every step of one run, on top of each step's own image budget.
        'run_image_usd' => env('ORBIT_RUN_IMAGE_BUDGET_USD', '3.00'),
    ],

    // p3.designer: an image authorization reserves its estimate for this long (until it is recorded or released).
    'images' => [
        'reservation_ttl_seconds' => (int) env('ORBIT_IMAGE_RESERVATION_TTL_SECONDS', 900),
    ],

    // p3.designer: the https origin under which the render service reaches this app to fetch the logo and product images
    // a composition binds (signed, short-lived URLs). Empty means designs with bound assets are refused, never sent over http.
    'render' => [
        'asset_origin' => env('ORBIT_RENDER_ASSET_ORIGIN'),
    ],

    // p3.designer: export sets per platform spec. Sizes are those the starter templates compose (docs/API-CONTRACTS.md,
    // "Phase 3 templates"); the format is the render service's PNG output at the template's scale (2160 px wide for 1080).
    // The platforms' own pixel specs are not in the project documents: check them before publishing (docs/LIMITATIONS.md).
    'exports' => [
        'platform_specs' => [
            'instagram_feed' => ['label' => 'Instagram feed', 'sizes' => ['1080x1080', '1080x1350'], 'format' => 'png'],
            'instagram_story' => ['label' => 'Instagram story and reel', 'sizes' => ['1080x1920'], 'format' => 'png'],
            'facebook_feed' => ['label' => 'Facebook feed', 'sizes' => ['1080x1080', '1080x1350'], 'format' => 'png'],
        ],
    ],

    // p3.qa: thresholds of the deterministic graphic checks (docs/API-CONTRACTS.md "Phase 3 QA", docs/DECISIONS.md).
    // Colour distance is CIEDE2000; 3.0 is a little above the just-noticeable difference of about 2.3. The logo is
    // matched by Pearson correlation and mean absolute luminance difference on a 48x48 comparison of its box.
    // Safe zones are the starter story template's declared margins (Instagram's story UI overlap); they are not an
    // official platform document (docs/LIMITATIONS.md).
    'qa' => [
        'color_delta_e' => 3.0,
        'min_coverage' => ['background' => 0.05, 'primary' => 0.0002, 'text' => 0.0002],
        'logo_min_correlation' => 0.90,
        'logo_max_mad' => 0.10,
        'center_tolerance' => 0.10,
        'fact_text_min_chars' => 4,
        'safe_zones' => ['9:16' => ['top_px_at_1920' => 250, 'bottom_px_at_1920' => 345]],
    ],

    // p2.knowledge. Local extractors are found on PATH unless a binary is configured. Embeddings run only
    // with OPENAI_API_KEY and the explicit OpenAI billing opt-in; otherwise the provider is not_configured.
    'knowledge' => [
        'pdftotext' => env('ORBIT_PDFTOTEXT_BIN'),
        'tesseract' => env('ORBIT_TESSERACT_BIN'),
        'tool_dirs' => null,
        'openai_api_key' => env('OPENAI_API_KEY'),
        'embedding_model' => env('ORBIT_EMBEDDING_MODEL', 'text-embedding-3-small'),
    ],

    // p2.creative_roles. The originality check compares a concept with the client's approved concepts of the last
    // `window_days` days; a cosine similarity at or above `flag_at` is flagged for the Creative Director and the owner.
    'originality' => [
        'window_days' => 180,
        'flag_at' => '0.850',
    ],

    // p3.codex_studio: the templates repository (its own git repo, edited only on task branches until a human
    // merges), the separate Codex worker, and optional per-million-token rates for the cost estimate. With no
    // rate configured a task's usage is stored but no ledger row is written (accounting stays "unknown").
    'templates' => [
        'repo_path' => env('ORBIT_TEMPLATES_REPO_PATH', base_path('services/templates-repo')),
        'task_inputs_dir' => 'orbit/template-tasks',
    ],
    'codex' => [
        'worker_url' => env('ORBIT_CODEX_WORKER_URL', 'http://127.0.0.1:4101'),
        'timeout_seconds' => (int) env('ORBIT_CODEX_TIMEOUT_SECONDS', 1500),
        'task_estimate_usd' => env('ORBIT_CODEX_TASK_ESTIMATE_USD', '3.00'),
        'rates_usd_per_mtok' => [
            'input' => env('ORBIT_CODEX_RATE_INPUT'),
            'cached_input' => env('ORBIT_CODEX_RATE_CACHED_INPUT'),
            'output' => env('ORBIT_CODEX_RATE_OUTPUT'),
        ],
    ],

    'billing' => [
        'providers' => [
            'anthropic' => (bool) env('ORBIT_BILLABLE_ANTHROPIC_ENABLED', false),
            'openai' => (bool) env('ORBIT_BILLABLE_OPENAI_ENABLED', false),
        ],
    ],

    // Scheduled jobs (ScheduledJob), run once per occurrence and caught up after downtime.
    // Real schedules (weekly radar W10, metrics) are added by their steps.
    'schedules' => [
        [
            'key' => 'proof.minutely',
            'cron' => '* * * * *',
            'job' => ProofScheduleTick::class,
            'enabled' => (bool) env('ORBIT_PROOF_SCHEDULE', false),
        ],
        // Phase 7. Jobs that start model runs or call provider APIs are disabled by default.
        ['key' => 'occasions.verification', 'cron' => '0 6 1 * *', 'job' => OpenVerificationTasks::class, 'enabled' => true],
        ['key' => 'radar.weekly', 'cron' => '0 6 * * 1', 'job' => StartWeeklyRadar::class, 'enabled' => (bool) env('ORBIT_RADAR_SCHEDULE', false)],
        ['key' => 'radar.ingest', 'cron' => '*/15 * * * *', 'job' => IngestRadar::class, 'enabled' => true],
        ['key' => 'lessons.ingest', 'cron' => '*/15 * * * *', 'job' => IngestLessonRuns::class, 'enabled' => true],
        ['key' => 'evals.monthly', 'cron' => '0 5 1 * *', 'job' => MonthlyEvals::class, 'enabled' => (bool) env('ORBIT_EVALS_SCHEDULE', false)],
        ['key' => 'costs.reconcile', 'cron' => '0 7 * * 1', 'job' => ReconcileUsage::class, 'enabled' => (bool) env('ORBIT_RECONCILE_SCHEDULE', false)],
    ],

    // Phase 7 radar (W10). The news feed URL is not named anywhere in the repository, so none is assumed.
    'radar' => [
        'news_feed_url' => env('ORBIT_RADAR_NEWS_FEED_URL'),
        'sector_cap_usd' => '4.00',
    ],

    // Phase 7 cost optimization. Classification steps run on the cheap model (docs/AGENTS.md).
    'routing' => [
        'classification_model' => 'claude-haiku-5-5',
        'classification_steps' => ['weekly_radar' => ['classify']],
    ],
    'research_cache' => ['ttl_hours' => (int) env('ORBIT_RESEARCH_CACHE_TTL_HOURS', 24)],
    // Admin keys for the usage reports. Only their presence is read, never their value.
    'reconcile' => ['keys' => ['anthropic' => env('ANTHROPIC_ADMIN_API_KEY'), 'openai' => env('OPENAI_ADMIN_API_KEY')]],

    // The Director (docs/AGENTS.md, ADR 0013): per-turn limits, the definitions `run_create` may
    // start, and the per-user delta streams `orbit:director:{user_id}` (connection `streams`).
    'director' => [
        'model' => 'claude-opus-5-5',
        'effort' => 'high',
        'max_turns' => 12,
        'max_budget_usd' => '1.50',
        'deadline_seconds' => (int) env('ORBIT_DIRECTOR_DEADLINE_SECONDS', 600),
        'run_definitions' => ['occasion_brief', 'client_onboarding', 'monthly_plan', 'concepts', 'script_package', 'graphic', 'carousel'],
        'stream_prefix' => 'orbit:director:',
        'consumer_group' => 'laravel',
    ],

    // Redis Stream written by the agent service (connection `streams`, no key prefix).
    'events_stream' => env('ORBIT_EVENTS_STREAM', 'orbit:events'),
    'events_consumer_group' => 'laravel',
];
