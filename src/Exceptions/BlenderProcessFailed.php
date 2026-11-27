<?php

declare(strict_types=1);

namespace Maize\Blender\Exceptions;

use Maize\Blender\BlenderResult;

final class BlenderProcessFailed extends BlenderException
{
    public function __construct(public readonly BlenderResult $result)
    {
        $errors = $result->errors();

        $message = sprintf(
            'The Blender process `%s` failed with exit code %s.',
            $result->command(),
            $result->exitCode() ?? 'unknown',
        );

        if ($errors !== []) {
            $message .= PHP_EOL.PHP_EOL.implode(PHP_EOL, $errors);
        } elseif (($tail = trim($result->errorOutput())) !== '') {
            $message .= PHP_EOL.PHP_EOL.$tail;
        }

        parent::__construct($message, (int) $result->exitCode());
    }
}
