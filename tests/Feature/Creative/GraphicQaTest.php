<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/roles_v0.php';
require_once __DIR__.'/../../Support/designer.php';

use App\Modules\Approvals\Infrastructure\Approval;
use App\Modules\Artifacts\Infrastructure\Artifact;
use App\Modules\Clients\Infrastructure\Client;
use App\Modules\Creative\Application\Qa\CheckResult;
use App\Modules\Creative\Application\Qa\Checks;
use App\Modules\Creative\Application\Qa\ColorMath;
use App\Modules\Creative\Infrastructure\DesignSpec;
use App\Modules\Creative\Infrastructure\QaCheck;
use App\Modules\Creative\Infrastructure\QaReview;
use App\Modules\Creative\Infrastructure\TemplatesRepo;
use App\Modules\Creative\Infrastructure\TemplateTask;
use App\Modules\Creative\Jobs\RunTemplateTaskJob;
use App\Modules\Events\Infrastructure\Event;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Infrastructure\User;
use App\Modules\Knowledge\Infrastructure\ClientFact;
use App\Modules\Policy\Application\IssueCapabilityToken;
use App\Modules\Policy\Domain\CapabilityScope;
use App\Modules\Policy\Domain\ToolCatalog;
use App\Modules\Roles\Infrastructure\RolePromptVersion;
use App\Modules\Shared\Contracts\PreApprovalCheck;
use App\Modules\Shared\Domain\ClientId;
use App\Modules\Shared\Infrastructure\Database\DatabaseScope;
use App\Modules\Workflows\Application\StartWorkflowRun;
use App\Modules\Workflows\Infrastructure\RunStep;
use App\Modules\Workflows\Infrastructure\WorkflowRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * p3.qa. Each deterministic check is tested against a crafted defect fixture (wrong logo position, edited copy,
 * off-brand colour, safe-zone violation, wrong size, missing licence, expired fact) and a clean fixture that must pass.
 * The pure checks run on plain data; the gate, the tools, the stored rows and the QA page run through Laravel with the
 * render service faked at the HTTP boundary (its own pixel measurements are tested in services/render/src/qa.test.ts).
 * Set QA_EVIDENCE=1 to write the fixtures and their results to docs/evidence/phase-3/qa/.
 */

const QA_LOGO_SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const QA_EVIDENCE_FILE = __DIR__.'/../../../docs/evidence/phase-3/qa/defect-fixtures.json';

/** @var array<string, array<string, mixed>> $GLOBALS['qa_evidence'] */
$GLOBALS['qa_evidence'] = [];

