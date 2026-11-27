<?php

declare(strict_types=1);

use Maize\Blender\Exceptions\BlenderException;

arch('it will not use debugging functions')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->each->not->toBeUsed();

arch('exceptions extend the base exception')
    ->expect('Maize\Blender\Exceptions')
    ->toExtend(BlenderException::class)
    ->ignoring(BlenderException::class);
