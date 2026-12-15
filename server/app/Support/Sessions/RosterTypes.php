<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * Every roster type the parts declare, in the order declared: one per process, bound as a singleton
 * (docs/design.md EVT-1, D38, D41). A part declares its own in its service provider, the standard roster
 * among them, so no type is special. A program stores a key, and a class's type in force is its program's key
 * where that key is declared and the standard roster's otherwise, so a program whose type is gone falls
 * back. Nothing here is stored on a session or a registration, and no rule of the server branches on a key.
 */
final class RosterTypes
{
    /** The key every program falls back to, and a program of type event takes: the standard roster's. */
    public const string STANDARD = 'standard';

    /** @var array<string, RosterType> */
    private array $declarations = [];

    /**
     * Declare one roster type.
     *
     * @param  RosterType  $type  The type.
     *
     * @throws \LogicException When its key is already declared.
     */
    public function declare(RosterType $type): void
    {
        if (isset($this->declarations[$type->key])) {
            throw new \LogicException("The roster type {$type->key} is declared twice.");
        }
        $this->declarations[$type->key] = $type;
    }

    /**
     * Whether a key is declared.
     *
     * @param  string  $key  The key, as a program stores it.
     */
    public function isDeclared(string $key): bool
    {
        return isset($this->declarations[$key]);
    }

    /**
     * The type in force for a key a program stores: the key where it is declared, and the standard roster's
     * otherwise, for a key no longer declared and for no program at all.
     *
     * @param  ?string  $key  The program's key; null for a program of type event, or one read before its key was kept.
     */
    public function inForce(?string $key): string
    {
        return $key !== null && $this->isDeclared($key) ? $key : self::STANDARD;
    }

    /**
     * Every declaration, in the order declared.
     *
     * @return list<RosterType>
     */
    public function all(): array
    {
        return array_values($this->declarations);
    }
}