afterAll(function (): void {
    if (getenv('QA_EVIDENCE') === '1' && $GLOBALS['qa_evidence'] !== []) {
        file_put_contents(QA_EVIDENCE_FILE, json_encode($GLOBALS['qa_evidence'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }
});

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->agent = fakeAgent();
    rvLoad();
    $this->client = makeClient('Rojhalat Kitchen');
    $this->owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
    config(['orbit.render.asset_origin' => 'https://orbit.example']);
    dsTemplate();
});

// ---- pure fixtures -------------------------------------------------------------------------------------------------

/** One composed output: positions in CSS px, logo on the start side of the locale's direction. */
function qaOut(string $locale, int $w, int $h, array $over = []): array
{
    $rtl = in_array($locale, ['ckb', 'ar'], true);
    $slots = [];
    foreach (['headline', 'body', 'cta', 'brand'] as $i => $param) {
        $slots[] = ['param' => $param, 'x' => 96, 'y' => (int) round($h * 0.28) + $i * 90, 'width' => $w - 192, 'height' => 80, 'visible' => true, 'in_viewport' => true, 'overflows' => false, 'generated_content' => false, 'covered' => false];
    }

    return array_replace([
        'size' => "{$w}x{$h}@2", 'asset_id' => (string) Str::uuid7(), 'width_px' => $w * 2, 'height_px' => $h * 2,
        'assets' => [['key' => 'logo', 'sha256' => QA_LOGO_SHA, 'x' => $rtl ? $w - 96 - 220 : 96, 'y' => 96, 'width' => 220, 'height' => 120]],
        'layout' => $slots,
    ], $over);
}

/** @return array{a11y_text: list<array{param: string, text: string}>, assets_bound: list<array<string, string>>, outputs: list<array<string, mixed>>} */
function qaJob(string $locale, array $sizes = [[1080, 1080], [1080, 1350]], array $over = []): array
{
    return array_replace([
        'a11y_text' => array_map(fn (string $p): array => ['param' => $p, 'text' => qaSlots($locale)[$p]], array_keys(qaSlots($locale))),
        'assets_bound' => [['key' => 'logo', 'asset_id' => 'logo-asset', 'sha256' => QA_LOGO_SHA]],
        'outputs' => array_map(fn (array $s): array => qaOut($locale, $s[0], $s[1]), $sizes),
    ], $over);
}

function qaSlots(string $locale): array
{
    return ['headline' => "Headline {$locale}", 'body' => "Body text {$locale} 10 AM to 11 PM", 'cta' => "Order {$locale}", 'brand' => 'Rojhalat Kitchen'];
}

function qaPixels(array $locales = ['ckb', 'en'], array $sizes = [[1080, 1080], [1080, 1350]], array $over = []): array
{
    $out = [];
    foreach ($locales as $l) {
        foreach ($sizes as $s) {
            $out["{$l}|{$s[0]}x{$s[1]}"] = array_replace_recursive([
                'dimensions' => ['width' => $s[0] * 2, 'height' => $s[1] * 2, 'matches' => true],
                'logo' => ['correlation' => 0.97, 'mad' => 0.02, 'background_hex' => '#121417', 'box_inside_image' => true, 'passed' => true, 'reason' => null, 'crop_png_base64' => 'AAAA', 'expected_png_base64' => 'AAAA'],
                'colors' => [['key' => 'primary', 'hex' => '#0b6e4f', 'coverage' => 0.2, 'nearest_hex' => '#0b6e4f', 'nearest_delta_e' => 0.0, 'passed' => true]],
            ], $over);
        }
    }

    return $out;
}

/** Every input of the seven checks, clean, with `$mut` applied to it. @return array<string, CheckResult> by key */
function qaRun(?callable $mut = null): array
{
    $f = [
        'locales' => ['ckb', 'en'], 'sizes' => [['w' => 1080, 'h' => 1080], ['w' => 1080, 'h' => 1350]], 'slots' => ['ckb' => qaSlots('ckb'), 'en' => qaSlots('en')],
        'jobs' => ['ckb' => qaJob('ckb'), 'en' => qaJob('en')], 'pixels' => qaPixels(), 'layout' => ['logo_position' => 'start'], 'logo_sha' => QA_LOGO_SHA, 'kit_logo_shas' => [QA_LOGO_SHA],
        'spec_colors' => ['primary' => '#0b6e4f'], 'kit_colors' => ['primary' => '#0b6e4f'], 'zones' => null,
        'approved' => ['ckb' => array_values(qaSlots('ckb')), 'en' => array_values(qaSlots('en'))],
        'assets' => [['role' => 'logo', 'id' => 'logo-asset', 'license_type' => 'client_supplied', 'license_holder' => 'Rojhalat Kitchen', 'license_basis' => 'Onboarding agreement', 'license_expires_at' => null]],
        'referenced' => [['id' => 'fact-1', 'state' => 'current']], 'outdated' => [],
    ];
    if ($mut !== null) {
        $f = $mut($f);
    }
    $cfg = config('orbit.qa');
    $results = [
        Checks::logo($f['locales'], $f['sizes'], $f['logo_sha'], $f['kit_logo_shas'], $f['layout'], $f['jobs'], $f['pixels'], (float) $cfg['center_tolerance']),
        Checks::copy($f['locales'], $f['slots'], $f['jobs'], $f['approved']),
        Checks::color($f['spec_colors'], $f['kit_colors'], $f['pixels'], array_keys($f['pixels']), (float) $cfg['color_delta_e']),
        Checks::safeZone($f['locales'], $f['sizes'], $f['jobs'], $f['zones'], $cfg),
        Checks::dimensions($f['locales'], $f['sizes'], 2, $f['jobs'], $f['pixels']),
        Checks::license($f['assets'], CarbonImmutable::now()),
        Checks::facts($f['referenced'], $f['outdated'], $f['slots'], 4),
    ];

    return array_combine(array_map(fn (CheckResult $r): string => $r->key, $results), $results);
}

function qaFailedKeys(array $results): array
{
    return array_keys(array_filter($results, fn (CheckResult $r): bool => ! $r->passed));
}

function qaNote(string $name, string $expectedKey, array $results): void
{
    $r = $results[$expectedKey];
    $GLOBALS['qa_evidence'][$name] = [
        'expected_failing_check' => $expectedKey, 'failed_checks' => qaFailedKeys($results), 'summary' => $r->summary,
        'failing_items' => array_slice(array_map(function (array $i): array {
            unset($i['evidence']);

            return $i;
        }, array_values(array_filter($r->items, fn (array $i): bool => ($i['passed'] ?? false) !== true))), 0, 3),
    ];
}

describe('colour distance', function (): void {
    it('implements CIEDE2000 (published test pairs) and measures brand colours', function (): void {
        expect(ColorMath::deltaE2000([50, 2.6772, -79.7751], [50, 0, -82.7485]))->toEqualWithDelta(2.0425, 0.0001)
            ->and(ColorMath::deltaE2000([50, 3.1571, -77.2803], [50, 0, -82.7485]))->toEqualWithDelta(2.8615, 0.0001)
            ->and(ColorMath::deltaE2000([60.2574, -34.0099, 36.2677], [60.4626, -34.1751, 39.4387]))->toEqualWithDelta(1.2644, 0.0001)
            ->and(ColorMath::deltaE2000Hex('#0b6e4f', '#0b6e4f'))->toBe(0.0)
            ->and(ColorMath::deltaE2000Hex('#0b6e4f', '#0b6e50'))->toBeLessThan(1.0)
            ->and(ColorMath::deltaE2000Hex('#0b6e4f', '#d62828'))->toBeGreaterThan(30.0);
    });
});

describe('the seven checks against crafted defects', function (): void {
    it('passes the clean fixture on every check', function (): void {
        $r = qaRun();
        expect(qaFailedKeys($r))->toBe([])->and(array_keys($r))->toBe(CheckResult::KEYS);
        foreach ($r as $c) {
            expect($c->summary)->not->toBe('')->and($c->items)->not->toBe([]);
        }
        $GLOBALS['qa_evidence']['clean'] = ['expected_failing_check' => null, 'failed_checks' => [], 'summaries' => array_map(fn (CheckResult $c): string => $c->summary, $r)];
    });

    it('DEFECT wrong logo position: the logo is drawn on the end side while the layout declares start (left to right and right to left)', function (): void {
        $r = qaRun(function (array $f): array {
            foreach (['ckb', 'en'] as $l) {
                foreach ($f['jobs'][$l]['outputs'] as $i => $o) {
                    $rtl = $l === 'ckb';
                    $f['jobs'][$l]['outputs'][$i]['assets'][0]['x'] = $rtl ? 96 : (int) explode('x', explode('@', $o['size'])[0])[0] - 96 - 220;
                }
            }

            return $f;
        });
        expect(qaFailedKeys($r))->toBe(['logo'])->and($r['logo']->summary)->toContain('sits on the', 'declares start');
        $reasons = array_column($r['logo']->items, 'reason');
        expect(array_unique($reasons))->toBe(['wrong_position']);
        qaNote('wrong_logo_position', 'logo', $r);
    });

    it('DEFECT logo pixels missing from its declared box', function (): void {
        $r = qaRun(fn (array $f): array => [...$f, 'pixels' => qaPixels(over: ['logo' => ['passed' => false, 'correlation' => 0.08, 'mad' => 0.33, 'reason' => 'region_blank']])]);
        expect(qaFailedKeys($r))->toBe(['logo'])->and($r['logo']->summary)->toContain('not visible in its declared box', 'region_blank');
        qaNote('logo_not_in_box', 'logo', $r);
    });

    it('DEFECT a logo that is not an approved brand-kit logo (hash differs) and a spec with no logo although the kit has one', function (): void {
        $other = qaRun(fn (array $f): array => [...$f, 'logo_sha' => str_repeat('b', 64)]);
        $none = qaRun(fn (array $f): array => [...$f, 'logo_sha' => null]);
        $noKit = qaRun(fn (array $f): array => [...$f, 'kit_logo_shas' => null]);
        expect(qaFailedKeys($other))->toBe(['logo'])->and($other['logo']->summary)->toContain('not one of the approved')
            ->and(qaFailedKeys($none))->toBe(['logo'])->and($none['logo']->summary)->toContain('no_logo_declared')
            ->and($noKit['logo']->passed)->toBeFalse()->and($noKit['logo']->summary)->toContain('no_approved_brand_kit');
        qaNote('logo_hash_mismatch', 'logo', $other);
    });

    it('does not pass a logo check for a brand kit with no logo by default: it says not applicable', function (): void {
        $r = qaRun(fn (array $f): array => [...$f, 'kit_logo_shas' => [], 'logo_sha' => null]);
        expect($r['logo']->passed)->toBeTrue()->and($r['logo']->summary)->toContain('not applicable');
    });

    it('DEFECT edited copy: the rendered accessibility text differs from the spec by one character', function (): void {
        $r = qaRun(function (array $f): array {
            $f['jobs']['en']['a11y_text'][0]['text'] = 'Headline en!';

            return $f;
        });
        expect(qaFailedKeys($r))->toBe(['copy'])->and($r['copy']->summary)->toContain('en/headline', 'first difference at character 11');
        qaNote('edited_copy_rendered', 'copy', $r);
    });

    it('DEFECT edited copy: the spec text is not a string of the approved copy', function (): void {
        $r = qaRun(function (array $f): array {
            $f['slots']['ckb']['cta'] = 'Order now!';
            $f['jobs']['ckb']['a11y_text'][2]['text'] = 'Order now!';

            return $f;
        });
        expect(qaFailedKeys($r))->toBe(['copy'])->and($r['copy']->summary)->toContain('ckb/cta', 'not a string of the approved copy');
        qaNote('edited_copy_not_approved', 'copy', $r);
    });

    it('DEFECT no approved copy referenced, and a slot the spec never set', function (): void {
        $none = qaRun(fn (array $f): array => [...$f, 'approved' => null]);
        $extra = qaRun(function (array $f): array {
            $f['jobs']['en']['a11y_text'][] = ['param' => 'legal', 'text' => 'Terms apply'];

            return $f;
        });
        expect(qaFailedKeys($none))->toBe(['copy'])->and($none['copy']->summary)->toContain('no_approved_copy')
            ->and(qaFailedKeys($extra))->toBe(['copy'])->and($extra['copy']->summary)->toContain('legal');
    });

    it('compares Kurdish text after Unicode normalisation only: a decomposed form passes, a different letter fails', function (): void {
        $composed = "\u{06CE}"; // ێ
        $r = qaRun(function (array $f) use ($composed): array {
            $f['slots']['ckb']['headline'] = "کۆمەڵێک {$composed}";
            $f['approved']['ckb'][] = $f['slots']['ckb']['headline'];
            $f['jobs']['ckb']['a11y_text'][0]['text'] = "کۆمەڵێک \u{064A}\u{0653}"; // not NFC-equal: a different letter sequence

            return $f;
        });
        expect($r['copy']->passed)->toBeFalse();
        $ok = qaRun(function (array $f): array {
            $f['slots']['ckb']['headline'] = "e\u{0301}"; // decomposed é
            $f['approved']['ckb'][] = "\u{00E9}";
            $f['jobs']['ckb']['a11y_text'][0]['text'] = "\u{00E9}";

            return $f;
        });
        expect($ok['copy']->passed)->toBeTrue();
    });

    it('DEFECT off-brand colour: the spec primary is red where the brand kit says green, and the brand colour is absent from the pixels', function (): void {
        $r = qaRun(fn (array $f): array => [...$f, 'spec_colors' => ['primary' => '#d62828'], 'pixels' => qaPixels(over: ['colors' => [['key' => 'primary', 'hex' => '#0b6e4f', 'coverage' => 0.0, 'nearest_hex' => '#d62828', 'nearest_delta_e' => 41.2, 'passed' => false]]])]);
        expect(qaFailedKeys($r))->toBe(['color'])->and($r['color']->summary)->toContain('off brand', 'delta E');
        $kinds = array_unique(array_column(array_filter($r['color']->items, fn (array $i): bool => ! $i['passed']), 'kind'));
        expect($kinds)->toEqualCanonicalizing(['spec_vs_kit', 'pixels']);
        qaNote('off_brand_color', 'color', $r);
    });

    it('accepts a colour within the tolerance and refuses one just outside it', function (): void {
        $near = qaRun(fn (array $f): array => [...$f, 'spec_colors' => ['primary' => '#0b6e50']]);
        $off = qaRun(fn (array $f): array => [...$f, 'spec_colors' => ['primary' => '#1a7e5f']]);
        expect($near['color']->passed)->toBeTrue()->and(ColorMath::deltaE2000Hex('#0b6e4f', '#1a7e5f'))->toBeGreaterThan(3.0)->and($off['color']->passed)->toBeFalse();
    });

    it('DEFECT safe zone: a headline is drawn 40 px from the top of a 9:16 canvas, inside the story UI', function (): void {
        $r = qaRun(function (array $f): array {
            $f['sizes'] = [['w' => 1080, 'h' => 1920]];
            $f['jobs'] = ['ckb' => qaJob('ckb', [[1080, 1920]]), 'en' => qaJob('en', [[1080, 1920]])];
            $f['pixels'] = qaPixels(sizes: [[1080, 1920]]);
            foreach (['ckb', 'en'] as $l) {
                $f['jobs'][$l]['outputs'][0]['assets'][0]['y'] = 300; // the logo sits below the story UI band
            }
            $f['jobs']['en']['outputs'][0]['layout'][0]['y'] = 40;

            return $f;
        });
        expect(qaFailedKeys($r))->toBe(['safe_zone'])->and($r['safe_zone']->summary)->toContain('en 1080x1920', 'slot headline', 'outside the safe zone');
        $bad = array_values(array_filter($r['safe_zone']->items, fn (array $i): bool => ! $i['passed']))[0];
        expect($bad['violations'][0]['overshoot_px'])->toBe(210.0)->and($bad['zone_source'])->toBe('agency_default_9_16');
        qaNote('safe_zone_violation', 'safe_zone', $r);
    });

    it('DEFECT safe zone: an element outside the canvas, and an element outside the template-declared 4:5 crop of a reel cover', function (): void {
        $off = qaRun(function (array $f): array {
            $f['jobs']['ckb']['outputs'][0]['layout'][1]['x'] = 700; // 700 + 888 wide > 1080

            return $f;
        });
        $reel = qaRun(function (array $f): array {
            $f['sizes'] = [['w' => 1080, 'h' => 1920]];
            $f['jobs'] = ['ckb' => qaJob('ckb', [[1080, 1920]]), 'en' => qaJob('en', [[1080, 1920]])];
            $f['pixels'] = qaPixels(sizes: [[1080, 1920]]);
            $f['zones'] = ['grid_crop_ratio_w_h' => 0.8];
            foreach (['ckb', 'en'] as $l) {
                $f['jobs'][$l]['outputs'][0]['assets'][0]['y'] = 300;
            }
            $f['jobs']['ckb']['outputs'][0]['layout'][0]['y'] = 200; // the 4:5 crop of 1080x1920 starts at y 285

            return $f;
        });
        expect(qaFailedKeys($off))->toBe(['safe_zone'])->and(qaFailedKeys($reel))->toBe(['safe_zone']);
        $item = array_values(array_filter($reel['safe_zone']->items, fn (array $i): bool => ! $i['passed']))[0];
        expect($item['zone']['top'])->toBe(285.0)->and($item['violations'][0]['overshoot_px'])->toBe(85.0);
    });

    it('computes the safe rectangle from the template margins, the crop ratio and the agency default', function (): void {
        $cfg = config('orbit.qa.safe_zones');
        $tpl = Checks::zone(1080, 1920, ['top_px_at_1920' => 250, 'bottom_px_at_1920' => 345], $cfg);
        $half = Checks::zone(540, 960, ['top_px_at_1920' => 250, 'bottom_px_at_1920' => 345], $cfg);
        $feed = Checks::zone(1080, 1350, null, $cfg);
        expect([$tpl['top'], $tpl['bottom'], $tpl['source']])->toBe([250.0, 1575.0, 'template'])->and([$half['top'], $half['bottom']])->toBe([125.0, 787.5])
            ->and([$feed['top'], $feed['bottom'], $feed['left'], $feed['right']])->toBe([0.0, 1350.0, 0.0, 1080.0]);
    });

    it('DEFECT wrong size: the stored file is half the pixel size of the template at its scale, and a locale has no output for a size', function (): void {
        $r = qaRun(fn (array $f): array => [...$f, 'pixels' => qaPixels(over: ['dimensions' => ['width' => 1080, 'height' => 1080, 'matches' => false]])]);
        $missing = qaRun(function (array $f): array {
            array_pop($f['jobs']['en']['outputs']);

            return $f;
        });
        expect(qaFailedKeys($r))->toContain('dimensions')->and($r['dimensions']->summary)->toContain('is 1080x1080 px, expected 2160x2160')
            ->and($missing['dimensions']->passed)->toBeFalse()->and($missing['dimensions']->summary)->toContain('No composed output for en at 1080x1350');
        qaNote('wrong_size', 'dimensions', $r);
    });

    it('DEFECT missing licence fields, an expired licence, and passes with nothing bound only as not applicable', function (): void {
        $missing = qaRun(fn (array $f): array => [...$f, 'assets' => [['role' => 'logo', 'id' => 'logo-asset', 'license_type' => null, 'license_holder' => null, 'license_basis' => null, 'license_expires_at' => null]]]);
        $partial = qaRun(fn (array $f): array => [...$f, 'assets' => [['role' => 'product', 'id' => 'p1', 'license_type' => 'stock', 'license_holder' => 'Stock Co', 'license_basis' => ' ', 'license_expires_at' => null]]]);
        $expired = qaRun(fn (array $f): array => [...$f, 'assets' => [['role' => 'logo', 'id' => 'logo-asset', 'license_type' => 'licensed', 'license_holder' => 'Agency', 'license_basis' => 'Contract 12', 'license_expires_at' => '2020-01-01T00:00:00+00:00']]]);
        $none = qaRun(fn (array $f): array => [...$f, 'assets' => []]);
        expect(qaFailedKeys($missing))->toBe(['license'])->and($missing['license']->summary)->toContain('has no license_type, license_holder, license_basis')
            ->and($partial['license']->summary)->toContain('has no license_basis')->and($expired['license']->summary)->toContain('expired licence')
            ->and($none['license']->passed)->toBeTrue()->and($none['license']->summary)->toContain('not applicable');
        qaNote('missing_license', 'license', $missing);
    });

    it('DEFECT expired, stale or superseded fact referenced by the spec, and the text of an outdated fact in a slot', function (): void {
        $expired = qaRun(fn (array $f): array => [...$f, 'referenced' => [['id' => 'f-old', 'state' => 'expired']]]);
        $missing = qaRun(fn (array $f): array => [...$f, 'referenced' => [['id' => 'f-x', 'state' => 'missing']]]);
        $text = qaRun(fn (array $f): array => [...$f, 'outdated' => [['id' => 'f-hours', 'text' => '10 AM to 11 PM', 'state' => 'expired']]]);
        $short = qaRun(fn (array $f): array => [...$f, 'outdated' => [['id' => 'f-n', 'text' => 'ab', 'state' => 'stale']]]);
        expect(qaFailedKeys($expired))->toBe(['facts'])->and($expired['facts']->summary)->toContain('f-old', 'expired')
            ->and($missing['facts']->summary)->toContain('missing')
            ->and(qaFailedKeys($text))->toBe(['facts'])->and($text['facts']->summary)->toContain('10 AM to 11 PM', 'f-hours', 'expired')
            ->and($short['facts']->passed)->toBeTrue();
        qaNote('expired_fact', 'facts', $expired);
        qaNote('expired_fact_text_in_slot', 'facts', $text);
    });

    it('lists approved strings of the locale variant of a script package, or every string of a plain copy', function (): void {
        $pkg = Checks::approvedStrings(['variants' => [['locale' => 'en', 'on_screen_text' => ['A', "B\nC"], 'caption' => ' Cap '], ['locale' => 'ckb', 'on_screen_text' => ['K']]]], ['en', 'ckb', 'ar']);
        $copy = Checks::approvedStrings(['headline' => 'H', 'lines' => ['x', 'y']], ['en']);
        expect($pkg['en'])->toBe(['A', "B\nC", 'B', 'C', 'Cap'])->and($pkg['ckb'])->toBe(['K'])->and($pkg['ar'])->toBe([])->and($copy['en'])->toBe(['H', 'x', 'y']);
    });
});

// ---- the gate, through W6 --------------------------------------------------------------------------------------------

function qaLogoKit(object $t, bool $licensed = true): string
{
    $logo = dsAsset($t, 'image', 'approved', null, 'image/png', $licensed);
    dsBrandKit($t, [$logo], ['primary' => '#0b6e4f', 'background' => '#121417']);

    return $logo;
}

function qaFact(object $t, mixed $value, ?string $validTo, string $checked = 'now'): string
{
    $id = (string) Str::uuid7();
    asOwner(fn () => ClientFact::query()->create([
        'id' => $id, 'client_id' => $t->client->id, 'lineage_id' => (string) Str::uuid7(), 'version' => 1, 'created_by' => $t->owner->id, 'created_at' => now(), 'approved_by' => $t->owner->id, 'approved_at' => now(), 'status' => 'approved',
        'subject' => 'opening hours', 'attribute' => 'hours', 'value' => $value, 'locale' => 'en', 'source_ref' => 'Owner statement', 'checked_at' => $checked === 'now' ? now() : CarbonImmutable::parse($checked),
        'valid_from' => now()->subYear(), 'valid_to' => $validTo === null ? null : CarbonImmutable::parse($validTo),
    ]));

    return $id;
}

function qaState(object $t, $run): array
{
    return asOwner(fn () => [
        'pending' => Approval::query()->where('run_id', $run->id)->where('status', 'pending')->first(),
        'revisions' => Approval::query()->where('run_id', $run->id)->where('status', 'revise_requested')->orderBy('round')->get()->all(),
        'attempts' => RunStep::query()->where('run_id', $run->id)->where('key', 'finalize')->orderBy('attempt')->get(['attempt', 'status'])->map(fn ($s): array => [$s->attempt, in_array($s->status, ['queued', 'running'], true) ? 'next' : $s->status])->all(),
        'checks' => QaCheck::query()->where('run_id', $run->id)->get()->keyBy('check_key'),
    ]);
}

describe('the gate before approval:graphic', function (): void {
    it('opens the owner approval for a clean graphic with a bound logo, licensed assets and a current fact, and stores the seven checks', function (): void {
        $logo = qaLogoKit($this);
        $fact = qaFact($this, 'Open 10 AM to 11 PM', '+1 year');
        [$run, $approval, $graphic, $spec] = dsGraphicToGate($this, 'qa-clean', ['assets' => ['logo' => $logo, 'product' => null], 'fact_ids' => [$fact]]);

        $s = qaState($this, $run);
        expect($approval)->toBeInstanceOf(Approval::class)->and($s['revisions'])->toBe([])->and($s['checks']->keys()->sort()->values()->all())->toBe(['color', 'copy', 'dimensions', 'facts', 'license', 'logo', 'safe_zone']);
        foreach ($s['checks'] as $c) {
            expect($c->passed)->toBeTrue("{$c->check_key}: {$c->summary}")->and($c->artifact_version_id)->toBe($spec)->and($c->client_id)->toBe($this->client->id);
        }
        // Evidence is stored: the logo item names its box, side and measurements.
        $item = $s['checks']['logo']->detail['items'][0];
        expect($item)->toMatchArray(['declared_position' => 'start', 'side' => 'start', 'passed' => true, 'correlation' => 0.97])->and($item['box'])->toHaveKeys(['x', 'y', 'width', 'height']);
        expect(asOwner(fn () => Artifact::query()->find($graphic)->status))->toBe('pending_approval');
    });

    $cases = [
        'logo on the wrong side' => ['logo', ['logo_side'], fn ($t) => ['assets' => ['logo' => qaLogoKit($t), 'product' => null]], 'declares start'],
        'logo pixels missing from the box' => ['logo', ['logo_pixels'], fn ($t) => ['assets' => ['logo' => qaLogoKit($t), 'product' => null]], 'not visible in its declared box'],
        'headline edited in the render' => ['copy', ['copy'], fn ($t) => [], 'differs from the spec'],
        'brand colour missing from the pixels' => ['color', ['pixel_color'], fn ($t) => [], 'does not appear in the render'],
        'off-brand colour in the spec' => ['color', [], fn ($t) => ['colors' => ['primary' => '#d62828']], 'off brand'],
        'text inside the story UI margin' => ['safe_zone', ['safe_zone'], fn ($t) => ['sizes' => [['w' => 1080, 'h' => 1920]]], 'outside the safe zone'],
        'wrong pixel size' => ['dimensions', ['half_size'], fn ($t) => [], 'is 1080x1080 px, expected 2160x2160'],
        'unlicensed logo' => ['license', [], function ($t): array {
            $logo = dsAsset($t, 'image', 'approved', null, 'image/png', false);
            dsBrandKit($t, [$logo], ['primary' => '#0b6e4f']);

            return ['assets' => ['logo' => $logo, 'product' => null]];
        }, 'has no license_type'],
        'expired fact referenced' => ['facts', [], fn ($t) => ['fact_ids' => [qaFact($t, 'Open 10 AM to 11 PM', '-1 month')]], 'expired'],
        'outdated fact text in a slot' => ['facts', [], function ($t): array {
            qaFact($t, '10 AM to 11 PM', '-1 week');

            return [];
        }, 'from fact'],
    ];

    foreach ($cases as $name => [$key, $defects, $prep, $words]) {
        it("sends a graphic back to the Designer with a readable finding: {$name}", function () use ($key, $defects, $prep, $words, $name): void {
            [$run, $approval, $graphic] = dsGraphicToGate($this, 'qa-'.Str::slug($name), $prep($this), array_fill_keys($defects, true));
            $s = qaState($this, $run);

            // No approval reaches the owner; the platform asked for a revision itself.
            expect($approval)->toBeNull()->and($s['pending'])->toBeNull()->and($s['revisions'])->toHaveCount(1);
            $rev = $s['revisions'][0];
            expect($rev->decided_by)->toBeNull()->and($rev->reason_code)->toBe('other')->and($rev->decision_result['source'])->toBe('qa')->and($rev->decision_note)->toContain('Automatic QA failed', "- {$key} (design spec", $words)
                ->and($s['checks'][$key]->passed)->toBeFalse()->and($s['checks'][$key]->summary)->toContain($words);
            expect(asOwner(fn () => Artifact::query()->find($graphic)->status))->toBe('rejected');

            // The next attempt of the gated step is queued and sees the findings like an owner's note.
            expect($s['attempts'])->toBe([[1, 'completed'], [2, 'next']]);
            $pack = asOwner(fn () => DB::table('context_packs')->where('step_id', rvStep($run, 'finalize')->id)->value('content'));
            expect((string) $pack)->toContain('revision_requests')->toContain('Automatic QA failed');
            $started = asOwner(fn () => Event::query()->where('run_id', $run->id)->where('type', 'revision.started')->get());
            expect($started)->toHaveCount(1)->and($started[0]->payload['reason_code'])->toBe('qa_failed');
            $GLOBALS['qa_evidence']["gate_{$key}_{$name}"] = ['revision_note' => $rev->decision_note, 'attempts' => $s['attempts']];
        });
    }

    it('applies the two revision rounds: a second failure blocks the next attempt for a person and still opens no approval', function (): void {
        [$run, $approval, , $specId] = dsGraphicToGate($this, 'qa-rounds', [], ['copy' => true]);
        expect($approval)->toBeNull();
        rvTick();
        $fin = rvJwt($this, rvStep($run, 'finalize'));
        $g2 = dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => [$specId], 'caption' => 'Second try'], 'qa-rounds-g2')->assertCreated()->json('data.artifact.id');
        rvCall('POST', "/internal/v1/artifacts/{$g2}/submit", $fin, [])->assertOk();
        dsComplete($this, $run, 'finalize', ['graphic_artifact_id' => $g2, 'design_spec_artifact_ids' => [$specId], 'locales' => ['ckb', 'en'], 'applied_findings' => 0, 'set_aside' => [], 'native_review_needed' => []]);

        $s = qaState($this, $run);
        expect($s['pending'])->toBeNull()->and($s['revisions'])->toHaveCount(2)->and(array_map(fn ($r) => $r->round, $s['revisions']))->toBe([0, 1])
            ->and($s['attempts'])->toBe([[1, 'completed'], [2, 'completed'], [3, 'blocked']]);
        $blocker = asOwner(fn () => DB::table('blockers')->where('run_id', $run->id)->whereNull('resolved_at')->get());
        expect($blocker)->toHaveCount(1)->and($blocker[0]->reason_code)->toBe('human')
            ->and(asOwner(fn () => Event::query()->where('run_id', $run->id)->where('type', 'revision.started')->count()))->toBe(1);
        // Same basis, same stored rows: the second failure did not run the checks again.
        expect($s['checks'])->toHaveCount(7);
        expect(asOwner(fn () => QaCheck::query()->where('run_id', $run->id)->count()))->toBe(7);
    });

    it('lets the Designer fix the defect: a revised spec that passes opens the approval', function (): void {
        [$run, $approval, , $specId] = dsGraphicToGate($this, 'qa-fix', [], ['copy' => true]);
        expect($approval)->toBeNull();
        rvTick();
        $fin = rvJwt($this, rvStep($run, 'finalize'));
        $spec = asOwner(fn () => DesignSpec::query()->where('artifact_id', $specId)->sole());
        dsResetHttp();
        dsFakeRender();
        $v2 = dsWrite($fin, 'design_spec', dsSpec(['brief' => 'Fixed', 'copy_ref' => $spec->copy_ref]), 'qa-fix-v2', $specId)->assertCreated()->json('data.artifact.id');
        rvCall('POST', '/internal/v1/render/compose', $fin, ['artifact_id' => $v2], 'qa-fix-compose')->assertOk();
        $g2 = dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => [$v2]], 'qa-fix-g2')->assertCreated()->json('data.artifact.id');
        rvCall('POST', "/internal/v1/artifacts/{$g2}/submit", $fin, [])->assertOk();
        dsComplete($this, $run, 'finalize', ['graphic_artifact_id' => $g2, 'design_spec_artifact_ids' => [$v2], 'locales' => ['ckb', 'en'], 'applied_findings' => 1, 'set_aside' => [], 'native_review_needed' => []]);
        $s = qaState($this, $run);
        expect($s['pending'])->toBeInstanceOf(Approval::class)->and($s['pending']->round)->toBe(1)->and($s['attempts'])->toBe([[1, 'completed'], [2, 'completed']]);
    });

    it('blocks the step for a person, without using a revision round, when the pixels cannot be measured', function (): void {
        [$run, $approval] = dsGraphicToGate($this, 'qa-down', [], ['pixels_down' => true], 409);
        $s = qaState($this, $run);
        expect($approval)->toBeNull()->and($s['pending'])->toBeNull()->and($s['revisions'])->toBe([])->and($s['checks'])->toHaveCount(0);
        $step = rvStep($run, 'finalize');
        expect($step->status)->toBe('blocked');
        $blocker = asOwner(fn () => DB::table('blockers')->where('step_id', $step->id)->whereNull('resolved_at')->first());
        expect($blocker->reason_code)->toBe('policy')->and($blocker->detail)->toContain('checks_unavailable', 'render service could not measure');
    });

    it('does not gate other approvals: a step without a graphic artifact opens its approval as before', function (): void {
        $gate = app(PreApprovalCheck::class);
        expect($gate->evaluate((string) Str::uuid7(), 'concept'))->toBeNull()->and($gate->evaluate((string) Str::uuid7(), 'graphic'))->toBeNull();
    });
});

