<?php

declare(strict_types=1);

namespace BettingGame\Infrastructure\Cache;

use Psr\SimpleCache\CacheInterface;
use DateInterval;

/**
 * PSR-16 compliant file-based cache implementation
 * Suitable for development and small-scale deployments
 */
final class FileCache implements CacheInterface
{
    private string $cacheDir;
    private int $defaultTtl;

    // `?string` explicitly: PHP 8.4 deprecates inferring the nullability from a
    // `= null` default.
    public function __construct(?string $cacheDir = null, int $defaultTtl = 3600)
    {
        $this->cacheDir = $cacheDir ?? __DIR__ . '/../../../var/cache';
        $this->defaultTtl = $defaultTtl;

        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }
    }

    /**
     * Fetches a value from the cache.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->validateKey($key);

        $entry = $this->read($this->getFilename($key));

        return $entry === null ? $default : $entry['value'];
    }

    /**
     * The entry in a cache file, or null where there is none that counts.
     *
     * Another request may remove the file at any moment, so its absence is an
     * answer here and not a warning: asking first whether it exists only makes
     * the gap smaller.
     *
     * @return array{expires_at: int|null, value: mixed}|null
     */
    private function read(string $filename): ?array
    {
        $content = @file_get_contents($filename);

        if ($content === false) {
            return null;
        }

        $data = $this->decodeEntry($content);

        if ($data === null || ($data['expires_at'] !== null && $data['expires_at'] < time())) {
            $this->remove($filename);

            return null;
        }

        return $data;
    }

    /**
     * Writes beside the entry and moves it into place, which happens at once.
     *
     * Written in place, the file is empty for a moment - and a request reading it
     * just then took it for damaged and deleted it.
     */
    private function write(string $filename, string $content): bool
    {
        $temporary = $filename . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $filename)) {
            $this->remove($temporary);

            return false;
        }

        return true;
    }

    /** True once the file is gone, no matter which request removed it. */
    private function remove(string $filename): bool
    {
        if (@unlink($filename)) {
            return true;
        }

        clearstatcache(true, $filename);

        return !file_exists($filename);
    }

    /**
     * Reads a cache file back into its entry shape.
     *
     * A corrupted or foreign file must not take the caller down, so anything
     * that does not match the expected shape is treated as a cache miss.
     *
     * @return array{expires_at: int|null, value: mixed}|null
     */
    private function decodeEntry(string $content): ?array
    {
        $data = @unserialize($content);

        if (!is_array($data) || !array_key_exists('value', $data) || !array_key_exists('expires_at', $data)) {
            return null;
        }

        $expiresAt = $data['expires_at'];

        if ($expiresAt !== null && !is_int($expiresAt)) {
            return null;
        }

        return ['expires_at' => $expiresAt, 'value' => $data['value']];
    }

    /**
     * Persists data in the cache.
     */
    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->validateKey($key);

        $ttlSeconds = $this->normalizeTtl($ttl);
        // A TTL of 0 or less means "no expiry" - store the entry without one.
        $expiresAt = $ttlSeconds <= 0 ? null : time() + $ttlSeconds;

        $data = [
            'value' => $value,
            'expires_at' => $expiresAt,
            'created_at' => time(),
        ];

        return $this->write($this->getFilename($key), serialize($data));
    }

    /**
     * Delete an item from the cache by its unique key.
     */
    public function delete(string $key): bool
    {
        $this->validateKey($key);

        return $this->remove($this->getFilename($key));
    }

    /**
     * Wipes clean the entire cache's keys.
     */
    public function clear(): bool
    {
        $files = glob($this->cacheDir . '/*.cache');

        if ($files === false) {
            return false;
        }

        foreach ($files as $file) {
            $this->remove($file);
        }

        return true;
    }

    /**
     * Obtains multiple cache items by their unique keys.
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * Persists a set of key => value pairs in the cache.
     */
    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $success = true;

        foreach ($values as $key => $value) {
            if (!$this->set($key, $value, $ttl)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Deletes multiple cache items in a single operation.
     */
    public function deleteMultiple(iterable $keys): bool
    {
        $success = true;

        foreach ($keys as $key) {
            if (!$this->delete($key)) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Determines whether an item is present in the cache.
     */
    public function has(string $key): bool
    {
        $this->validateKey($key);

        return $this->read($this->getFilename($key)) !== null;
    }

    /**
     * Get cache filename for key
     */
    private function getFilename(string $key): string
    {
        return $this->cacheDir . '/' . md5($key) . '.cache';
    }

    /**
     * Validate cache key
     */
    private function validateKey(string $key): void
    {
        if ($key === '') {
            throw new CacheInvalidArgumentException('Cache key cannot be empty');
        }

        if (preg_match('/[{}()\/@:]/', $key)) {
            throw new CacheInvalidArgumentException('Cache key contains reserved characters');
        }
    }

    /**
     * Normalize TTL to seconds
     */
    private function normalizeTtl(null|int|DateInterval $ttl): int
    {
        if ($ttl === null) {
            return $this->defaultTtl;
        }

        if ($ttl instanceof DateInterval) {
            $now = new \DateTimeImmutable();
            $future = $now->add($ttl);
            return $future->getTimestamp() - $now->getTimestamp();
        }

        return $ttl;
    }
}
