<?php

declare(strict_types=1);

return [
    'occasion_date' => [
        'confirmed' => 'Confirmed',
        'tentative' => 'Tentative: the date is announced the evening before. Do not plan as final.',
        'unknown' => 'No date known for this year',
        'basis' => ['rule' => 'From the verified rule', 'hijri_estimate' => 'Estimated from the Hijri calendar (may differ by a day)', 'announcement' => 'Officially announced'],
    ],
    'occasion_errors' => [
        'occasion_exists' => 'This occasion is already in the registry.',
        'already_announced' => 'An announcement for this year is already recorded.',
    ],
    'coverage' => [
        'ok' => 'Available',
        'not_available' => 'Not available',
        'occasion_registry' => 'Occasion registry',
        'news_rss' => 'Kurdistan24 RSS',
        'human_capture' => 'Human research capture',
        'model_scan' => 'Researcher scan',
        'keyword_planner' => 'Google Keyword Planner',
        'web_search' => 'Allowlisted web search',
        'reason_keyword_planner' => 'No Google Ads access is connected.',
        'reason_web_search' => 'No search provider adapter is built.',
        'reason_news_rss' => 'The feed could not be read.',
        'reason_model_scan' => 'No weekly radar run has been ingested for this week.',
        'reason_human_capture' => "No research task has been captured for this client's sector this week.",
        'reason_empty_registry' => 'The registry has no verified entry.',
    ],
    'lessons' => [
        'metrics_not_available' => 'Metric-based lessons are not available until metrics exist.',
        'rejection_title' => 'Owner often rejects work as ":reason"',
        'rejection_body' => ':count of :total decided approvals for this client were rejected or sent back with the reason ":reason". Check this before submitting similar work.',
        'already_decided' => 'This candidate was already decided.',
    ],
    'reasons' => [
        'off_brief' => 'off brief', 'wrong_angle' => 'wrong angle', 'factually_wrong' => 'factually wrong', 'weak_evidence' => 'weak evidence',
        'off_brand' => 'off brand', 'wrong_timing' => 'wrong timing', 'cultural_fit' => 'cultural fit', 'not_needed' => 'not needed', 'other' => 'other',
    ],
    'evals' => [
        'not_available_agent' => 'Running a prompt version against the model is not available until the agent service has an eval entry point.',
        'not_available_judge' => 'The Reviewer judgment is not available until it is wired to a run.',
        'fake_executor' => 'This run replayed archived outputs through the scorer. It measures the harness, not a prompt.',
    ],
    'costs' => [
        'not_configured' => 'No usage report credentials are configured for this provider. Nothing was reconciled.',
    ],
];
