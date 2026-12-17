<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

/** A connectable account type. `appKey()` names the developer app that owns its review state. */
enum Platform: string
{
    case Instagram = 'instagram';
    case FacebookPage = 'facebook_page';
    case TikTok = 'tiktok';
    case YouTube = 'youtube';
    case GoogleAds = 'google_ads';
    case MetaAds = 'meta_ads';

    public function appKey(): string
    {
        return match ($this) {
            self::Instagram, self::FacebookPage, self::MetaAds => 'meta',
            self::TikTok => 'tiktok',
            self::YouTube => 'youtube',
            self::GoogleAds => 'google_ads',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Instagram => 'Instagram',
            self::FacebookPage => 'Facebook Pages',
            self::TikTok => 'TikTok',
            self::YouTube => 'YouTube',
            self::GoogleAds => 'Google Ads',
            self::MetaAds => 'Meta Marketing API',
        };
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return match ($this) {
            self::Instagram => ['instagram_basic', 'instagram_content_publish', 'instagram_manage_insights', 'pages_show_list', 'pages_read_engagement'],
            self::FacebookPage => ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement', 'read_insights'],
            self::TikTok => ['user.info.basic', 'video.publish', 'video.upload'],
            self::YouTube => ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'],
            self::GoogleAds => ['https://www.googleapis.com/auth/adwords'],
            self::MetaAds => ['ads_read', 'business_management'],
        };
    }

    /** @return array{name: string, limit: int, unit: string, note: string}|null */
    public function quota(): ?array
    {
        return match ($this) {
            self::Instagram => ['name' => 'content_publishing_limit', 'limit' => 100, 'unit' => 'posts per 24 hours', 'note' => 'Read live from GET /{ig-user-id}/content_publishing_limit once connected.'],
            self::TikTok => ['name' => 'unaudited_direct_post', 'limit' => 5, 'unit' => 'users per day', 'note' => 'Posts are private-only until the Content Posting audit passes.'],
            self::YouTube => ['name' => 'youtube_data_api', 'limit' => 10000, 'unit' => 'units per day', 'note' => 'A video upload costs 1600 units, so about 6 uploads per day.'],
            default => null,
        };
    }

    public function isAds(): bool
    {
        return $this === self::GoogleAds || $this === self::MetaAds;
    }
}
