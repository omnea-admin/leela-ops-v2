<?php

namespace Leela\Ops\Auth;

/**
 * The permissions and roles Leela Ops asks omnea-api to know about. omnea-api's RoleCatalog only ADDS, so registering
 * these never removes anything. Register them from the host application:
 *
 *   app(\App\Auth\Roles\RoleCatalog::class)->register(OpsPermissions::PERMISSIONS, OpsPermissions::ROLES);
 *
 * Granting a role to a person (including to chairman and CEO accounts) is done in omnea-api, not here.
 */
final class OpsPermissions
{
    public const COSTS_VIEW = 'leela.costs.view';

    public const PERMISSIONS = [self::COSTS_VIEW];

    public const ROLES = [
        'leela-ops-costing' => [self::COSTS_VIEW],
    ];
}
