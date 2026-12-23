<?php

declare(strict_types=1);

namespace App\Service\Report;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Looks up the flat-rate rules configured in config/packages/tax_rules.yaml.
 */
final class FlatRateRulebook
{
    /**
     * @param array<int|string, array<string, mixed>> $rules
     */
    public function __construct(
        #[Autowire(param: 'app.flat_rate_tax_rules')]
        private readonly array $rules,
    ) {
    }

    /**
     * Null when the year has no rules: the caller must not guess them.
     */
    public function for(int $year, bool $insuredFromActivity): ?FlatRateRules
    {
        $config = $this->rules[$year][$insuredFromActivity ? 'insured' : 'other'] ?? null;

        return is_array($config) ? FlatRateRules::fromConfig($year, $config) : null;
    }
}
