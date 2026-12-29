<?php

declare(strict_types=1);

namespace Leaf;

/**
 * Leaf PHP Framework
 * --------
 * The easiest way to build simple but powerful apps and APIs quickly.
 *
 * @author Michael Darko <mickdd22@gmail.com>
 * @copyright 2019-2026 Michael Darko
 * @link https://leafphp.dev
 * @license MIT
 * @package Leaf
 */
class App extends Router
{
    /**
     * Callable to be invoked on application error
     * @var \Leaf\Crash\Handler|null
     */
    protected static $errorHandler = null;

    /********************************************************************************
     * Instantiation and Configuration
     *******************************************************************************/

    /**
     * Constructor
     * @param array $userSettings Associative array of application settings
     */
    public function __construct(array $userSettings = [])
    {
        $this->setupErrorHandler();
        $this->loadConfig($userSettings);

        $scripts = Config::getStatic('scripts');

        if (!empty($scripts)) {
            foreach ($scripts as $script) {
                \call_user_func($script, $this);
            }

            $this->loadConfig();
        }
    }

    protected function loadConfig(array $userSettings = [])
    {
        if (!empty($userSettings)) {
            Config::set(array_merge($userSettings, [
                'mode' => _env('APP_ENV', $userSettings['mode'] ?? Config::getStatic('mode')),
            ]));
        }

        $this->setupDefaultContainer();
        $this->syncCrashContext();
    }

    /**
     * Keep the crash engine in step with app config: debug mode decides
     * the crash page vs the production page, and every report carries
     * the request + app context without any user setup.
     */
    protected function syncCrashContext()
    {
        if (!(static::$errorHandler instanceof \Leaf\Crash\Handler)) {
            return;
        }

        static::$errorHandler->debug(Anchor::toBool(Config::getStatic('debug')) ?? true);

        $context = [
            'appRoot' => getcwd(),
            'app' => [
                'env' => Config::getStatic('mode'),
                'leaf' => defined('static::VERSION') ? static::VERSION : 'v5',
            ],
        ];

        if (isset($_SERVER['REQUEST_METHOD'])) {
            $context['request'] = [
                'method' => $_SERVER['REQUEST_METHOD'],
                'url' => ($_SERVER['REQUEST_URI'] ?? '/'),
            ];
        }

        crash()->context($context);
    }

    protected function setupErrorHandler()
    {
        // registering once keeps custom handlers intact and the handler stack balanced
        if (static::$errorHandler !== null) {
            return;
        }

        static::$errorHandler = new \Leaf\Crash\Handler(crash());
        static::$errorHandler->register();
    }

    /**
     * Set a custom error screen.
     * @param $handler The function to be executed
     */
    public function setErrorHandler($handler)
    {
        if (Anchor::toBool(Config::getStatic('debug')) === false) {
            static::$errorHandler->renderWith(function ($report) use ($handler) {
                ob_start();
                $handler($report);

                return ob_get_clean();
            });
        }
    }

    /**
     * This method adds a method to the global leaf instance
     * Register a method and use it globally on the Leaf Object
     */
    public function register($name, $value)
    {
        Config::singleton($name, $value);
    }

    /**
     * Check if a dependency exists in the container
     * @param string $name The name of the registered dependency
     */
    public function has(string $name): bool
    {
        return Config::has($name);
    }

    private function setupDefaultContainer()
    {
        $mode = _env('APP_ENV', Config::getStatic('mode') ?: 'development');
        Config::set('mode', $mode);

        if (Config::getStatic('debug') === null) {
            Config::set('debug', $mode !== 'production');
        }

        $sessionCookie = Config::getStatic('session.cookie') ?? [];

        if (($sessionCookie['secure'] ?? null) === null) {
            $sessionCookie['secure'] = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            Config::set('session.cookie', $sessionCookie);
        }

        Config::singleton('request', function () {
            return new Http\Request();
        });

        Config::singleton('response', function () {
            return new Http\Response();
        });

        Config::singleton('headers', function () {
            return new Http\Headers();
        });

        Config::singleton('app', function () {
            return $this;
        });
    }

    public function __get($name)
    {
        return Config::get($name);
    }

    public function __set($name, $value)
    {
        Config::set($name, $value);
    }

