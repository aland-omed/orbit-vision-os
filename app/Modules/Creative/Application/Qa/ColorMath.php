<?php

declare(strict_types=1);

namespace App\Modules\Creative\Application\Qa;

/** sRGB (D65) to CIELAB and the CIEDE2000 colour difference (Sharma, Wu, Dalal 2005). */
final class ColorMath
{
    /** @return array{0: float, 1: float, 2: float} */
    public static function hexToLab(string $hex): array
    {
        $n = (int) hexdec(ltrim($hex, '#'));
        $lin = static function (int $c): float {
            $v = $c / 255;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };
        $r = $lin(($n >> 16) & 255);
        $g = $lin(($n >> 8) & 255);
        $b = $lin($n & 255);
        $x = (0.4124564 * $r + 0.3575761 * $g + 0.1804375 * $b) / 0.95047;
        $y = 0.2126729 * $r + 0.7151522 * $g + 0.072175 * $b;
        $z = (0.0193339 * $r + 0.119192 * $g + 0.9503041 * $b) / 1.08883;
        $f = static fn (float $t): float => $t > 216 / 24389 ? $t ** (1 / 3) : ((24389 / 27) * $t + 16) / 116;
        [$fx, $fy, $fz] = [$f($x), $f($y), $f($z)];

        return [116 * $fy - 16, 500 * ($fx - $fy), 200 * ($fy - $fz)];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $a
     * @param  array{0: float, 1: float, 2: float}  $b
     */
    public static function deltaE2000(array $a, array $b): float
    {
        [$l1, $a1, $b1] = $a;
        [$l2, $a2, $b2] = $b;
        $c1 = hypot($a1, $b1);
        $c2 = hypot($a2, $b2);
        $cbar = ($c1 + $c2) / 2;
        $g = 0.5 * (1 - sqrt($cbar ** 7 / ($cbar ** 7 + 25 ** 7)));
        $ap1 = (1 + $g) * $a1;
        $ap2 = (1 + $g) * $a2;
        $cp1 = hypot($ap1, $b1);
        $cp2 = hypot($ap2, $b2);
        $hp = static fn (float $y, float $x): float => ($y == 0.0 && $x == 0.0) ? 0.0 : fmod(rad2deg(atan2($y, $x)) + 360, 360);
        $hp1 = $hp($b1, $ap1);
        $hp2 = $hp($b2, $ap2);
        $dLp = $l2 - $l1;
        $dCp = $cp2 - $cp1;
        $dhp = 0.0;
        if ($cp1 * $cp2 != 0.0) {
            $dhp = $hp2 - $hp1;
            if ($dhp > 180) {
                $dhp -= 360;
            } elseif ($dhp < -180) {
                $dhp += 360;
            }
        }
        $dHp = 2 * sqrt($cp1 * $cp2) * sin(deg2rad($dhp / 2));
        $lbp = ($l1 + $l2) / 2;
        $cbp = ($cp1 + $cp2) / 2;
        $hbp = $hp1 + $hp2;
        if ($cp1 * $cp2 != 0.0) {
            if (abs($hp1 - $hp2) > 180) {
                $hbp += $hp1 + $hp2 < 360 ? 360 : -360;
            }
            $hbp /= 2;
        }
        $t = 1 - 0.17 * cos(deg2rad($hbp - 30)) + 0.24 * cos(deg2rad(2 * $hbp)) + 0.32 * cos(deg2rad(3 * $hbp + 6)) - 0.2 * cos(deg2rad(4 * $hbp - 63));
        $dTheta = 30 * exp(-((($hbp - 275) / 25) ** 2));
        $rc = 2 * sqrt($cbp ** 7 / ($cbp ** 7 + 25 ** 7));
        $sl = 1 + (0.015 * ($lbp - 50) ** 2) / sqrt(20 + ($lbp - 50) ** 2);
        $sc = 1 + 0.045 * $cbp;
        $sh = 1 + 0.015 * $cbp * $t;
        $rt = -sin(deg2rad(2 * $dTheta)) * $rc;

        return sqrt(($dLp / $sl) ** 2 + ($dCp / $sc) ** 2 + ($dHp / $sh) ** 2 + $rt * ($dCp / $sc) * ($dHp / $sh));
    }

    public static function deltaE2000Hex(string $a, string $b): float
    {
        return self::deltaE2000(self::hexToLab($a), self::hexToLab($b));
    }
}
