<?php

declare(strict_types=1);

/**
 * Small file-backed limiter for authentication guesses. Runtime files contain
 * only hashed keys and timestamps, never usernames, IP addresses, or passwords.
 */
final class AuthThrottle
{
    private const WINDOW_SECONDS = 900;
    private const BLOCK_SECONDS = 900;
    private const USER_LIMIT = 5;
    private const IP_LIMIT = 30;
    private const MAXIMUM_STATE_BYTES = 16384;

    public function __construct(private ?string $directory = null)
    {
        $this->directory ??= dirname(__DIR__) . '/storage/auth-throttle';
    }

    public function loginRetryAfter(string $username): int
    {
        return max(
            $this->retryAfter($this->userKey('login', $username)),
            $this->retryAfter($this->ipKey())
        );
    }

    public function passwordRetryAfter(string $userId): int
    {
        return max(
            $this->retryAfter($this->userKey('password', $userId)),
            $this->retryAfter($this->ipKey())
        );
    }

    public function recordLoginFailure(string $username): void
    {
        $this->recordFailure($this->userKey('login', $username), self::USER_LIMIT);
        $this->recordFailure($this->ipKey(), self::IP_LIMIT);
    }

    public function recordPasswordFailure(string $userId): void
    {
        $this->recordFailure($this->userKey('password', $userId), self::USER_LIMIT);
        $this->recordFailure($this->ipKey(), self::IP_LIMIT);
    }

    public function recordLoginSuccess(string $username): void
    {
        $this->clear($this->userKey('login', $username));
    }

    public function recordPasswordSuccess(string $userId): void
    {
        $this->clear($this->userKey('password', $userId));
    }

    private function userKey(string $action, string $identifier): string
    {
        return $action . '-user:' . strtolower(trim($identifier)) . "\0" . $this->clientIp();
    }

    private function ipKey(): string
    {
        return 'auth-ip:' . $this->clientIp();
    }

    private function clientIp(): string
    {
        // Forwarded headers are intentionally untrusted until a trusted proxy is configured.
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';

        return is_string($ip) && $ip !== '' ? $ip : 'unknown';
    }

    private function retryAfter(string $key): int
    {
        $now = time();
        $state = $this->readState($this->path($key));
        $blockedUntil = $state['blockedUntil'];

        return $blockedUntil > $now ? $blockedUntil - $now : 0;
    }

    private function recordFailure(string $key, int $limit): void
    {
        $this->ensureDirectory();
        $path = $this->path($key);
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Authentication throttle storage cannot be opened.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Authentication throttle storage cannot be locked.');
            }

            $state = $this->readHandle($handle);
            $now = time();
            $state = $this->activeState($state, $now);
            $state['failures'][] = $now;

            if (count($state['failures']) >= $limit) {
                $state['blockedUntil'] = $now + self::BLOCK_SECONDS;
            }

            $this->writeState($handle, $state);
        } finally {
            fclose($handle);
        }
    }

    private function clear(string $key): void
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return;
        }

        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Authentication throttle storage cannot be opened.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Authentication throttle storage cannot be locked.');
            }

            $this->writeState($handle, ['failures' => [], 'blockedUntil' => 0]);
        } finally {
            fclose($handle);
        }
    }

    /** @return array{failures: array<int, int>, blockedUntil: int} */
    private function readState(string $path): array
    {
        if (!is_file($path)) {
            return ['failures' => [], 'blockedUntil' => 0];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Authentication throttle storage cannot be read.');
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException('Authentication throttle storage cannot be locked.');
            }

            return $this->readHandle($handle);
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle
     *  @return array{failures: array<int, int>, blockedUntil: int}
     */
    private function readHandle($handle): array
    {
        $raw = stream_get_contents($handle, self::MAXIMUM_STATE_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAXIMUM_STATE_BYTES) {
            throw new RuntimeException('Authentication throttle state is invalid.');
        }
        if (trim($raw) === '') {
            return ['failures' => [], 'blockedUntil' => 0];
        }

        try {
            $state = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Authentication throttle state is invalid.', 0, $exception);
        }

        if (
            !is_array($state)
            || !isset($state['failures'], $state['blockedUntil'])
            || !is_array($state['failures'])
            || !is_int($state['blockedUntil'])
        ) {
            throw new RuntimeException('Authentication throttle state is invalid.');
        }

        foreach ($state['failures'] as $failure) {
            if (!is_int($failure)) {
                throw new RuntimeException('Authentication throttle state is invalid.');
            }
        }

        return $this->activeState($state, time());
    }

    /** @param array{failures: array<int, int>, blockedUntil: int} $state
     *  @return array{failures: array<int, int>, blockedUntil: int}
     */
    private function activeState(array $state, int $now): array
    {
        $state['failures'] = array_values(array_filter(
            $state['failures'],
            static fn (int $timestamp): bool => $timestamp > $now - self::WINDOW_SECONDS
        ));

        if ($state['blockedUntil'] <= $now) {
            $state['blockedUntil'] = 0;
        }

        return $state;
    }

    /** @param resource $handle
     *  @param array{failures: array<int, int>, blockedUntil: int} $state
     */
    private function writeState($handle, array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        rewind($handle);
        if (!ftruncate($handle, 0)) {
            throw new RuntimeException('Authentication throttle storage cannot be updated.');
        }

        $remaining = strlen($json);
        $offset = 0;
        while ($remaining > 0) {
            $written = fwrite($handle, substr($json, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Authentication throttle storage cannot be updated.');
            }
            $offset += $written;
            $remaining -= $written;
        }

        if (!fflush($handle)) {
            throw new RuntimeException('Authentication throttle storage cannot be updated.');
        }
        @chmod($this->pathFromHandle($handle), 0640);
    }

    /** @param resource $handle */
    private function pathFromHandle($handle): string
    {
        $metadata = stream_get_meta_data($handle);

        return $metadata['uri'];
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.json';
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Authentication throttle storage cannot be created.');
        }
        if (!is_writable($this->directory)) {
            throw new RuntimeException('Authentication throttle storage is not writable by the web server.');
        }
    }
}
