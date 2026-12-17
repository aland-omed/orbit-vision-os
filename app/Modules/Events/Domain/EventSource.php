<?php

declare(strict_types=1);

namespace App\Modules\Events\Domain;

enum EventSource: string
{
    case Laravel = 'laravel';
    case AgentSdkHook = 'agent_sdk_hook';
    case AgentSdkStream = 'agent_sdk_stream';
    case CodexSdk = 'codex_sdk';
    case Render = 'render';
    case Human = 'human';

    public function isAgent(): bool
    {
        return in_array($this, [self::AgentSdkHook, self::AgentSdkStream, self::CodexSdk], true);
    }
}
