<?php

test('application accessors', function () {
    expect(app()->request())->toBeInstanceOf(\Leaf\Http\Request::class);
    expect(app()->response())->toBeInstanceOf(\Leaf\Http\Response::class);
    expect(app()->headers())->toBeInstanceOf(\Leaf\Http\Headers::class);
});

test('app mode', function () {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';

    app()->setBasePath('/');

    app()->config('test', false);
    app()->config('mode', 'TEST');

    app()->get('/', function () {});

    app()->script('TEST', function () {
        app()->config('test', true);
    });

    app()->run();

    expect(app()->config('mode'))->toBe('TEST');
    expect(app()->config('test'))->toBe(true);
});

test('set 404', function () {
    app()->config('testKey.one', 'ooooo');

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/home';

    app()->set404(function () {
        app()->config('testKey.one', true);
    });

    app()->run();

    expect(app()->config('testKey.one'))->toBe(true);
});

test('set app down', function () {
    app()->config('testKey.three', 1);

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/setAppDown';

    app()->config('app.down', true);

    app()->setDown(function () {
        app()->config('testKey.three', 2);
    });

    app()->post('/setAppDown', function () {
        app()->config('testKey.three', 3);
    });

    app()->run();

    expect(app()->config('testKey.three'))->toBe(2);
    app()->config('app.down', false);
});

test('get route info', function () {
    $routePath = '/getRouteInfo';

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = $routePath;

    app()->get($routePath, function () use ($routePath) {
        $routeData = app()->getRoute();
        expect($routeData['path'])->toBe($routePath);
    });

    app()->run();
});

test('static route dispatch uses the matching route', function () {
    app()->config('testKey.route', null);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/static-route';

    app()->setBasePath('/');

    app()->get('/other-route', function () {
        app()->config('testKey.route', 'other');
    });

    app()->get('/static-route', function () {
        app()->config('testKey.route', 'static');
    });

    app()->run();

    expect(app()->config('testKey.route'))->toBe('static');
});

test('dynamic route dispatch uses the matching route', function () {
    app()->config('testKey.routeParam', null);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/users/42';

    app()->setBasePath('/');

    app()->get('/posts/{id}', function ($id) {
        app()->config('testKey.routeParam', "post-$id");
    });

    app()->get('/users/{id}', function ($id) {
        app()->config('testKey.routeParam', "user-$id");
    });

    app()->run();

    expect(app()->config('testKey.routeParam'))->toBe('user-42');
});

test('static routes win over dynamic routes regardless of registration order', function () {
    app()->config('testKey.routePriority', null);

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/ordered-users/new';

    app()->setBasePath('/');

    app()->get('/ordered-users/{id}', function ($id) {
        app()->config('testKey.routePriority', "dynamic-$id");
    });

    app()->get('/ordered-users/new', function () {
        app()->config('testKey.routePriority', 'static');
    });

    app()->run();

    expect(app()->config('testKey.routePriority'))->toBe('static');
});

test('afterWorkerRequest callbacks run when a worker finishes a request', function () {
    $released = 0;

    \Leaf\App::afterWorkerRequest(function () use (&$released) {
        $released++;
    });

    $endRequest = new ReflectionMethod(\Leaf\App::class, 'endRequest');
    $endRequest->invoke(null);
    $endRequest->invoke(null);

    expect($released)->toBe(2);
});

test('deferred work waits until it is run, then runs once in order', function () {
    $ran = [];

    defer(function () use (&$ran) {
        $ran[] = 'first';
    });

    \Leaf\App::defer(function () use (&$ran) {
        $ran[] = 'second';
    });

    expect($ran)->toBe([]);

    \Leaf\App::runDeferred();
    \Leaf\App::runDeferred();

    expect($ran)->toBe(['first', 'second']);
});

test('one failing deferred callback does not stop the rest', function () {
    $ran = [];
    $log = tempnam(sys_get_temp_dir(), 'leaf-defer');
    $previous = ini_set('error_log', $log);

    defer(function () {
        throw new RuntimeException('mail server is down');
    });

    defer(function () use (&$ran) {
        $ran[] = 'still ran';
    });

    \Leaf\App::runDeferred();

    ini_set('error_log', (string) $previous);

    expect($ran)->toBe(['still ran']);

    unlink($log);
});

test('work deferred from inside deferred work runs in the same pass', function () {
    $ran = [];

    defer(function () use (&$ran) {
        $ran[] = 'outer';

        defer(function () use (&$ran) {
            $ran[] = 'inner';
        });
    });

    \Leaf\App::runDeferred();

    expect($ran)->toBe(['outer', 'inner']);
});

test('a worker runs deferred work when it finishes a request', function () {
    $order = [];

    \Leaf\App::afterWorkerRequest(function () use (&$order) {
        $order[] = 'release';
    });

    defer(function () use (&$order) {
        $order[] = 'deferred';
    });

    $endRequest = new ReflectionMethod(\Leaf\App::class, 'endRequest');
    $endRequest->invoke(null);

    // an earlier test registered a release too, so look at where the deferred work landed
    $at = array_search('deferred', $order, true);

    expect($at)->not->toBeFalse();
    expect($order[$at - 1])->toBe('release');
    expect($order[$at + 1])->toBe('release');

    $order = [];
    $endRequest->invoke(null);

    expect($order)->not->toContain('deferred');
});

/**
 * Run deferred work and hand back what Leaf wrote to the error log
 */
function deferredLog(): string
{
    $log = tempnam(sys_get_temp_dir(), 'leaf-defer');
    $previous = ini_set('error_log', $log);

    \Leaf\App::runDeferred();

    ini_set('error_log', (string) $previous);

    $written = (string) file_get_contents($log);
    unlink($log);

    return $written;
}

test('a callback that keeps deferring itself is stopped', function () {
    $ran = 0;

    $again = function () use (&$ran, &$again) {
        $ran++;

        defer($again);
    };

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/signup?ref=1';

    defer($again);

    $written = deferredLog();

    expect($ran)->toBe(100);
    expect($written)->toContain('POST /signup deferred more than 100 callbacks');
    expect($written)->not->toContain('ref=1');

    // nothing is carried into the next request
    $ran = 0;
    \Leaf\App::runDeferred();

    expect($ran)->toBe(0);
});

test('slow deferred work is logged with the request it came from', function () {
    // same app with a shorter budget, so the test does not have to sleep for seconds
    $impatient = new class () extends \Leaf\App {
        protected const DEFER_BUDGET = 0.05;
    };

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/report';

    defer(function () {
        usleep(120000);
    });

    $log = tempnam(sys_get_temp_dir(), 'leaf-defer');
    $previous = ini_set('error_log', $log);

    $impatient::runDeferred();

    ini_set('error_log', (string) $previous);

    $written = (string) file_get_contents($log);
    unlink($log);

    expect($written)->toContain('deferred work for GET /report took');
    expect($written)->toContain('Move slow work to a queue');
});

test('quick deferred work logs nothing', function () {
    defer(function () {
    });

    expect(deferredLog())->toBe('');
});
