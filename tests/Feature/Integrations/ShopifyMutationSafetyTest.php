<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Integrations\Shopify\ShopifyMutations;
use App\Models\Store;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

class ShopifyMutationSafetyTest extends TestCase
{
    private function mutate(): array
    {
        return app(ShopifyMutations::class)->handle(new Store(['shopify_store' => 'acme', 'shopify_access_token' => 'token']), 'DeleteWebhookSubscription', 'webhookSubscriptionDelete', ['id' => 'gid://shopify/WebhookSubscription/1']);
    }

    public function test_a_mutation_is_sent_once_even_when_the_server_fails(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        try {
            $this->mutate();
            $this->fail('A failed mutation was reported as successful.');
        } catch (Throwable) {
            Http::assertSentCount(1);
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unconfirmedResponses(): array
    {
        return [
            'user errors' => [['data' => ['webhookSubscriptionDelete' => ['userErrors' => [['message' => 'Denied']]]]]],
            'null result' => [['data' => ['webhookSubscriptionDelete' => null]]],
            'no user errors list' => [['data' => ['webhookSubscriptionDelete' => ['deletedWebhookSubscriptionId' => '1']]]],
            'malformed error' => [['data' => ['webhookSubscriptionDelete' => ['userErrors' => ['Denied']]]]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('unconfirmedResponses')]
    public function test_an_unconfirmed_mutation_response_is_an_error(array $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        $this->expectException(ShopifyGraphqlException::class);

        $this->mutate();
    }
}
