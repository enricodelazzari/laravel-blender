<?php

declare(strict_types=1);

namespace Maize\Blender\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Maize\Blender\Blender;
use Maize\Blender\Storage\Workspace;

/**
 * Delete the temporary workspaces left behind by disk operations whose
 * PHP process was killed (e.g. a queue worker hitting its timeout), so
 * that the `finally` block cleaning them up never ran.
 */
final class BlenderPruneCommand extends Command
{
    public $signature = 'blender:prune
        {--hours=24 : Delete workspaces older than this number of hours}
        {--dry-run : List the workspaces that would be deleted without deleting them}';

    public $description = 'Delete leftover temporary directories of Blender disk operations';

    public function handle(Blender $blender, Filesystem $files): int
    {
        $hours = $this->option('hours');

        if (! is_numeric($hours) || (float) $hours < 0) {
            $this->components->error('The --hours option must be a positive number.');

            return self::INVALID;
        }

        $directory = $blender->temporaryDirectory();
        $threshold = time() - (int) round((float) $hours * 3600);
        $dryRun = (bool) $this->option('dry-run');

        $pruned = 0;

        foreach ($this->workspaces($directory) as $workspace) {
            if ((int) filemtime($workspace) > $threshold) {
                continue;
            }

            if ($dryRun) {
                $this->components->twoColumnDetail($workspace, '<fg=yellow>would be deleted</>');
            } else {
                $files->deleteDirectory($workspace);
            }

            $pruned++;
        }

        $this->components->info(sprintf(
            '%s %d temporary %s in [%s].',
            $dryRun ? 'Found' : 'Deleted',
            $pruned,
            $pruned === 1 ? 'workspace' : 'workspaces',
            $directory,
        ));

        return self::SUCCESS;
    }

    /**
     * Only directories named exactly like the ones created by the package are
     * considered, so other files in a shared temporary directory are never touched.
     *
     * @return array<int, string>
     */
    private function workspaces(string $directory): array
    {
        $paths = glob(rtrim($directory, '/\\').DIRECTORY_SEPARATOR.Workspace::PREFIX.'*', GLOB_ONLYDIR) ?: [];

        return array_values(array_filter(
            $paths,
            fn (string $path): bool => preg_match('/^'.preg_quote(Workspace::PREFIX, '/').'[0-9a-f]{20}$/', basename($path)) === 1,
        ));
    }
}
