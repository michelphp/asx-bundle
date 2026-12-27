<?php

namespace Michel\AsxBundle;

// Storage of the actions given to the clients (asx.actions.handler): the real routes stay here, on the server.
//   owner   = who may use the actions: a session, a guest without session, or a caller of the API
//   context = the actions given by one answer; belongs to one owner
// Contexts and fingerprints arrive already hashed: a handler never sees a value a client could send.
// An expired owner is as good as deleted: never returned, never extended.
interface AsxActionHandler
{
    public const SESSION = 'session';
    public const GUEST = 'guest';
    public const API = 'api';

    /**
     * @param array<string, mixed> $options asx.actions.options; unknown or invalid: \InvalidArgumentException
     */
    public function __construct(array $options);

    /**
     * Stores the actions of one answer. A session has one owner, shared by all its contexts;
     * a guest or a caller of the API gets a new one, unless $owner gives the one to go on with.
     *
     * @param string   $kind        SESSION, GUEST or API
     * @param string   $fingerprint hash of the session or of the API key, empty for a guest
     * @param string   $user        user identifier, empty if unknown
     * @param array[]  $actions     list of { route, method, query, data, once }
     * @param int|null $owner       owner returned by find(), to add a context to it
     */
    public function save(string $context, string $kind, string $fingerprint, string $user, array $actions, int $expiresAt, ?int $owner = null): void;

    /**
     * @return array{owner: int, kind: string, fingerprint: string, user: string, actions: array[]}|null null: unknown or expired
     */
    public function find(string $context): ?array;

    // The context was used: its owner, so all the contexts of the session, lives until $expiresAt
    public function touch(string $context, int $expiresAt): void;

    // Takes an action that runs only once: true for the first caller, false for all the others, even at the same time
    public function claim(string $context, int $action): bool;

    // Gives back an action that was refused (invalid form...)
    public function release(string $context, int $action): void;

    // Deletes everything given to a session (login, logout)
    public function forget(string $fingerprint): void;

    // Deletes what is expired. Only frees space: find() already ignores it
    public function purge(): void;
}
