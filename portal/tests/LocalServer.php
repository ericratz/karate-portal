<?php

/** PHP's built-in web server, for tests that need real requests or a stand-in for PayPal. */
trait LocalServer
{
    /** @var list<resource> */
    private static array $servers = [];

    /** Serve a folder, or a single router script. Returns the base URL. */
    private static function serve(string $what, array $env = []): string
    {
        $port   = random_int(20000, 40000);
        $target = is_dir($what) ? ['-t', $what] : [$what];
        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", ...$target],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null,
            $env + getenv()
        );
        if ($server) self::$servers[] = $server;
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
        return "http://127.0.0.1:$port";
    }

    private static function stopServers(): void
    {
        foreach (self::$servers as $server) proc_terminate($server);
        self::$servers = [];
    }
}
