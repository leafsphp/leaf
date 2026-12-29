<?php

// Stands in for FrankenPHP's worker mode: frankenphp_handle_request() fills
// the superglobals with the next queued request, runs the handler and says
// whether more requests are coming, like the real function.

$queue = ['/hello/ada?q=1', '/hello/grace', '/stop'];
$served = [];
$events = [];

function frankenphp_handle_request(callable $handler): bool
{
    global $queue, $served;

    $uri = array_shift($queue);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);

    ob_start();
    $handler();
    $served[] = ob_get_clean();

    return $queue !== [];
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

app()->get('/hello/{name}', function ($name) {
    $count = (int) (app()->config('worker.seen') ?? 0) + 1;
    app()->config('worker.seen', $count);

    response()->json(['name' => $name, 'query' => request()->get('q'), 'seen' => $count]);
});

app()->get('/stop', function () {
    response()->exit('stopped', 409);
});

app()->onWorkerRequest(function () use (&$events) {
    $events[] = 'reset';
});

app()->afterWorkerRequest(function () use (&$events) {
    $events[] = 'release';
});

$returned = app()->run();

echo json_encode([
    'worker' => LEAF_WORKER,
    'returned' => $returned,
    'served' => $served,
    'left' => $queue,
    'events' => $events,
]);
