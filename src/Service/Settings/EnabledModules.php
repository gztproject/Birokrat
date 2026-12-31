<?php

namespace App\Service\Settings;

use App\Entity\Organization\Organization;
use App\Entity\Settings\Modules;
use App\Security\OrganizationScope;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which modules the signed-in user gets to see. The menu is one for all the
 * organizations a user works for, so a module shows as soon as one of them
 * has it switched on.
 */
final class EnabledModules implements ResetInterface
{
    /**
     * The menu asks about every module on every page, so the user's
     * organizations are looked up once for a request.
     *
     * @var Organization[]|null
     */
    private ?array $organizations = null;

    public function __construct(private readonly OrganizationScope $scope)
    {
    }

    public function has(string $module): bool
    {
        if (!Modules::isKnown($module)) {
            return false;
        }
        $this->organizations ??= $this->scope->organizations();
        foreach ($this->organizations as $organization) {
            if (self::organizationHas($organization, $module)) {
                return true;
            }
        }

        return false;
    }

    public function reset(): void
    {
        $this->organizations = null;
    }

    /**
     * An organization without settings of its own has every module at its default.
     */
    public static function organizationHas(Organization $organization, string $module): bool
    {
        $settings = $organization->getOrganizationSettings();

        return $settings !== null ? $settings->isModuleEnabled($module) : (Modules::defaults[$module] ?? false);
    }
}