    public function __isset($name)
    {
        return Config::has($name);
    }

    public function __unset($name)
    {
        Config::remove($name);
    }

    public function __call($method, $args)
    {
        $view = Config::view($method);

        if ($view !== null) {
            return $view;
        }

        throw new \BadMethodCallException(
            "Call to undefined method Leaf\\App::$method(). If you're trying to use a view engine, attach it with attachView() first."
        );
    }

    /**
     * Configure Leaf Settings
     *
     * This method defines application settings and acts as a setter and a getter.
     *
     * If only one argument is specified and that argument is a string, the value
     * of the setting identified by the first argument will be returned, or NULL if
     * that setting does not exist.
     *
     * If only one argument is specified and that argument is an associative array,
     * the array will be merged into the existing application settings.
     *
     * If two arguments are provided, the first argument is the name of the setting
     * to be created or updated, and the second argument is the setting value.
     *
     * @param  string|array $name  If a string, the name of the setting to set or retrieve. Else an associated array of setting names and values
     * @param  mixed $value If name is a string, the value of the setting identified by $name
     * @return mixed The value of a setting if only one argument is a string
     */
    public function config($name, $value = null)
    {
        if ($value === null && \is_string($name)) {
            return Config::get($name);
        }

        Config::set($name, $value);
        $this->loadConfig();
        $this->setupErrorHandler();
    }

    /**
     * Run code that can change the behaviour of Leaf
     * *Usually used by library creators*
     */
    public function attach(callable $code)
    {
        \call_user_func($code, $this, Config::get());
        $this->loadConfig();
        $this->setupErrorHandler();
    }

    /**
     * Attach a view engine to Leaf
     * @param mixed $view The view engine to attach
     */
    public function attachView($view, $name = null)
    {
        Config::attachView($view, $name);
    }

    /**
     * Evade CORS errors
     * @param $options Config for cors
     */
    public function cors($options = [])
    {
        if (\class_exists('Leaf\Http\Cors')) {
            // a worker runs this once, at boot, where there is no request to
            // answer: the headers have to be set again on every request instead
            if (\defined('LEAF_WORKER') && \LEAF_WORKER) {
                static::onWorkerRequest(function () use ($options) {
                    Http\Cors::config($options);
                });

                return;
            }

            Http\Cors::config($options);
        } else {
            \trigger_error('Cors module not found! Run `leaf install cors` or `composer require leafs/cors` to install the CORS module. This is required to configure CORS.');
        }
    }

    /**
     * Tune vite to work without Leaf MVC
     */
    public function vite(
        $options = [
            'assets' => '',
            'build' => '',
            'hotFile' => 'hot',
        ]
    ) {
        if (class_exists('Leaf\Vite')) {
            \Leaf\Vite::config('assets', $options['assets']);
            \Leaf\Vite::config('build', $options['build']);
            \Leaf\Vite::config('hotFile', $options['hotFile']);
        }
    }

    /**
     * Add CSRF protection to your app
     *
     * @param array $options Config for csrf
     */
    public function csrf($options = [])
    {
        if (!\class_exists('Leaf\Anchor\CSRF')) {
            \trigger_error('CSRF module not found! Run `leaf install csrf` or `composer require leafs/csrf` to install the CSRF module. This is required to configure CSRF.');
        }

        Config::set('session', true);

        // a worker runs this once, at boot, where there is no visitor and no
        // session: each request has to start its own session and token instead
        if (\defined('LEAF_WORKER') && \LEAF_WORKER) {
            Anchor\CSRF::config($options);

            $this->use(function () {
                Anchor\CSRF::init();
                Anchor\CSRF::validate();
            });

            return;
        }

        if (!Anchor\CSRF::token()) {
            Anchor\CSRF::config($options);
            Anchor\CSRF::init();
        }

        $this->use(function () {
            Anchor\CSRF::validate();
        });
    }

    /********************************************************************************
     * Logging
     *******************************************************************************/

    /**
     * Get application log
     *
     * @return \Leaf\Log|null|void
     */
    public function logger()
    {
        if (!$this->log) {
            \trigger_error('You need to enable logging to use this feature! Set log.enabled to true and install the logger module');
        }

        return $this->log;
    }

