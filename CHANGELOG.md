# Changelog

All notable changes to `laravel-blender` will be documented in this file.

## 0.1.0 - 2026-11-30

### What's Changed

* Add headless Blender wrapper for Laravel by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/1
* Require PHP 8.5+ and Laravel 13+ by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/2
* Use modern PHP 8.5 syntax by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/3
* Harden command line arguments against option injection by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/6
* Add Blender::fake() testing helper by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/5
* Test against Blender 5.2 LTS and 5.3, add CONTRIBUTING and security policy by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/4
* Add fluent render settings, renderStill() and thumbnails by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/8
* Add Laravel Storage disk integration by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/7
* Align with maize-tech package conventions by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/9
* Restore the CHANGELOG by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/10
* Windows integration tests, facade docblock test, headless GPU docs by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/11
* Pick the EEVEE identifier of the Blender version and cache the detected version by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/12
* Raise PHPStan to the max level by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/13
* License the bundled Blender Python scripts under GPL-3.0-or-later by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/14
* Remove PHP and Laravel versions from the README requirements by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/15
* Enable the laravel-simplifier agent and document the project workflow by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/16
* Limit the number of concurrent Blender processes by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/18
* Simplify the core classes, commands, storage helpers and tests by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/17
* Render progress callbacks and Blender events by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/19
* Simplify PendingBlender, BlenderFake and their tests by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/20
* Remove the empty PHPStan baseline by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/21
* Render animations into video files by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/22
* Override lights, world and materials before rendering by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/23
* Render thumbnails from several points of view in one process by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/24
* Convert several files in a single Blender process by @enricodelazzari in https://github.com/maize-tech/laravel-blender/pull/25

### New Contributors

* @enricodelazzari made their first contribution in https://github.com/maize-tech/laravel-blender/pull/1

**Full Changelog**: https://github.com/maize-tech/laravel-blender/commits/0.1.0
