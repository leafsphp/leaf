<?php

declare(strict_types=1);

// In a worker, expired sessions are cleared on a timer instead of by PHP's
// random 1-in-100 scan. This covers the piece that does the clearing.

function runSessionCleanup(): void
{
    $cleanup = new ReflectionMethod(\Leaf\App::class, 'cleanUpSessions');
    $cleanup->invoke(null);
}

function sessionCleanupMarker(): string
{
    return sys_get_temp_dir() . '/leaf-session-cleanup-' . md5(session_save_path() . session_name());
}

beforeEach(function () {
    $this->folder = sys_get_temp_dir() . '/leaf-sessions-' . bin2hex(random_bytes(4));

    mkdir($this->folder);

    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.gc_maxlifetime', '1440');

    session_save_path($this->folder);
    @session_start();

    $this->expired = $this->folder . '/sess_expiredvisitor';
    $this->live = $this->folder . '/sess_livevisitor';

    file_put_contents($this->expired, 'a|i:1;');
    file_put_contents($this->live, 'a|i:1;');
    touch($this->expired, time() - 5000);

    if (is_file(sessionCleanupMarker())) {
        unlink(sessionCleanupMarker());
    }
});

afterEach(function () {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }

    if (is_file(sessionCleanupMarker())) {
        unlink(sessionCleanupMarker());
    }

    array_map('unlink', glob($this->folder . '/*') ?: []);
    rmdir($this->folder);
});

test('cleanup removes expired sessions and keeps live ones', function () {
    runSessionCleanup();

    expect(is_file($this->expired))->toBeFalse();
    expect(is_file($this->live))->toBeTrue();
});

test('cleanup is skipped when another worker has just done it', function () {
    touch(sessionCleanupMarker());

    runSessionCleanup();

    expect(is_file($this->expired))->toBeTrue();
});

test('cleanup runs again once the last one is older than the interval', function () {
    touch(sessionCleanupMarker(), time() - 3600);

    runSessionCleanup();

    expect(is_file($this->expired))->toBeFalse();
});