// ---- tools -----------------------------------------------------------------------------------------------------------

function qaReviewJwt(object $t, $run): string
{
    return rvJwt($t, rvStep($run, 'review'));
}

function qaTemplatesRepo(): string
{
    $dir = sys_get_temp_dir().'/orbit-qa-trepo-'.Str::random(10);
    $t = $dir.'/templates/feed_post_v1';
    mkdir($t.'/fixtures', 0775, true);
    file_put_contents("{$t}/template.json", json_encode(['key' => 'feed_post_v1', 'title' => 'Feed post', 'kind' => 'feed_post', 'sizes' => [['w' => 1080, 'h' => 1080]], 'scale' => 2, 'locales' => ['ckb', 'ar', 'en']]));
    file_put_contents("{$t}/template.html", '<p data-param="headline"></p>');
    file_put_contents("{$t}/template.css", 'p { margin-left: 8px; }');
    file_put_contents("{$t}/params.schema.json", '{"type":"object"}');
    file_put_contents("{$t}/fixture.json", '{"headline":{"text":"Hi","lang":"en","dir":"ltr"}}');
    foreach ([['init', '-q', '-b', 'main'], ['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'seed']] as $args) {
        (new Process(['git', ...$args], $dir))->mustRun();
    }

    return $dir;
}

describe('qa tools for the Reviewer', function (): void {
    it('qa_check returns pass or fail per check without pixels, computed from the stored composition, and stores each once', function (): void {
        [$run, $spec] = dsComposed($this, 'qa-tool', [], ['copy' => true]);
        $jwt = qaReviewJwt($this, $run);
        $r = rvCall('POST', '/internal/v1/qa/checks', $jwt, ['artifact_id' => $spec])->assertOk()->json('data');
        expect($r['status'])->toBe('fail')->and($r['passed'])->toBeFalse()->and($r['specs'])->toHaveCount(1);
        $byKey = collect($r['specs'][0]['checks'])->keyBy('check_key');
        expect($byKey->keys()->all())->toBe(CheckResult::KEYS)->and($byKey['copy']['passed'])->toBeFalse()->and($byKey['copy']['summary'])->toContain('/headline')->and($byKey['dimensions']['passed'])->toBeTrue();
        expect(json_encode($r))->not->toContain('crop_png_base64');
        $again = rvCall('POST', '/internal/v1/qa/checks', $jwt, ['artifact_id' => $spec])->assertOk()->json('data');
        expect($again['status'])->toBe('fail')->and(asOwner(fn () => QaCheck::query()->where('artifact_version_id', $spec)->count()))->toBe(7)
            ->and(count(dsRenderRequests('/qa/pixels')))->toBe(4); // 2 locales x 2 sizes, measured once
    });

    it('refuses an artifact outside the run, a scope without qa:run and an unknown kind', function (): void {
        [$run, $spec] = dsComposed($this, 'qa-scope');
        $other = dsStart('graphic', $this->client, 'qa-scope-other');
        $foreign = dsWrite(rvJwt($this, rvStep($other, 'design_spec')), 'design_spec', dsSpec(), 'qa-foreign')->assertCreated()->json('data.artifact.id');
        rvCall('POST', '/internal/v1/qa/checks', qaReviewJwt($this, $run), ['artifact_id' => $foreign])->assertNotFound();
        rvCall('POST', '/internal/v1/qa/checks', qaReviewJwt($this, $run), ['artifact_id' => (string) Str::uuid7()])->assertNotFound();
        // The compose step of a W6 version 1 style token (no qa:run) is refused before the controller. The design_spec step holds none.
        rvCall('POST', '/internal/v1/qa/checks', rvJwt($this, rvStep($other, 'design_spec')), ['artifact_id' => $foreign])->assertForbidden();
        expect($spec)->not->toBe('');
    });

    it('qa_view serves the downscaled composition and records that pixels were served; the review row says so, not the model', function (): void {
        [$run, $spec] = dsComposed($this, 'qa-view');
        $jwt = qaReviewJwt($this, $run);
        $review = [
            'artifact_id' => $spec, 'verdict' => 'revise', 'checks_run' => ['brand', 'language'], 'needs_native_review' => true,
            'findings' => [['severity' => 'medium', 'area' => 'layout', 'location' => 'headline', 'issue' => 'The headline is close to the logo.', 'suggestion' => 'More space below the logo.']],
        ];
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, $review, 'review-before-checks')->assertStatus(409)->assertJsonPath('error.code', 'qa_not_run');
        rvCall('POST', '/internal/v1/qa/checks', $jwt, ['artifact_id' => $spec])->assertOk();

        $first = rvCall('POST', '/internal/v1/qa/reviews', $jwt, $review, 'review-1')->assertCreated();
        expect($first->json('data.pixels_seen'))->toBeFalse();

        $v = $this->flushHeaders()->json('GET', "/internal/v1/qa/view?artifact_id={$spec}&locale=ckb&size=1080x1350", [], ['Authorization' => "Bearer {$jwt}"])->assertOk()->json('data');
        $png = base64_decode($v['png_base64'], true);
        $info = getimagesizefromstring((string) $png);
        expect($v)->toMatchArray(['locale' => 'ckb', 'size' => '1080x1350', 'width_px' => 2160, 'height_px' => 2700, 'downscaled' => true])->and($info['mime'])->toBe('image/png')->and(max($info[0], $info[1]))->toBe(1024);
        $this->flushHeaders()->json('GET', "/internal/v1/qa/view?artifact_id={$spec}&locale=ar", [], ['Authorization' => "Bearer {$jwt}"])->assertNotFound();

        $second = rvCall('POST', '/internal/v1/qa/reviews', $jwt, ['verdict' => 'pass'] + $review, 'review-2')->assertCreated();
        expect($second->json('data.pixels_seen'))->toBeTrue();
        $replay = rvCall('POST', '/internal/v1/qa/reviews', $jwt, ['verdict' => 'pass'] + $review, 'review-2')->assertOk();
        expect($replay->json('data.replayed'))->toBeTrue()->and($replay->json('data.id'))->toBe($second->json('data.id'));
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, $review, 'review-2')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
        expect(asOwner(fn () => QaReview::query()->where('artifact_version_id', $spec)->count()))->toBe(2);
    });

    it('validates a review: verdict, finding shape and size', function (): void {
        [$run, $spec] = dsComposed($this, 'qa-valid');
        $jwt = qaReviewJwt($this, $run);
        rvCall('POST', '/internal/v1/qa/checks', $jwt, ['artifact_id' => $spec])->assertOk();
        $ok = ['artifact_id' => $spec, 'verdict' => 'pass', 'findings' => [], 'checks_run' => [], 'needs_native_review' => false];
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, ['verdict' => 'maybe'] + $ok, 'valid-review-1')->assertStatus(422);
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, ['findings' => [['severity' => 'huge', 'area' => 'layout', 'location' => 'x', 'issue' => 'y', 'suggestion' => 'z']]] + $ok, 'valid-review-2')->assertStatus(422);
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, $ok)->assertStatus(422); // no Idempotency-Key
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, $ok, 'valid-review-3')->assertCreated();
    });

    it('template_request_change queues a repair task whose screenshot is the stored composition, once per finding', function (): void {
        $repo = qaTemplatesRepo();
        config(['orbit.templates.repo_path' => $repo]);
        $this->app->instance(TemplatesRepo::class, new TemplatesRepo($repo));
        [$run, $spec] = dsComposed($this, 'qa-tpl');
        $jwt = qaReviewJwt($this, $run);
        $body = ['artifact_id' => $spec, 'locale' => 'ckb', 'size' => '1080x1080', 'finding' => ['summary' => 'The headline overflows in every language.', 'severity' => 'high']];
        $first = rvCall('POST', '/internal/v1/templates/tasks', $jwt, $body)->assertCreated();
        $again = rvCall('POST', '/internal/v1/templates/tasks', $jwt, $body)->assertOk();
        expect($first->json('data'))->toMatchArray(['kind' => 'repair', 'template_key' => 'feed_post_v1', 'status' => 'awaiting_owner', 'created' => true])->and($again->json('data.task_id'))->toBe($first->json('data.task_id'));
        $task = asOwner(fn () => TemplateTask::query()->findOrFail($first->json('data.task_id')));
        expect($task->kind)->toBe('repair')->and($task->spec['finding'])->toMatchArray(['summary' => 'The headline overflows in every language.', 'locale' => 'ckb', 'size' => '1080x1080', 'severity' => 'high'])
            ->and($task->requested_by)->toBeNull()->and(Storage::disk('local')->exists((string) $task->screenshot_path))->toBeTrue()
            ->and($task->spec)->not->toHaveKey('slots')
            // p8.security M6: an agent-created task waits for the owner and does not send the composed client graphic to Codex.
            ->and($task->origin)->toBe('agent')->and($task->run_id)->toBe($run->id)->and($task->screenshot_allowed)->toBeFalse();
        Queue::assertNotPushed(RunTemplateTaskJob::class);
        // Only the owner releases it, and may choose to let Codex see the screenshot.
        $producer = asOwner(fn () => User::factory()->role(Role::Producer)->create());
        $this->actingAs($producer)->postJson("/api/v1/template-tasks/{$task->id}/confirm")->assertForbidden();
        $owner = asOwner(fn () => User::factory()->role(Role::Owner)->create());
        $this->actingAs($owner)->postJson("/api/v1/template-tasks/{$task->id}/confirm", ['send_screenshot' => true])->assertOk()->assertJsonPath('data.task.status', 'queued');
        Queue::assertPushed(RunTemplateTaskJob::class);
        expect(asOwner(fn () => TemplateTask::query()->findOrFail($task->id))->screenshot_allowed)->toBeTrue();
        // A spec the run does not have, and a token without template:request, are refused.
        rvCall('POST', '/internal/v1/templates/tasks', $jwt, ['artifact_id' => (string) Str::uuid7()] + $body)->assertNotFound();
        $qaOnly = app(IssueCapabilityToken::class)->handle(ClientId::fromString($this->client->id), 'reviewer', [CapabilityScope::QaRun], $run->id, rvStep($run, 'review')->id, '1');
        rvCall('POST', '/internal/v1/templates/tasks', $qaOnly, $body)->assertForbidden();
        (new Process(['rm', '-rf', $repo]))->run();
    });

    it('registers the tools on the matrix and the Reviewer prompt v2 carries them, v1 does not', function (): void {
        foreach (['qa_check', 'qa_view', 'qa_review_record'] as $tool) {
            expect(ToolCatalog::scopeOf($tool)?->value)->toBe('qa:run');
        }
        expect(ToolCatalog::scopeOf('template_request_change')?->value)->toBe('template:request');
        $v1 = asOwner(fn () => RolePromptVersion::query()->where('label', 'reviewer@1')->sole());
        $v2 = asOwner(fn () => RolePromptVersion::query()->where('label', 'reviewer@2')->sole());
        expect($v1->status)->toBe('retired')->and($v2->status)->toBe('active')->and($v1->tools)->not->toContain('qa_check')
            ->and($v2->tools)->toBe(['context_read', 'knowledge_search', 'artifact_read', 'qa_check', 'qa_view', 'qa_review_record', 'template_request_change'])
            ->and($v2->system_prompt)->toContain('# Reviewing a graphic', 'qa_view', 'Never contradict', 'Describe only what you see')
            ->and(array_keys($v2->agents))->toEqualCanonicalizing(['brand_checker', 'language_checker', 'culture_checker']);
    });
});

