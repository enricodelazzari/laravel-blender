<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Blender binary
    |--------------------------------------------------------------------------
    |
    | Absolute path (or command name available in $PATH) of the Blender
    | executable. On macOS this is usually
    | /Applications/Blender.app/Contents/MacOS/Blender
    |
    */

    'binary' => env('BLENDER_BINARY', 'blender'),

    /*
    |--------------------------------------------------------------------------
    | Timeout
    |--------------------------------------------------------------------------
    |
    | Maximum number of seconds a Blender process is allowed to run.
    | Renders can take a long time: set it to null to disable the timeout.
    |
    */

    'timeout' => env('BLENDER_TIMEOUT', 600),

    /*
    |--------------------------------------------------------------------------
    | Threads
    |--------------------------------------------------------------------------
    |
    | Number of threads used by Blender. Null (or 0) lets Blender use all
    | the available cores.
    |
    */

    'threads' => env('BLENDER_THREADS'),

    /*
    |--------------------------------------------------------------------------
    | Factory startup
    |--------------------------------------------------------------------------
    |
    | When enabled Blender ignores the user preferences and the startup
    | file of the machine, which makes every run reproducible.
    |
    */

    'factory_startup' => env('BLENDER_FACTORY_STARTUP', true),

    /*
    |--------------------------------------------------------------------------
    | Auto-execution of embedded scripts
    |--------------------------------------------------------------------------
    |
    | .blend files can embed Python scripts (drivers, registered text blocks)
    | that run automatically on load. Keep this disabled whenever you process
    | files uploaded by your users.
    |
    */

    'allow_autoexec' => env('BLENDER_ALLOW_AUTOEXEC', false),

    /*
    |--------------------------------------------------------------------------
    | Temporary directory
    |--------------------------------------------------------------------------
    |
    | Base directory where files of a filesystem disk are downloaded (and
    | where Blender writes its outputs before they are uploaded) when using
    | Blender::disk(). Every operation uses its own unique subdirectory,
    | deleted when the operation ends. Null uses the system temp directory.
    |
    */

    'temporary_directory' => env('BLENDER_TEMPORARY_DIRECTORY', storage_path('app/blender-tmp')),

    /*
    |--------------------------------------------------------------------------
    | Concurrency
    |--------------------------------------------------------------------------
    |
    | Every Blender process can use several GB of memory and all the cores.
    | Set a limit to cap the number of processes running at the same time,
    | across every queue worker, web server and machine sharing the lock store
    | (null means no limit, the cache is then never used).
    |
    | - store: cache store holding the slots, it must support atomic locks:
    |   redis, memcached, database, dynamodb or file (single machine only);
    |   array works within a single PHP process only. Null uses the default store.
    | - wait: seconds to wait for a free slot before a ConcurrencyLimitReached
    |   exception is thrown.
    | - lock_ttl: seconds after which a slot is freed even if its process never
    |   released it (e.g. a killed worker). Null uses the process timeout plus 60
    |   seconds, or one day when the process has no timeout.
    |
    */

    'concurrency' => [
        'limit' => env('BLENDER_MAX_PROCESSES'),
        'store' => env('BLENDER_LOCK_STORE'),
        'wait' => env('BLENDER_CONCURRENCY_WAIT', 600),
        'lock_ttl' => env('BLENDER_LOCK_TTL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Environment variables
    |--------------------------------------------------------------------------
    |
    | Additional environment variables passed to every Blender process.
    |
    */

    'environment' => [
        // 'BLENDER_USER_SCRIPTS' => storage_path('blender/scripts'),
    ],

];
