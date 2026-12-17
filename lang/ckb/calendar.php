<?php

declare(strict_types=1);

return [
    'kinds' => ['graphic' => 'گرافیک', 'carousel' => 'کاروسێل', 'reel' => 'ڕیل', 'story' => 'ستۆری', 'video' => 'ڤیدیۆ', 'ad_campaign' => 'کەمپەینی ڕیکلام', 'report' => 'ڕاپۆرت'],
    'contract_limit' => 'ئەم گرێبەستە ڕێگە دەدات بە :limit :kind لە :month؛ :scheduled پێشتر خشتە کراون.',
    'contract_limit_period' => 'ئەم گرێبەستە ڕێگە دەدات بە :limit :kind لە ماوەی دەستپێکراو لە :from؛ :scheduled پێشتر خشتە کراون.',
    'outside_contract' => 'هیچ گرێبەستێکی چالاک :date ناگرێتەوە.',
    'no_deliverable' => 'ئەو گرێبەستەی :date دەگرێتەوە هیچ بەرهەمێکی لەم جۆرەی نییە (:kind).',
    'dependency_after' => '«:title» ناتوانرێت لە :date بێت: پێویستی بە «:other_title» هەیە کە لە :other_date ە. بیبە بۆ :other_date یان دواتر.',
    'dependency_before' => '«:title» ناتوانرێت لە :date بێت: «:other_title» پشتی پێ دەبەستێت و لە :other_date ە. بیبە بۆ :other_date یان زووتر.',
    'not_movable' => '«:title» :status ە و چیتر ناگوازرێتەوە.',
    'no_plan_contract' => 'هیچ گرێبەستێکی چالاک ئەم کڕیارە ناگرێتەوە.',
];
