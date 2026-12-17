<?php

declare(strict_types=1);

return [
    'kinds' => ['graphic' => 'graphics', 'carousel' => 'carousels', 'reel' => 'reels', 'story' => 'stories', 'video' => 'videos', 'ad_campaign' => 'ad campaigns', 'report' => 'reports'],
    'contract_limit' => 'This contract allows :limit :kind in :month; :scheduled are already scheduled.',
    'contract_limit_period' => 'This contract allows :limit :kind in the period starting :from; :scheduled are already scheduled.',
    'outside_contract' => 'No active contract covers :date.',
    'no_deliverable' => 'The contract that covers :date has no deliverable of this kind (:kind).',
    'dependency_after' => '":title" cannot be on :date: it needs ":other_title", which is on :other_date. Move it to :other_date or later.',
    'dependency_before' => '":title" cannot be on :date: ":other_title" depends on it and is on :other_date. Move it to :other_date or earlier.',
    'not_movable' => '":title" is :status and can no longer be moved.',
    'no_plan_contract' => 'No active contract covers this client.',
];
