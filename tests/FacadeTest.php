<?php

declare(strict_types=1);

use Illuminate\Support\Traits\Macroable;
use Maize\Blender\Blender;
use Maize\Blender\Facades\Blender as BlenderFacade;
use Maize\Blender\Testing\BlenderFake;

/**
 * @return array<int, string>
 */
function facadeDocumentedMethods(): array
{
    $docblock = (string) (new ReflectionClass(BlenderFacade::class))->getDocComment();

    // The method name is the identifier right before the first "(" (return types may contain spaces, e.g. array<string, mixed>).
    preg_match_all('/@method\s+static\s+[^(\n]*?(\w+)\(/', $docblock, $matches);

    return $matches[1];
}

it('documents every public Blender method on the facade', function () {
    $macroable = array_map(
        fn (ReflectionMethod $method) => $method->getName(),
        (new ReflectionClass(Macroable::class))->getMethods(),
    );

    $methods = collect((new ReflectionClass(Blender::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $method) => $method->isStatic()
            || $method->isConstructor()
            || str_starts_with($method->getName(), '__')
            || in_array($method->getName(), $macroable, true))
        ->map(fn (ReflectionMethod $method) => $method->getName())
        ->values()
        ->all();

    $missing = array_values(array_diff($methods, facadeDocumentedMethods()));

    expect($missing)->toBe([], 'Missing @method lines in the Blender facade docblock: '.implode(', ', $missing));
});

it('only documents methods that exist on Blender, the fake or the facade', function () {
    $obsolete = array_values(array_filter(
        facadeDocumentedMethods(),
        fn (string $method) => ! method_exists(Blender::class, $method)
            && ! method_exists(BlenderFake::class, $method)
            && ! method_exists(BlenderFacade::class, $method),
    ));

    expect($obsolete)->toBe([], 'Obsolete @method lines in the Blender facade docblock: '.implode(', ', $obsolete));
});
