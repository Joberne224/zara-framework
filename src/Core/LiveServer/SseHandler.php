<?php

declare(strict_types=1);

namespace Zara\Core\LiveServer;

/**
 * Handles the server-side Server-Sent Events connection.
 *
 * Used as the `php -S` router script (via sse-entrypoint.php).
 * All requests to the SSE port are handled here and receive a
 * text/event-stream response.
 */
final class SseHandler
{
    private const POLL_INTERVAL_US    = 200_000; // 200 ms
    private const KEEPALIVE_INTERVAL  = 15;      // seconds
    private const CONNECTION_TIMEOUT  = 300;     // 5 minutes; forces a JavaScript reconnect

    public function __construct(private readonly ChangeSignal $signal) {}

    /**
     * Absolute path to the entrypoint used by LiveServerCommand
     * to start the SSE server through proc_open.
     */
    public static function entrypointPath(): string
    {
        return __DIR__ . '/sse-entrypoint.php';
    }

    public function handle(): never
    {
        $this->sendHeaders();

        $last      = $this->signal->read();
        $startTime = time();
        $lastPing  = time();

        $this->emit('ping', 'connected');

        while (true) {
            if (connection_aborted()) {
                exit;
            }

            if (time() - $startTime >= self::CONNECTION_TIMEOUT) {
                // Force the JavaScript client to reconnect and avoid stale connections.
                $this->emit('ping', 'timeout');
                exit;
            }

            // Clear PHP's file status cache. Otherwise, file_exists() and
            // file_get_contents() may keep returning the first cached result.
            clearstatcache();

            $current = $this->signal->read();

            if ($current !== $last) {
                $this->emit('reload', $this->signal->extractType($current));
                $last = $current;
            }

            if (time() - $lastPing >= self::KEEPALIVE_INTERVAL) {
                $this->emit('ping', 'alive');
                $lastPing = time();
            }

            usleep(self::POLL_INTERVAL_US);
        }
    }

    private function sendHeaders(): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        // The SSE server runs on a different port from the application server.
        header('Access-Control-Allow-Origin: *');

        if (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    private function emit(string $event, string $data): void
    {
        echo "event: {$event}\n";
        echo "data: {$data}\n\n";

        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
}