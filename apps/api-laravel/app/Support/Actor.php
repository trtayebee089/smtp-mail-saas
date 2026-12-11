<?php

namespace App\Support;

/** Who is calling: a signed-in user (cookie session), an API token, or the system. Port of Actor in audit.ts. */
final class Actor
{
    public const RANK = ['viewer' => 0, 'operator' => 1, 'admin' => 2, 'owner' => 3];

    public function __construct(
        public readonly string $orgId,
        public readonly string $label,                 // user email, "token:<name>" or "system"
        public readonly string $role,
        public readonly string $via,                   // session | token | system
        public readonly ?string $userId = null,
        public readonly ?string $tokenId = null,
        public readonly ?string $ip = null,
        public readonly ?string $csrfToken = null,
        public readonly ?string $name = null,
    ) {}

    public static function system(string $orgId): self
    {
        return new self($orgId, 'system', 'owner', 'system');
    }

    public function atLeast(string $role): bool
    {
        return (self::RANK[$this->role] ?? -1) >= self::RANK[$role];
    }

    /** Only owners may create or change owners and admins; admins manage operators and viewers. */
    public function canGrant(string $target): bool
    {
        return $this->role === 'owner' || self::RANK[$target] < self::RANK['admin'];
    }
}
