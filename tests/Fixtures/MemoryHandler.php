<?php

namespace Test\Michel\AsxBundle\Fixtures;

use Michel\AsxBundle\AsxActionHandler;

// Handler an application could write; only its registration is tested
final class MemoryHandler implements AsxActionHandler
{
    public static int $created = 0;

    public function __construct(array $options)
    {
        self::$created++;
    }

    public function save(string $context, string $kind, string $fingerprint, array $actions, int $expiresAt, ?int $owner = null): void
    {
    }

    public function find(string $context): ?array
    {
        return null;
    }

    public function touch(string $context, int $expiresAt): void
    {
    }

    public function claim(string $context, int $action): bool
    {
        return true;
    }

    public function release(string $context, int $action): void
    {
    }

    public function forget(string $fingerprint): void
    {
    }

    public function purge(): void
    {
    }
}
