<?php

declare(strict_types=1);

namespace App\Profit;

/** Geometry of the SVG chart of the profit report: several lines on one axis that also goes below zero (pure calculation). */
final class ProfitChart
{
    public const WIDTH = 760;
    public const HEIGHT = 240;
    private const LEFT = 92;
    private const RIGHT = 24;
    private const TOP = 14;
    private const BOTTOM = 36;
    private const TICKS = 5;

    /**
     * @param array<string, float[]> $series name => one value per point; all of the same length
     * @return array{width: int, height: int, left: int, right: int, zero: float, ticks: array<int, array{value: float, y: float}>, x: float[], lines: array<string, array{polyline: string, points: array<int, array{x: float, y: float, value: float}>}>}
     */
    public static function build(array $series): array
    {
        $all = array_merge([0.0], ...array_values(array_map(static fn (array $v): array => array_map('floatval', array_values($v)), $series)));
        [$low, $high] = [min($all), max($all)];
        $step = self::step(($high - $low) / self::TICKS);
        $bottom = floor($low / $step) * $step;
        $top = max(ceil($high / $step) * $step, $bottom + $step);
        $plotWidth = self::WIDTH - self::LEFT - self::RIGHT;
        $plotHeight = self::HEIGHT - self::TOP - self::BOTTOM;
        $y = static fn (float $value): float => round(self::TOP + $plotHeight * ($top - $value) / ($top - $bottom), 1);
        $ticks = [];

        for ($i = 0, $n = (int) round(($top - $bottom) / $step); $i <= $n; $i++) {
            $value = round($bottom + $step * $i, 2);
            $ticks[] = ['value' => $value, 'y' => $y($value)];
        }

        $count = max(1, max(array_map('count', $series) ?: [1]));
        $x = [];

        for ($i = 0; $i < $count; $i++) {
            $x[] = round(self::LEFT + ($count > 1 ? $plotWidth * $i / ($count - 1) : $plotWidth / 2), 1);
        }

        $lines = [];

        foreach ($series as $name => $values) {
            $points = [];

            foreach (array_values($values) as $i => $value) {
                $points[] = ['x' => $x[$i], 'y' => $y((float) $value), 'value' => (float) $value];
            }

            $lines[$name] = ['polyline' => implode(' ', array_map(static fn (array $p): string => $p['x'] . ',' . $p['y'], $points)), 'points' => $points];
        }

        return ['width' => self::WIDTH, 'height' => self::HEIGHT, 'left' => self::LEFT, 'right' => self::WIDTH - self::RIGHT, 'zero' => $y(0.0), 'ticks' => $ticks, 'x' => $x, 'lines' => $lines];
    }

    /** 1, 2 or 5 x 10^n, not smaller than $raw; 0.2 for an empty chart. */
    private static function step(float $raw): float
    {
        if ($raw <= 0) {
            return 0.2;
        }

        $magnitude = 10 ** floor(log10($raw));
        $normalized = $raw / $magnitude;

        return ($normalized <= 1 ? 1 : ($normalized <= 2 ? 2 : ($normalized <= 5 ? 5 : 10))) * $magnitude;
    }
}
