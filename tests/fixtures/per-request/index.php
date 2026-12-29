<?php

// Front controller for `php -S`, a SAPI that runs PHP once per request: the
// app must answer normally even when LEAF_WORKER is left in the environment.

require dirname(__DIR__, 3) . '/vendor/autoload.php';

app()->get('/hello/{name}', function ($name) {
    response()->json(['name' => $name, 'worker' => LEAF_WORKER, 'sapi' => PHP_SAPI]);
});

app()->run();