    /********************************************************************************
     * Application Accessors
     *******************************************************************************/

    /**
     * Get the Request Headers
     */
    public function headers(): Http\Headers
    {
        return $this->headers;
    }

    /**
     * Get the Request object
     */
    public function request(): Http\Request
    {
        return $this->request;
    }

    /**
     * Get the Response object
     */
    public function response(): Http\Response
    {
        return $this->response;
    }

    /********************************************************************************
     * Helper Methods
     *******************************************************************************/

    /**
     * Get the absolute path to this Leaf application's root directory
     *
     * This method returns the absolute path to the Leaf application's
     * directory. If the Leaf application is installed in a public-accessible
     * sub-directory, the sub-directory path will be included. This method
     * will always return an absolute path WITH a trailing slash.
     *
     * @return string
     */
    public function root()
    {
        return \rtrim($_SERVER['DOCUMENT_ROOT'], '/') . \rtrim($this->request->getScriptName(), '/') . '/';
    }

    /**
     * Halt
     *
     * Stop the application and immediately send the response with a
     * specific status and body to the HTTP client. This may send any
     * type of response: info, success, redirect, client error, or server error.
     *
     * @param int $status The HTTP response status
     * @param string $message The HTTP response body
     */
    public static function halt($status, $message = '')
    {
        if (\ob_get_level() !== 0) {
            \ob_clean();
        }

        Http\Headers::resetStatus($status);
        response()->exit($message, $status);
    }

    /********************************************************************************
     * Env, router and server
     *******************************************************************************/

    /**
     * Create mode-specific code
     *
     * @param string $mode The mode to run code in
     * @param callable $callback The code to run in selected mode.
     */
    public static function script($mode, $callback)
    {
        static::hook('router.before', function () use ($mode, $callback) {
            $appMode = Config::getStatic('mode') ?? 'development';

            if ($mode === $appMode) {
                return $callback();
            }
        });
    }

    /**
     * Run mode-specific code. Unlike script, this runs immediately.
     *
     * @param string $mode The mode to run code in
     * @param callable $callback The code to run in selected mode.
     */
    public static function environment($mode, $callback)
    {
        $appMode = Config::getStatic('mode') ?? 'development';

        if ($mode === $appMode) {
            return $callback();
        }
    }

    /**
     * @inheritdoc
     */
    public static function run(?callable $callback = null)
    {
        // Under a worker runtime (Eien, FrankenPHP worker mode) the app boots once
        // and this call becomes the request loop. App code stays the same.
        if (!static::$serving && \defined('LEAF_WORKER') && \LEAF_WORKER) {
            return static::serve($callback);
        }

        return parent::run($callback);
    }

    /********************************************************************************
     * Worker mode
     *******************************************************************************/

    /**
     * True once run() has turned into a worker's request loop
     * @var bool
     */
    protected static $serving = false;

    /**
     * Callbacks that clear per-request state before a worker takes its next request
     * @var callable[]
     */
    protected static $requestResets = [];

    /**
     * Callbacks that release what a request was holding once a worker has served it
     * @var callable[]
     */
    protected static $requestReleases = [];

    /**
     * Seconds between clear-outs of expired sessions in a worker
     */
    protected const SESSION_CLEANUP_EVERY = 300;

    /**
     * When this worker should next look at clearing expired sessions. 0 leaves it to PHP.
     * @var int
     */
    protected static $sessionCleanup = 0;

    /**
     * Run code before every request a worker serves.
     *
     * A worker keeps objects alive between requests, so anything a module
     * remembers about one request (the signed-in user, validation errors)
     * has to be cleared before the next. Modules register that cleanup
     * here. Outside worker mode the callback is never called.
     *
     * @param callable $reset Clears whatever the previous request left behind
     */
    public static function onWorkerRequest(callable $reset): void
    {
        static::$requestResets[] = $reset;
    }

    /**
     * Run code as soon as a worker finishes a request.
     *
     * For anything a request must not keep holding once it is over, like
     * an open database transaction and the locks that come with it.
     * onWorkerRequest() would only release those when the next request
     * arrives. Outside worker mode the callback is never called.
     *
     * @param callable $release Lets go of whatever the finished request held
     */
    public static function afterWorkerRequest(callable $release): void
    {
        static::$requestReleases[] = $release;
    }

