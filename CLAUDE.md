# laravel-blender

Laravel package (`maize-tech/laravel-blender`) that runs Blender headless: renders, conversions, inspections, thumbnails and custom Python scripts.

## Workflow

- **At the end of every feature, before opening the pull request, run the `laravel-simplifier` agent** (plugin `laravel@laravel`, enabled in `.claude/settings.json`) on the files changed by the feature. Then run the checks below again: the simplification must not change behaviour.
- One branch and one pull request per feature; merge only when CI is green.
- Never edit `CHANGELOG.md`: it is updated automatically on release by the `update-changelog` workflow.

## Checks

```bash
composer test      # Pest; integration tests run when Blender is available (BLENDER_BINARY)
composer format    # Pint
composer analyse   # PHPStan
```

- PHPStan runs at `level: max`: fix the cause, never add ignores or baseline entries.
- Integration tests use a real Blender binary. In CI they run with `BLENDER_REQUIRED=1`, which turns a missing Blender into a failure.
- CI runs on Linux and Windows, against Blender 4.2 LTS, 4.5 LTS, 5.2 LTS and 5.3: keep paths and assertions portable (`DIRECTORY_SEPARATOR`, `realpath()`).

## Conventions

- PHP 8.5+ and Laravel 13+ only; `declare(strict_types=1)` everywhere except `config/blender.php`, which is published into applications.
- Read configuration and option arrays through `Maize\Blender\Support\ConfigValue`, never with blind casts.
- Every public method of `Maize\Blender\Blender` needs a matching `@method` on the facade (enforced by `tests/FacadeTest.php`).
- Values passed to Blender must never be read as options and never be interpolated into Python code: pass them as script arguments (`--name=value`) or base64 encoded JSON.
- `resources/scripts/*.py` run inside Blender and are licensed under GPL-3.0-or-later (SPDX header in every file); the PHP code is MIT.
