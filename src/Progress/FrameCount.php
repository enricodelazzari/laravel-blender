<?php

declare(strict_types=1);

namespace Maize\Blender\Progress;

/**
 * The number of frames a command renders, when it can be known without opening the file.
 *
 * @internal
 */
final class FrameCount
{
    /**
     * @param  array<int, string>  $render  The render arguments (`--render-frame ...` or `--frame-start ... --render-anim`).
     * @param  bool  $still  Whether a still image is rendered (`renderStill()`).
     */
    public static function of(array $render, bool $still = false): ?int
    {
        if ($still) {
            return 1;
        }

        $index = array_search('--render-frame', $render, true);

        if ($index !== false) {
            return self::ofFrameList($render[$index + 1] ?? '');
        }

        if (! in_array('--render-anim', $render, true)) {
            return null;
        }

        $start = self::option($render, '--frame-start');
        $end = self::option($render, '--frame-end');
        $step = self::option($render, '--frame-jump') ?? 1;

        if ($start === null || $end === null || $step < 1 || $end < $start) {
            return null;
        }

        return intdiv($end - $start, $step) + 1;
    }

    /**
     * Frames as accepted by `--render-frame`: `1,3,5..10`, `+1`, `-2..-1`.
     */
    private static function ofFrameList(string $frames): ?int
    {
        if ($frames === '') {
            return null;
        }

        $count = 0;

        foreach (explode(',', $frames) as $frame) {
            if (preg_match('/^[+-]?\d+$/', $frame) === 1) {
                $count++;

                continue;
            }

            // Both ends of a range must be absolute, or relative to the same end of the frame range.
            if (preg_match('/^([+-]?)(\d+)\.\.([+-]?)(\d+)$/', $frame, $matches) !== 1 || $matches[1] !== $matches[3]) {
                return null;
            }

            $from = $matches[1] === '-' ? -(int) $matches[2] : (int) $matches[2];
            $to = $matches[3] === '-' ? -(int) $matches[4] : (int) $matches[4];

            if ($to < $from) {
                return null;
            }

            $count += $to - $from + 1;
        }

        return $count;
    }

    /**
     * @param  array<int, string>  $render
     */
    private static function option(array $render, string $option): ?int
    {
        $index = array_search($option, $render, true);

        if ($index === false || ! isset($render[$index + 1]) || preg_match('/^-?\d+$/', $render[$index + 1]) !== 1) {
            return null;
        }

        return (int) $render[$index + 1];
    }
}
