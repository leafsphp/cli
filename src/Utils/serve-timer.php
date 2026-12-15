<?php

// Loaded ahead of the app by `leaf serve` on PHP's built-in server, which
// reports no request time of its own. Tells the CLI how long each request took.
register_shutdown_function(static function () {
    $took = microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    $stderr = @fopen('php://stderr', 'w');

    if ($stderr) {
        fwrite($stderr, "leaf-serve-took $took\n");
        fclose($stderr);
    }
});
