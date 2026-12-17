<?php

declare(strict_types=1);

namespace App\Modules\Occasions\Domain;

/**
 * The date of an occasion in one year, with how far it can be trusted.
 *
 * `confirmed` means a person-verified rule that needs no announcement, or a recorded announcement.
 * `tentative` is an estimate (announcement-dependent or Hijri) and carries a plus or minus one day
 * window. `unknown` means no date is known for that year.
 */
final readonly class OccasionDate
{
    public const CONFIRMED = 'confirmed';

    public const TENTATIVE = 'tentative';

    public const UNKNOWN = 'unknown';

    /**
     * @param  array{0: string, 1: string}|null  $window
     * @param  array{date: string, source_url: string, announced_on: string, recorded_by: string}|null  $announcement
     */
    public function __construct(
        public string $status,
        public ?string $gregorian,
        public ?array $window,
        public string $basis,
        public ?array $announcement = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['status' => $this->status, 'gregorian' => $this->gregorian, 'window' => $this->window, 'basis' => $this->basis, 'announcement' => $this->announcement];
    }
}