// ---- the QA page, licences, isolation ----------------------------------------------------------------------------------

describe('the QA page and licence fields', function (): void {
    it('lists check results, review findings and revision history, with crops only on failing items', function (): void {
        $logo = qaLogoKit($this);
        [$run, $spec] = dsComposed($this, 'qa-page', ['assets' => ['logo' => $logo, 'product' => null]], ['logo_pixels' => true]);
        $jwt = qaReviewJwt($this, $run);
        rvCall('POST', '/internal/v1/qa/checks', $jwt, ['artifact_id' => $spec])->assertOk();
        rvCall('POST', '/internal/v1/qa/reviews', $jwt, ['artifact_id' => $spec, 'verdict' => 'revise', 'checks_run' => ['brand'], 'needs_native_review' => true,
            'findings' => [['severity' => 'high', 'area' => 'layout', 'location' => 'logo', 'issue' => 'The logo is not where the layout says.', 'suggestion' => 'Check the logo region.']]], 'page-review')->assertCreated();
        dsComplete($this, $run, 'review', ['artifact_id' => $spec, 'verdict' => 'revise', 'findings' => [], 'checks_run' => ['brand'], 'needs_native_review' => true]);
        $fin = rvJwt($this, rvStep($run, 'finalize'));
        $g = dsWrite($fin, 'graphic', ['design_spec_artifact_ids' => [$spec]], 'page-g')->assertCreated()->json('data.artifact.id');
        rvCall('POST', "/internal/v1/artifacts/{$g}/submit", $fin, [])->assertOk();
        dsComplete($this, $run, 'finalize', ['graphic_artifact_id' => $g, 'design_spec_artifact_ids' => [$spec], 'locales' => ['ckb', 'en'], 'applied_findings' => 0, 'set_aside' => [], 'native_review_needed' => []]);

        $page = $this->actingAs($this->owner)->getJson('/api/v1/studio/qa')->assertOk()->json('data');
        $r = $page['runs'][0];
        expect($page['check_keys'])->toBe(CheckResult::KEYS)->and($page['thresholds']['color_delta_e'])->toEqual(3)
            ->and($r)->toMatchArray(['client_name' => 'Rojhalat Kitchen', 'definition_key' => 'graphic'])->and($r['specs'])->toHaveCount(1);
        $checks = collect($r['specs'][0]['checks'])->keyBy('check_key');
        expect($checks['logo']['status'])->toBe('fail')->and($checks['logo']['items'][0]['evidence'])->toHaveKeys(['crop_png_base64', 'expected_png_base64'])
            ->and($checks['copy']['status'])->toBe('pass')->and($checks['copy']['items'][0])->not->toHaveKey('evidence')
            ->and($r['specs'][0]['reviews'][0])->toMatchArray(['verdict' => 'revise', 'pixels_seen' => false, 'needs_native_review' => true])->and($r['specs'][0]['reviews'][0]['findings'][0]['area'])->toBe('layout')
            ->and($r['specs'][0]['check_runs'])->toHaveCount(1)->and($r['specs'][0]['check_runs'][0]['failed'])->toBe(['logo']);
        expect($r['revisions'])->toHaveCount(1)->and($r['revisions'][0])->toMatchArray(['round' => 0, 'status' => 'revise_requested', 'source' => 'qa'])->and($r['revisions'][0]['note'])->toContain('Automatic QA failed')
            ->and($r['graphic']['status'])->toBe('rejected');
    });

    it('shows nothing to a user without access and is empty without runs', function (): void {
        $this->getJson('/api/v1/studio/qa')->assertUnauthorized();
        $this->actingAs($this->owner)->getJson('/api/v1/studio/qa')->assertOk()->assertJsonPath('data.runs', []);
        dsGraphicToGate($this, 'qa-iso');
        // Row-level security: another client's scope sees none of the QA rows, and they cannot be changed or deleted.
        $other = makeClient('Other Co');
        $scope = app(DatabaseScope::class);
        foreach (['qa_checks', 'qa_reviews'] as $table) {
            expect($scope->runAsClient(ClientId::fromString($other->id), fn () => DB::table($table)->count()))->toBe(0);
        }
        expect(asOwner(fn () => DB::table('qa_checks')->count()))->toBe(7);
        expect(fn () => asOwner(fn () => DB::table('qa_checks')->update(['passed' => false])))->toThrow(QueryException::class);
        expect(fn () => asOwner(fn () => DB::table('qa_checks')->delete()))->toThrow(QueryException::class);
    });

    it('accepts licence fields on upload and refuses an unknown licence type', function (): void {
        $png = UploadedFile::fake()->image('logo.png', 100, 100);
        $res = $this->actingAs($this->owner)->post("/api/v1/clients/{$this->client->id}/assets", [
            'image' => $png, 'provenance_note' => 'Supplied by the owner', 'license_type' => 'client_supplied', 'license_holder' => 'Rojhalat Kitchen',
            'license_basis' => 'Supplied under the onboarding agreement', 'license_expires_at' => '2030-01-01',
        ], ['Idempotency-Key' => 'license-up-1', 'Accept' => 'application/json']);
        $res->assertCreated();
        expect($res->json('data.asset'))->toMatchArray(['license_type' => 'client_supplied', 'license_holder' => 'Rojhalat Kitchen']);
        $this->actingAs($this->owner)->post("/api/v1/clients/{$this->client->id}/assets", [
            'image' => UploadedFile::fake()->image('b.png', 90, 90), 'provenance_note' => 'x', 'license_type' => 'free-for-all',
        ], ['Idempotency-Key' => 'license-up-2', 'Accept' => 'application/json'])->assertStatus(422);
    });
});

