<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Measures one video with `ffprobe` and grabs one thumbnail with `ffmpeg`. Returns only what the tools
 * reported. A missing binary is `ingest_unavailable`; a file ffprobe cannot read is `ingest_failed` with its message.
 */
final class FootageIngest
{
    /** Longest footage ingested, and the largest frame; uploads beyond either are refused, not measured (review M8). */
    public const MAX_DURATION_SECONDS = 4 * 3600;

    public const MAX_DIMENSION = 8192;

    /**
     * What the file must begin with to be handed to ffmpeg at all. A text file named `x.mp4` (an HLS or concat playlist)
     * would otherwise make ffmpeg open the URLs and local files it names.
     */
    public static function looksLikeVideoContainer(string $head): bool
    {
        if (strlen($head) < 12) {
            return false;
        }

        return substr($head, 4, 4) === 'ftyp'                                  // MP4, MOV, M4V, 3GP
            || str_starts_with($head, "\x1A\x45\xDF\xA3")                      // Matroska, WebM (EBML)
            || (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'AVI ')  // AVI
            || substr($head, 4, 4) === 'moov' || substr($head, 4, 4) === 'wide' || substr($head, 4, 4) === 'mdat';  // QuickTime without ftyp
    }

    /**
     * @return array{status: string, duration_ms: int|null, metadata: array<string, mixed>, thumbnail: string|null, error: string|null}
     */
    public function handle(string $path, string $thumbnailPath): array
    {
        $probe = self::binary((string) config('orbit.production.ffprobe', 'ffprobe'));
        if ($probe === null) {
            return self::result('ingest_unavailable', error: 'ffprobe is not installed on this machine.');
        }
        $handle = @fopen($path, 'rb');
        $head = $handle === false ? '' : (string) fread($handle, 64);
        if ($handle !== false) {
            fclose($handle);
        }
        if (! self::looksLikeVideoContainer($head)) {
            return self::result('ingest_failed', error: 'The file is not a video container (MP4, MOV, Matroska/WebM or AVI); playlists and other text files are refused.');
        }
        try {
            $run = new Process([$probe, '-protocol_whitelist', 'file,crypto', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path]);
            $run->setTimeout(60);
            $run->run();
        } catch (ProcessTimedOutException) {
            return self::result('ingest_failed', error: 'ffprobe timed out after 60 seconds.');
        } catch (Throwable $e) {
            return self::result('ingest_unavailable', error: 'ffprobe could not be started ('.$e::class.').');
        }
        if ($run->getExitCode() === 127 || str_contains($run->getErrorOutput(), 'command not found')) {
            return self::result('ingest_unavailable', error: 'ffprobe is not installed on this machine.');
        }
        $json = json_decode($run->getOutput(), true);
        if (! $run->isSuccessful() || ! is_array($json) || ! is_array($json['format'] ?? null)) {
            return self::result('ingest_failed', error: mb_substr(trim($run->getErrorOutput()) ?: 'ffprobe returned no format.', 0, 500));
        }
        $video = null;
        $audio = null;
        foreach ((array) ($json['streams'] ?? []) as $stream) {
            if (! is_array($stream)) {
                continue;
            }
            if (($stream['codec_type'] ?? null) === 'video' && $video === null) {
                $video = ['codec' => $stream['codec_name'] ?? null, 'width' => $stream['width'] ?? null, 'height' => $stream['height'] ?? null, 'frame_rate' => $stream['r_frame_rate'] ?? null, 'pixel_format' => $stream['pix_fmt'] ?? null];
            } elseif (($stream['codec_type'] ?? null) === 'audio' && $audio === null) {
                $audio = ['codec' => $stream['codec_name'] ?? null, 'channels' => $stream['channels'] ?? null, 'sample_rate' => $stream['sample_rate'] ?? null];
            }
        }
        if ($video === null) {
            return self::result('ingest_failed', error: 'The file has no video stream.');
        }
        $format = $json['format'];
        $seconds = isset($format['duration']) && is_numeric($format['duration']) ? (float) $format['duration'] : 0.0;
        if ($seconds > self::MAX_DURATION_SECONDS) {
            return self::result('ingest_failed', error: 'The video is longer than '.(self::MAX_DURATION_SECONDS / 3600).' hours; it is not measured.');
        }
        if ((int) ($video['width'] ?? 0) > self::MAX_DIMENSION || (int) ($video['height'] ?? 0) > self::MAX_DIMENSION) {
            return self::result('ingest_failed', error: 'The video frame is larger than '.self::MAX_DIMENSION.' pixels on a side; it is not measured.');
        }
        $duration = isset($format['duration']) && is_numeric($format['duration']) ? (int) round((float) $format['duration'] * 1000) : null;
        $metadata = ['format' => $format['format_name'] ?? null, 'bit_rate' => isset($format['bit_rate']) ? (int) $format['bit_rate'] : null, 'video' => $video, 'audio' => $audio, 'tool' => 'ffprobe'];

        return ['status' => 'ingested', 'duration_ms' => $duration, 'metadata' => $metadata, 'thumbnail' => $this->thumbnail($path, $thumbnailPath, $duration), 'error' => null];
    }

    private function thumbnail(string $path, string $target, ?int $durationMs): ?string
    {
        try {
            $at = $durationMs !== null && $durationMs > 2000 ? '1' : '0';
            $ffmpeg = self::binary((string) config('orbit.production.ffmpeg', 'ffmpeg'));
            if ($ffmpeg === null) {
                return null;
            }
            $run = new Process([$ffmpeg, '-protocol_whitelist', 'file,crypto', '-v', 'error', '-y', '-ss', $at, '-i', $path, '-frames:v', '1', '-vf', 'scale=480:-2', $target]);
            $run->setTimeout(60);
            $run->run();

            return $run->isSuccessful() && is_file($target) && filesize($target) > 0 ? $target : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** The executable for a configured name or path, searching PATH and the usual Homebrew directories; null when absent. */
    private static function binary(string $name): ?string
    {
        if (str_contains($name, '/')) {
            return is_file($name) && is_executable($name) ? $name : null;
        }

        return (new ExecutableFinder)->find($name, null, ['/opt/homebrew/bin', '/usr/local/bin']);
    }

    /** @return array{status: string, duration_ms: int|null, metadata: array<string, mixed>, thumbnail: string|null, error: string|null} */
    private static function result(string $status, ?string $error): array
    {
        return ['status' => $status, 'duration_ms' => null, 'metadata' => [], 'thumbnail' => null, 'error' => $error];
    }
}
