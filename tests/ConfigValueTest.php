<?php

declare(strict_types=1);

use Maize\Blender\Exceptions\InvalidConfiguration;
use Maize\Blender\Facades\Blender;
use Maize\Blender\Support\ConfigValue;

it('reads typed values, accepting the strings produced by env()', function () {
    $config = [
        'binary' => '/opt/blender',
        'empty' => '',
        'timeout' => '600',
        'threads' => 8,
        'enabled' => 'true',
        'disabled' => '0',
        'flag' => false,
    ];

    expect(ConfigValue::string($config, 'binary', 'blender'))->toBe('/opt/blender')
        ->and(ConfigValue::string($config, 'empty', 'blender'))->toBe('blender')
        ->and(ConfigValue::string($config, 'missing', 'blender'))->toBe('blender')
        ->and(ConfigValue::nullableInt($config, 'timeout'))->toBe(600)
        ->and(ConfigValue::nullableInt($config, 'threads'))->toBe(8)
        ->and(ConfigValue::nullableInt($config, 'empty'))->toBeNull()
        ->and(ConfigValue::int($config, 'missing', 16))->toBe(16)
        ->and(ConfigValue::bool($config, 'enabled', false))->toBeTrue()
        ->and(ConfigValue::bool($config, 'disabled', true))->toBeFalse()
        ->and(ConfigValue::bool($config, 'flag', true))->toBeFalse()
        ->and(ConfigValue::nullableBool($config, 'missing'))->toBeNull();
});

it('rejects values of the wrong type', function (array $config, Closure $read) {
    $read($config);
})->with([
    'string' => [['binary' => ['blender']], fn (array $config) => ConfigValue::string($config, 'binary', 'blender')],
    'int' => [['timeout' => '10 minutes'], fn (array $config) => ConfigValue::nullableInt($config, 'timeout')],
    'bool' => [['flag' => 'maybe'], fn (array $config) => ConfigValue::nullableBool($config, 'flag')],
    'environment' => [['environment' => 'OCIO=/config.ocio'], fn (array $config) => ConfigValue::environment($config, 'environment')],
    'environment variable' => [['environment' => ['OCIO' => ['a']]], fn (array $config) => ConfigValue::environment($config, 'environment')],
])->throws(InvalidConfiguration::class);

it('reads environment variables', function () {
    expect(ConfigValue::environment(['environment' => ['OCIO' => '/config.ocio', 'PORT' => 8080, 'UNSET' => false]], 'environment'))
        ->toBe(['OCIO' => '/config.ocio', 'PORT' => '8080', 'UNSET' => false])
        ->and(ConfigValue::environment([], 'environment'))->toBe([]);
});

it('keeps only string keys', function () {
    expect(ConfigValue::stringKeyed(['binary' => 'blender', 0 => 'x']))->toBe(['binary' => 'blender'])
        ->and(ConfigValue::stringKeyed(null))->toBe([]);
});

it('reports misconfigured options with a clear message', function () {
    config()->set('blender.timeout', 'ten minutes');

    Blender::make();
})->throws(InvalidConfiguration::class, 'The Blender option [timeout] must be an integer or null, string given.');

it('keeps falsy thumbnail options', function () {
    $command = Blender::thumbnailing('/in/chair.glb', '/out/chair.jpg', options: ['denoise' => false, 'quality' => 0])->toArray();

    expect(generatedStep($command, 'apply_render_settings'))
        ->toHaveKey('denoise', false)
        ->toHaveKey('quality', 0);
});
