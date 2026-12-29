<?php

// A worker runtime other than FrankenPHP: it boots the app once with
// LEAF_WORKER set in the environment, then hands each request to Leaf.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$events = [];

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

$booted = app()->run();

$serve = function (string $uri) use (&$events) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);

    ob_start();
    \Leaf\App::handleWorkerRequest();
    $body = ob_get_clean();
    \Leaf\App::finishWorkerRequest();

    return ['body' => $body, 'events' => $events];
};

echo json_encode([
    'worker' => LEAF_WORKER,
    'booted' => $booted,
    'first' => $serve('/hello/ada?q=1'),
    'second' => $serve('/hello/grace'),
    'stopped' => $serve('/stop'),
]);
