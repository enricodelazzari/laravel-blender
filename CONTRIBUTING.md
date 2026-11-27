# Contributing

Contributions are welcome and will be fully credited. Please send them as pull requests to the `main` branch.

## Setup

Requirements: PHP 8.5+ and Composer.

```bash
git clone https://github.com/maize-tech/laravel-blender.git
cd laravel-blender
composer install
```

## Tests

```bash
vendor/bin/pest
```

Integration tests run the real Blender binary and are skipped when Blender is not available.
To run them, install Blender (4.2 or later) and point `BLENDER_BINARY` to it:

```bash
BLENDER_BINARY=/opt/blender/blender vendor/bin/pest tests/IntegrationTest.php
```

CI runs them against several Blender versions (see `.github/workflows/run-tests.yml`).

## Code style

The project uses [Laravel Pint](https://laravel.com/docs/pint):

```bash
vendor/bin/pint
```

## Pull requests

- Keep each pull request focused on a single change.
- Add or update tests for any behaviour change, and update `README.md` when needed.
- Make sure tests pass and Pint reports no issues before opening the pull request.

## Security

Do not report vulnerabilities in public issues. See the [security policy](.github/SECURITY.md).
