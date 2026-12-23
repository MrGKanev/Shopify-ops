<?php

namespace App\Integrations\Shopify;

use App\Integrations\Concerns\NormalizesShopifyValues;
use UnexpectedValueException;

/**
 * Validates an order's risk summary and reduces its assessments to the highest risk level.
 */
class ShopifyOrderRiskNormalizer
{
    use NormalizesShopifyValues;

    /** @var array<string, int> */
    private const array SEVERITY = [
        'HIGH' => 3,
        'MEDIUM' => 2,
        'LOW' => 1,
        'PENDING' => 0,
        'NONE' => 0,
    ];

    /**
     * @return array{risk_level: string, risk_recommendation: string, risk_assessments: list<array<string, mixed>>}
     */
    public function normalize(mixed $risk): array
    {
        if ($risk !== null && ! is_array($risk)) {
            throw new UnexpectedValueException('Shopify returned an invalid risk value.');
        }

        $risk = is_array($risk) ? $risk : [];
        $assessments = $risk['assessments'] ?? [];

        if (! is_array($assessments) || ! array_is_list($assessments)) {
            throw new UnexpectedValueException('Shopify returned an invalid risk assessments collection.');
        }

        foreach ($assessments as $assessment) {
            if (! is_array($assessment)) {
                throw new UnexpectedValueException('Shopify returned an invalid risk assessment.');
            }
        }

        return [
            'risk_level' => $this->highestRiskLevel($assessments),
            'risk_recommendation' => $this->nullableString($risk['recommendation'] ?? null, 'risk recommendation') ?? '',
            'risk_assessments' => $assessments,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $assessments
     */
    private function highestRiskLevel(array $assessments): string
    {
        $highestLevel = '';
        $highestSeverity = -1;

        foreach ($assessments as $assessment) {
            $level = mb_strtoupper((string) ($assessment['riskLevel'] ?? ''));
            $rank = self::SEVERITY[$level] ?? -1;

            if ($rank > $highestSeverity) {
                $highestLevel = $level;
                $highestSeverity = $rank;
            }
        }

        return $highestLevel;
    }
}
