<?php

declare(strict_types=1);

namespace App\Modules\Calendar\Domain;

use Carbon\CarbonImmutable;
use RuntimeException;

/** A scheduling rule said no. Carries a reason code and parameters; the message is rendered per locale. */
final class SchedulingRefused extends RuntimeException
{
    public const REASONS = ['dependency_order', 'contract_limit', 'outside_contract', 'no_deliverable', 'not_movable'];

    /** @param array<string, string|int> $params */
    private function __construct(public readonly string $reason, public readonly array $params, string $english)
    {
        parent::__construct($english);
    }

    /** @param array<string, string|int> $params */
    public static function because(string $reason, array $params): self
    {
        $self = new self($reason, $params, '');
        $english = $self->render('en');

        return new self($reason, $params, $english);
    }

    /** The message in a locale (`en`, `ckb`, `ar`); the English text when the locale has no string. */
    public function render(string $locale): string
    {
        $locale = in_array($locale, ['en', 'ckb', 'ar'], true) ? $locale : 'en';
        $values = array_map(strval(...), $this->params);
        $kind = $values['kind'] ?? '';
        if ($kind !== '') {
            $label = __("calendar.kinds.{$kind}", [], $locale);
            $values['kind'] = $label === "calendar.kinds.{$kind}" ? $kind : $label;
        }
        $reason = $this->reason;
        if (isset($values['period_start'])) {
            $start = self::day($values['period_start'], $locale);
            $values['month'] = $start->translatedFormat('F');
            $values['from'] = $start->translatedFormat('j F Y');
            if ($reason === 'contract_limit' && $start->day !== 1) {
                $reason = 'contract_limit_period';
            }
        }
        foreach (['date', 'other_date'] as $k) {
            if (isset($values[$k])) {
                $values[$k] = self::day($values[$k], $locale)->translatedFormat('j F Y');
            }
        }
        if ($reason === 'dependency_order') {
            $reason = ($values['direction'] ?? 'after') === 'before' ? 'dependency_before' : 'dependency_after';
        }

        return __("calendar.{$reason}", $values, $locale);
    }

    private static function day(string $iso, string $locale): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $iso, 'UTC') ?? throw new \InvalidArgumentException('Dates use the Y-m-d format.');

        return $day->settings(['locale' => $locale]);
    }
}
