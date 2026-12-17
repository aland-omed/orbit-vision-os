<?php

declare(strict_types=1);

namespace App\Modules\Director\Application;

/**
 * The `director.delta` broadcast shapes (docs/PROTOCOLS.md section 10). Sizes are measured as the
 * Pusher publish body Reverb receives (event JSON inside request JSON, as RelayEventBroadcasts
 * measures), because Sorani and Arabic text escapes to about six bytes per character: a long text
 * chunk is split into parts with the same `seq` (security review L9), and a card too large to send
 * is a stub (`card: null`, `card_omitted: true`, `card_id`) the client reads from
 * `GET /api/v1/director/turns`.
 */
final class DirectorDeltas
{
    /** Same bound as the office relay: Reverb accepts about 10 KB per publish including headers. */
    public const MAX_PUBLISH_BODY_BYTES = 6000;

    /** The channel name length is fixed (a UUID), so a stand-in id measures it exactly. */
    private const CHANNEL = 'private-director.00000000-0000-0000-0000-000000000000';

    /**
     * One text chunk as one or more deltas, each within the publish limit.
     *
     * @return list<array<string, mixed>>
     */
    public static function text(string $turnId, int $seq, string $text): array
    {
        $parts = [];
        $rest = $text;
        while ($rest !== '') {
            $take = mb_strlen($rest);
            while ($take > 1 && self::publishBodyBytes(self::textPart($turnId, $seq, mb_substr($rest, 0, $take), count($parts))) > self::MAX_PUBLISH_BODY_BYTES) {
                $take = intdiv($take, 2);
            }
            $parts[] = self::textPart($turnId, $seq, mb_substr($rest, 0, $take), count($parts));
            $rest = mb_substr($rest, $take);
        }

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public static function card(string $turnId, ?int $seq, array $card): array
    {
        $delta = ['turn_id' => $turnId, 'seq' => $seq, 'type' => 'card', 'card' => $card];
        if (self::publishBodyBytes($delta) > self::MAX_PUBLISH_BODY_BYTES) {
            return ['turn_id' => $turnId, 'seq' => $seq, 'type' => 'card', 'card' => null, 'card_omitted' => true, 'card_id' => $card['card_id'] ?? null];
        }

        return $delta;
    }

    /**
     * @param  array{code: string, message: string}|null  $error
     * @return array<string, mixed>
     */
    public static function status(string $turnId, string $status, ?array $error = null): array
    {
        return ['turn_id' => $turnId, 'seq' => null, 'type' => 'status', 'status' => $status, 'error' => $error];
    }

    /** @param array<string, mixed> $delta */
    public static function publishBodyBytes(array $delta): int
    {
        return strlen((string) json_encode(['name' => 'director.delta', 'data' => json_encode($delta), 'channels' => [self::CHANNEL]]));
    }

    /** @return array<string, mixed> */
    private static function textPart(string $turnId, int $seq, string $text, int $part): array
    {
        return ['turn_id' => $turnId, 'seq' => $seq, 'type' => 'text', 'part' => $part, 'text' => $text];
    }
}
