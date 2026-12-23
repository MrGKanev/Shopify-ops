<?php

namespace Tests\Unit\Integrations\Shopify;

use App\Integrations\Shopify\ShopifyOrderRiskNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class ShopifyOrderRiskNormalizerTest extends TestCase
{
    public function test_the_highest_assessed_level_and_the_recommendation_are_kept(): void
    {
        $assessments = [['riskLevel' => 'LOW', 'facts' => []], ['riskLevel' => 'HIGH'], ['riskLevel' => 'MEDIUM']];

        $risk = (new ShopifyOrderRiskNormalizer)->normalize(['recommendation' => 'CANCEL', 'assessments' => $assessments]);

        $this->assertSame(['risk_level' => 'HIGH', 'risk_recommendation' => 'CANCEL', 'risk_assessments' => $assessments], $risk);
    }

    public function test_a_lowercase_level_is_compared_and_returned_in_uppercase(): void
    {
        $risk = (new ShopifyOrderRiskNormalizer)->normalize(['assessments' => [['riskLevel' => 'medium'], ['riskLevel' => 'low']]]);

        $this->assertSame('MEDIUM', $risk['risk_level']);
    }

    public function test_an_order_without_risk_data_has_no_level_or_recommendation(): void
    {
        $this->assertSame(['risk_level' => '', 'risk_recommendation' => '', 'risk_assessments' => []], (new ShopifyOrderRiskNormalizer)->normalize(null));
    }

    public function test_pending_is_reported_when_no_assessment_has_a_known_risk(): void
    {
        $this->assertSame('PENDING', (new ShopifyOrderRiskNormalizer)->normalize(['assessments' => [['riskLevel' => 'PENDING'], ['riskLevel' => 'NONE']]])['risk_level']);
    }

    public function test_an_unknown_level_never_outranks_a_known_one(): void
    {
        $this->assertSame('LOW', (new ShopifyOrderRiskNormalizer)->normalize(['assessments' => [['riskLevel' => 'CRITICAL'], ['riskLevel' => 'LOW']]])['risk_level']);
    }

    public function test_an_unknown_level_alone_is_reported_as_no_level(): void
    {
        $this->assertSame('', (new ShopifyOrderRiskNormalizer)->normalize(['assessments' => [['riskLevel' => 'critical']]])['risk_level']);
    }

    /** @return array<string, array{mixed}> */
    public static function malformedRisks(): array
    {
        return [
            'risk as text' => ['HIGH'],
            'assessments as a map' => [['assessments' => ['first' => ['riskLevel' => 'HIGH']]]],
            'assessments as text' => [['assessments' => 'HIGH']],
            'assessment as text' => [['assessments' => ['HIGH']]],
            'recommendation not text' => [['recommendation' => 3, 'assessments' => []]],
        ];
    }

    #[DataProvider('malformedRisks')]
    public function test_a_malformed_risk_summary_is_rejected_instead_of_read_as_no_risk(mixed $risk): void
    {
        $this->expectException(UnexpectedValueException::class);

        (new ShopifyOrderRiskNormalizer)->normalize($risk);
    }
}
