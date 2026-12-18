<?php

declare(strict_types=1);

namespace Phenix\Runtime\ErrorHandling;

use Phenix\Tasks\Exceptions\WorkerTaskException;
use Throwable;

use function count;

/** @internal */
class ExceptionContext
{
    private const MAX_CAUSES = 5;

    public static function describe(Throwable $error): array
    {
        if ($error instanceof WorkerTaskException) {
            return $error->origin;
        }

        return [
            'exception' => $error::class,
            'code' => $error->getCode(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ];
    }

    public static function causes(Throwable $error): array
    {
        $causes = [];

        while (count($causes) < self::MAX_CAUSES && ($error = $error->getPrevious()) !== null) {
            $causes[] = self::describe($error);
        }

        return $causes;
    }

    public static function trace(Throwable $error): string
    {
        $lines = [];

        foreach ($error->getTrace() as $index => $frame) {
            $location = isset($frame['file']) ? "{$frame['file']}({$frame['line']})" : '[internal function]';
            $class = $frame['class'] ?? '';
            $type = $frame['type'] ?? '';
            $lines[] = "#{$index} {$location}: {$class}{$type}{$frame['function']}()";
        }

        return implode("\n", $lines);
    }
}
