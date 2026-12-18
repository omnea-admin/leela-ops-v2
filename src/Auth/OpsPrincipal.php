<?php

namespace Leela\Ops\Auth;

/** Who is calling: the answer of omnea-api's userinfo. Roles and permissions are read from there, never from the token. */
final class OpsPrincipal
{
    /** @param list<string> $roles @param list<string> $permissions */
    public function __construct(public readonly string $id, public readonly ?string $name, public readonly array $roles, public readonly array $permissions) {}

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }
}