describe('@live', function (): void {
    it('has a real Reviewer judge a real render: qa_check, qa_view and a stored review with pixels seen', function (): void {
        // Run by hand with ORBIT_LIVE_TESTS=1 against the running agent service (ANTHROPIC_API_KEY, billing enabled), the
        // render service with the demo client's template, brand kit and an approved script package. The W6 run is driven
        // to its review step by the Designer for real; the Reviewer must call qa_check and qa_view, store its review, and
        // the stored review must say it saw the pixels. Asserts the evidence, not the model's opinion.
        $client = Client::query()->where('name', (string) env('ORBIT_LIVE_DEMO_CLIENT', 'Rojhalat Kitchen'))->firstOrFail();
        $run = app(StartWorkflowRun::class)->handle('graphic', $client, ['kind' => 'director', 'note' => 'Feed post from the latest approved script package.', 'window' => null], 'live-qa-'.Str::uuid7(), 'system');
        for ($i = 0; $i < 900 && asOwner(fn () => WorkflowRun::query()->findOrFail($run->id)->status) === 'running'; $i++) {
            rvTick();
            sleep(2);
        }
        $review = asOwner(fn () => QaReview::query()->where('run_id', $run->id)->orderByDesc('created_at')->firstOrFail());
        expect($review->pixels_seen)->toBeTrue()->and($review->findings)->toBeArray()
            ->and(asOwner(fn () => QaCheck::query()->where('artifact_version_id', $review->artifact_version_id)->count()))->toBeGreaterThanOrEqual(7);
    })->skip('@live: needs ANTHROPIC_API_KEY with billing enabled, the running agent and render services and the demo client (docs/LIMITATIONS.md); written, not yet run.');
});
