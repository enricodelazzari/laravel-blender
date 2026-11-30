<?php

declare(strict_types=1);

namespace Maize\Blender\Progress;

/**
 * Parses the output of Blender in real time and reports the render progress.
 *
 * It is fed with the chunks received by the process output callback (stdout
 * and stderr are buffered separately, lines may be split across chunks) and
 * understands the render status lines of Blender 4 (`Fra:12 Mem:... | Sample 64/128`)
 * and Blender 5 (`00:00.273  render | Fra: 12 | Mem: 1M | Sample 64/128`, note the space after `Fra:`)
 * and the unified logger of Blender 5, which prefixes the same messages with a
 * timestamp and a category and may write them to stderr, as well as the frames added
 * to a video (`Append frame 12`, `render | Video append frame 12`). Unknown lines are ignored:
 * the parser never throws.
 */
final class ProgressParser
{
    /**
     * Partial lines longer than this are not render status lines: they are dropped.
     */
    private const int MAX_LINE_LENGTH = 65536;

    /** @var array<string, string> */
    private array $buffers = [];

    private ?int $frame = null;

    private ?int $samplesDone = null;

    private ?int $samplesTotal = null;

    private ?int $tilesDone = null;

    private ?int $tilesTotal = null;

    /**
     * Whether Blender reported the current frame as finished.
     */
    private bool $finished = false;

    /**
     * Whether the current frame is counted in $framesCompleted (it was saved).
     */
    private bool $closed = false;

    private int $framesCompleted = 0;

    /**
     * The last file reported as saved for the current frame.
     */
    private ?string $savedFile = null;

    /**
     * Whether render status lines were reported since the current frame was last saved.
     */
    private bool $renderedSinceSaved = false;

    private float $percent = 0.0;

    /**
     * Signature of the last reported snapshot, to skip lines that do not change the progress.
     */
    private ?string $last = null;

    public function __construct(private readonly ?int $totalFrames = null) {}

    /**
     * Feed a chunk of output and get the progress it reports.
     *
     * @return array<int, RenderProgress>
     */
    public function feed(string $type, string $chunk): array
    {
        $buffer = ($this->buffers[$type] ?? '').$chunk;
        $lines = preg_split('/\r\n|\r|\n/', $buffer);

        if ($lines === false) {
            $this->buffers[$type] = '';

            return [];
        }

        $partial = (string) array_pop($lines);
        $this->buffers[$type] = strlen($partial) > self::MAX_LINE_LENGTH ? '' : $partial;

        return $this->parseLines($lines);
    }

    /**
     * Parse the partial lines still buffered, once the process has exited.
     *
     * @return array<int, RenderProgress>
     */
    public function flush(): array
    {
        $lines = array_values($this->buffers);
        $this->buffers = [];

        return $this->parseLines($lines);
    }

    /**
     * Parse a complete output line: null when it does not change the progress.
     */
    public function parseLine(string $line): ?RenderProgress
    {
        $saved = null;

        if (preg_match('/(?:^|[\s|:])Saved: [\'"](.+?)[\'"]/', $line, $matches) === 1) {
            $saved = $matches[1];
            $this->frameSaved($saved);
        } elseif (preg_match('/(?:^|[\s|:])(?:Video append|Append) frame (-?\d+)(?=\s|$)/', $line, $matches) === 1) {
            // A frame added to a video (renderVideo()): it is done, but no file is saved.
            // Blender 5 may print no status line for it, so it also tells which frame is current.
            $this->frameAppended((int) $matches[1]);
        } elseif (preg_match('/(?:^|[\s|:])Fra:\s*(-?\d+)(?=\s|\||$)/', $line, $matches) === 1) {
            $this->frameStatus((int) $matches[1], $line);
        } else {
            return null;
        }

        $this->percent = $this->computePercent();

        $signature = implode(':', [$this->frame, $this->framesCompleted, $this->samplesDone, $this->samplesTotal, $this->tilesDone, $this->tilesTotal, $this->percent]);

        if ($saved === null && $signature === $this->last) {
            return null;
        }

        $this->last = $signature;

        return new RenderProgress(
            frame: $this->frame,
            totalFrames: $this->totalFrames,
            framesCompleted: $this->framesCompleted,
            samplesDone: $this->samplesDone,
            samplesTotal: $this->samplesTotal,
            tilesDone: $this->tilesDone,
            tilesTotal: $this->tilesTotal,
            percent: $this->percent,
            line: $line,
            savedFile: $saved,
        );
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<int, RenderProgress>
     */
    private function parseLines(array $lines): array
    {
        $reported = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $progress = $this->parseLine($line);

            if ($progress !== null) {
                $reported[] = $progress;
            }
        }

        return $reported;
    }