    /**
     * Work to do once the current request has been answered
     * @var callable[]
     */
    protected static $deferred = [];

    /**
     * True once a classic request has been told to run deferred work as it ends
     * @var bool
     */
    protected static $deferRegistered = false;

    /**
     * The most deferred callbacks one request may run. Deferred work can defer
     * more work, and this is what stops a callback that keeps adding itself.
     */
    protected const DEFER_LIMIT = 100;

    /**
     * Seconds of deferred work per request before Leaf logs a warning. The
     * process serving the request cannot take another one in that time.
     */
    protected const DEFER_BUDGET = 2.0;

    /**
     * The request the waiting deferred work belongs to, for log messages
     * @var string
     */
    protected static $deferredFor = '';

    /**
     * Run code after the response has been sent.
     *
     * For work the visitor should not wait for, like sending an email or
     * writing to a log service. On Eien and on PHP-FPM the visitor has the
     * full response before the callback starts. On PHP's built-in server the
     * callback still runs last, but the connection stays open until it is done.
     *
     * An exception in one callback is reported and the rest still run.
     *
     * @param callable $work What to do once the response is out
     */
    public static function defer(callable $work): void
    {
        if (empty(static::$deferred)) {
            static::$deferredFor = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . (\strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/');
        }

        static::$deferred[] = $work;

        // a worker runs these itself after every request it serves
        if (static::$serving || static::$deferRegistered) {
            return;
        }

        static::$deferRegistered = true;

        \register_shutdown_function(static function () {
            if (empty(static::$deferred)) {
                return;
            }

            // free the visitor's session so their next request is not held up
            if (\session_status() === \PHP_SESSION_ACTIVE) {
                \session_write_close();
            }

            // hand the response over now where the server lets us
            if (\function_exists('fastcgi_finish_request')) {
                \fastcgi_finish_request();
            } elseif (\function_exists('litespeed_finish_request')) {
                \litespeed_finish_request();
            }

            static::runDeferred();
        });
    }

    /**
     * Run and clear the deferred work for the request that just ended
     * @internal
     */
    public static function runDeferred(): void
    {
        $ran = 0;
        $startedAt = \microtime(true);

        // work deferred from inside a deferred callback joins the same run
        while ($work = \array_shift(static::$deferred)) {
            if ($ran >= static::DEFER_LIMIT) {
                $dropped = \count(static::$deferred) + 1;
                static::$deferred = [];

                \error_log('Leaf: ' . static::$deferredFor . ' deferred more than ' . static::DEFER_LIMIT . " callbacks. $dropped were dropped. Use a queue for work of this size.");

                break;
            }

            $ran++;

            try {
                $work();
            } catch (Http\Halt $halt) {
                // the response is long gone: nothing left to end
            } catch (\Throwable $throwable) {
                if (\function_exists('crash')) {
                    crash()->capture($throwable, ['level' => 'error']);
                } else {
                    \error_log('Leaf: deferred work failed: ' . $throwable->getMessage() . ' in ' . $throwable->getFile() . ':' . $throwable->getLine());
                }
            }
        }

        $seconds = \microtime(true) - $startedAt;

        if ($ran && $seconds > static::DEFER_BUDGET) {
            \error_log(\sprintf(
                'Leaf: deferred work for %s took %.1fs. Nothing else is served by this process in that time. Move slow work to a queue.',
                static::$deferredFor,
                $seconds
            ));
        }
    }

    /**
     * Serve requests from memory until the runtime asks this worker to stop.
     * Routes, middleware, config and loaded classes survive between requests;
     * anything tied to a single request is rebuilt in beginRequest().
     *
     * On FrankenPHP this is the request loop. A runtime that hands requests to
     * PHP itself boots the app the same way, gets control back here, and then
     * calls handleWorkerRequest() and finishWorkerRequest() for each request.
     */
    protected static function serve(?callable $callback = null)
    {
        static::$serving = true;

        // lets response()->exit() and redirect() end the request without ending the worker
        Config::set('worker', true);

        // register once, or it would stack up on every request
        if (\is_callable($callback)) {
            static::hook('router.after', $callback);
        }

        \ignore_user_abort(true);

        // PHP clears expired sessions on a random 1 in 100 requests, while that visitor
        // waits for a scan of every session. A worker does it on a timer instead, once
        // the response is out. Left alone if the app has turned PHP's own cleanup off.
        if ((int) \ini_get('session.gc_probability') > 0) {
            static::$sessionCleanup = \time() + static::SESSION_CLEANUP_EVERY;
        }

        if (!\function_exists('frankenphp_handle_request')) {
            return true;
        }

        $handler = static function () {
            static::handleWorkerRequest();
        };

        $maxRequests = (int) ($_SERVER['MAX_REQUESTS'] ?? 0);

        for ($handled = 0; !$maxRequests || $handled < $maxRequests; $handled++) {
            $keepRunning = \frankenphp_handle_request($handler);

            static::finishWorkerRequest();

            if (!$keepRunning) {
                break;
            }
        }

        return true;
    }

    /**
     * Serve the request in the superglobals from a booted worker.
     *
     * For runtimes that hand each request to PHP themselves: boot the app
     * once with LEAF_WORKER set (its app()->run() returns at boot), then call
     * this for every request and finishWorkerRequest() once it is answered.
     */
    public static function handleWorkerRequest(): void
    {
        try {
            // inside the try: a reset may end the request itself, like CORS on a preflight
            static::beginRequest();

            parent::run();
        } catch (Http\Halt $halt) {
            // exit() or redirect(): the response is complete, move on
        } catch (\Throwable $throwable) {
            // an uncaught throwable would kill the worker and force a full reboot
            if (!(static::$errorHandler instanceof \Leaf\Crash\Handler)) {
                throw $throwable;
            }

            static::$errorHandler->handle($throwable);
        }

        // PHP can only do this while the request's session is still open
        if (static::$sessionCleanup && \time() >= static::$sessionCleanup && \session_status() === \PHP_SESSION_ACTIVE) {
            static::cleanUpSessions();
        }
    }

    /**
     * Release what the request held and run its deferred work. Call it once
     * the response is out, after handleWorkerRequest().
     */
    public static function finishWorkerRequest(): void
    {
        static::endRequest();
    }

    /**
     * Give the incoming request its own request, response and headers objects
     */
    protected static function beginRequest()
    {
        Config::singleton('request', function () {
            return new Http\Request();
        });

        Config::singleton('response', function () {
            return new Http\Response();
        });

        Config::singleton('headers', function () {
            return new Http\Headers();
        });

        // a crash report should tell the story of this request, not the last one
        if (\function_exists('crash')) {
            crash()->breadcrumbs()->clear();
            crash()->context([
                'request' => [
                    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
                    'url' => $_SERVER['REQUEST_URI'] ?? '/',
                ],
            ]);
        }

        if (static::$sessionCleanup) {
            \ini_set('session.gc_probability', '0');
        }

        foreach (static::$requestResets as $reset) {
            $reset();
        }
    }

    /**
     * Release whatever the finished request was holding
     */
    protected static function endRequest()
    {
        if (\session_status() === \PHP_SESSION_ACTIVE) {
            \session_write_close();
        }

        foreach (static::$requestReleases as $release) {
            $release();
        }

        if (empty(static::$deferred)) {
            return;
        }

        // the response is out, so this is where deferred work belongs. It starts
        // clean (the releases above) and is cleaned up after like a request is.
        static::runDeferred();

        foreach (static::$requestReleases as $release) {
            $release();
        }
    }

    /**
     * Clear expired sessions, at most once per interval across all workers
     */
    protected static function cleanUpSessions()
    {
        static::$sessionCleanup = \time() + static::SESSION_CLEANUP_EVERY;

        // workers share this file, so only the first one to get here does the work
        $marker = \sys_get_temp_dir() . '/leaf-session-cleanup-' . \md5(\session_save_path() . \session_name());

        if (\is_file($marker) && \filemtime($marker) > \time() - static::SESSION_CLEANUP_EVERY) {
            return;
        }

        \touch($marker);

        // the visitor has their response: don't make them wait for the scan
        if (\function_exists('frankenphp_finish_request')) {
            \frankenphp_finish_request();
        }

        \session_gc();
    }
}
