<?php

declare(strict_types=1);

/*
 * Runtime roles from docs/AGENTS.md ("Roles"): key, name shown, department, default model and
 * effort. Loaded into `roles` by LoadRolePrompts (php artisan orbit:roles:load, and the seeder).
 * Model IDs are exact strings. Template Studio is a Codex role: no Claude model or effort.
 */
return [
    ['key' => 'director', 'name' => 'Agency Director', 'department' => 'Management', 'kind' => 'claude', 'default_model' => 'claude-opus-5-5', 'default_effort' => 'high'],
    ['key' => 'account_lead', 'name' => 'Account Lead', 'department' => 'Management', 'kind' => 'claude', 'default_model' => 'claude-sonnet-5-5', 'default_effort' => 'medium'],
    ['key' => 'researcher', 'name' => 'Researcher', 'department' => 'Research & Strategy', 'kind' => 'claude', 'default_model' => 'claude-sonnet-5-5', 'default_effort' => 'medium'],
    ['key' => 'strategist', 'name' => 'Strategist', 'department' => 'Research & Strategy', 'kind' => 'claude', 'default_model' => 'claude-opus-5-5', 'default_effort' => 'high'],
    ['key' => 'creative_director', 'name' => 'Creative Director', 'department' => 'Creative', 'kind' => 'claude', 'default_model' => 'claude-opus-5-5', 'default_effort' => 'high'],
    ['key' => 'writer', 'name' => 'Writer', 'department' => 'Creative', 'kind' => 'claude', 'default_model' => 'claude-sonnet-5-5', 'default_effort' => 'medium'],
    ['key' => 'localizer', 'name' => 'Localizer', 'department' => 'Creative', 'kind' => 'claude', 'default_model' => 'claude-sonnet-5-5', 'default_effort' => 'medium'],
    ['key' => 'designer', 'name' => 'Graphic Designer', 'department' => 'Creative', 'kind' => 'claude', 'default_model' => 'claude-sonnet-5-5', 'default_effort' => 'medium'],
    ['key' => 'reviewer', 'name' => 'Quality Reviewer', 'department' => 'Creative', 'kind' => 'claude', 'default_model' => 'claude-opus-5-5', 'default_effort' => 'high'],
    ['key' => 'producer', 'name' => 'Producer', 'department' => 'Production', 'kind' => 'claude', 'default_model' => 'claude-haiku-5-5', 'default_effort' => 'low'],
    ['key' => 'ads_analyst', 'name' => 'Ads & Analytics', 'department' => 'Advertising & Analytics', 'kind' => 'claude', 'default_model' => 'claude-sonnet-5-5', 'default_effort' => 'medium'],
    ['key' => 'template_studio', 'name' => 'Template Studio', 'department' => 'Creative', 'kind' => 'codex', 'default_model' => null, 'default_effort' => null],
];
