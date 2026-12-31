<?php

namespace App\Twig;

use App\Service\Settings\EnabledModules;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * module_enabled('equipment'): whether the signed-in user sees that module.
 */
final class ModuleExtension extends AbstractExtension
{
    public function __construct(private readonly EnabledModules $modules)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('module_enabled', fn (string $module): bool => $this->modules->has($module)),
        ];
    }
}