    private function frameStatus(int $frame, string $line): void
    {
        $this->currentFrame($frame);

        // Cycles: "Sample 64/128" (Blender 3+), EEVEE: "Rendering 3 / 64 samples".
        if (preg_match('/\bSample\s+(\d+)\s*\/\s*(\d+)/', $line, $matches) === 1
            || preg_match('/\bRendering\s+(\d+)\s*\/\s*(\d+)\s+samples\b/', $line, $matches) === 1) {
            [$this->samplesDone, $this->samplesTotal] = self::pair($matches[1], $matches[2]);
        }

        // "Rendered 3/16 Tiles" (Blender 2.x), "Tile 3/16" (Cycles X with tiled rendering).
        if (preg_match('/\bRendered\s+(\d+)\s*\/\s*(\d+)\s+Tiles\b/', $line, $matches) === 1
            || preg_match('/\bTile\s+(\d+)\s*\/\s*(\d+)/', $line, $matches) === 1) {
            [$this->tilesDone, $this->tilesTotal] = self::pair($matches[1], $matches[2]);
        }

        if (preg_match('/\|\s*Finished\s*$/', $line) === 1) {
            $this->finished = true;
        }

        $this->renderedSinceSaved = true;
    }

    /**
     * Make the given frame the current one: when it is a new frame, the previous one
     * is done, even if Blender did not report it as saved.
     */
    private function currentFrame(int $frame): void
    {
        if ($frame === $this->frame) {
            return;
        }

        if ($this->frame !== null && ! $this->closed) {
            $this->framesCompleted++;
        }

        $this->frame = $frame;
        $this->savedFile = null;
        $this->renderedSinceSaved = false;
        $this->samplesDone = $this->samplesTotal = $this->tilesDone = $this->tilesTotal = null;
        $this->finished = $this->closed = false;
    }

    private function frameAppended(int $frame): void
    {
        $this->currentFrame($frame);
        $this->frameSaved(null);
    }

    /**
     * The current frame was saved. Another file saved for the same frame, after new render
     * status lines, counts as one more render of it (e.g. the points of view of `renderViews()`,
     * all rendered on the same frame); other files saved along with the frame do not.
     */
    private function frameSaved(?string $file): void
    {
        $this->finished = true;

        if ($this->frame !== null && (! $this->closed || ($file !== $this->savedFile && $this->renderedSinceSaved))) {
            $this->closed = true;
            $this->framesCompleted++;
        }

        $this->savedFile = $file;
        $this->renderedSinceSaved = false;
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private static function pair(string $done, string $total): array
    {
        $total = (int) $total;

        return $total > 0 ? [min((int) $done, $total), $total] : [null, null];
    }

    /**
     * Progress of the current frame, from 0 to 1.
     */
    private function frameFraction(): float
    {
        if ($this->finished) {
            return 1.0;
        }

        $samples = $this->samplesDone !== null && $this->samplesTotal !== null ? $this->samplesDone / $this->samplesTotal : null;

        if ($this->tilesDone !== null && $this->tilesTotal !== null) {
            return $samples === null
                ? $this->tilesDone / $this->tilesTotal
                : (max($this->tilesDone - 1, 0) + $samples) / $this->tilesTotal;
        }

        return $samples ?? 0.0;
    }

    private function computePercent(): float
    {
        if ($this->totalFrames === null || $this->totalFrames < 1) {
            return round($this->frameFraction() * 100, 2);
        }

        $done = $this->framesCompleted + ($this->closed || $this->frame === null ? 0 : $this->frameFraction());

        // Never go backwards: a frame counted as completed may report a few more status lines.
        return max($this->percent, round(min($done / $this->totalFrames, 1.0) * 100, 2));
    }
}
