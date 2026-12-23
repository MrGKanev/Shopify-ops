<?php

namespace Tests\Feature\Integrations\Shopify;

use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Support\BuildsShopifyClients;
use Tests\TestCase;

class ShopifyOrderNoteClientTest extends TestCase
{
    public function test_update_order_note_is_not_retried_after_a_server_failure(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://acme.myshopify.com/admin/api/2026-10/graphql.json' => Http::response([], 503)]);

        try {
            $this->ordersClient()->updateOrderNote($this->store(), '1', 'Fragile');
            $this->fail('A failed note update must not be reported as saved.');
        } catch (IntegrationException) {
            Http::assertSentCount(1);
        }
    }

    public function test_update_order_note_rejects_an_unconfirmed_or_different_order(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://acme.myshopify.com/admin/api/2026-10/graphql.json' => Http::sequence()
            ->push(['data' => ['orderUpdate' => ['order' => null, 'userErrors' => []]]])
            ->push(['data' => ['orderUpdate' => ['order' => ['id' => 'gid://shopify/Order/2', 'note' => 'Fragile'], 'userErrors' => []]]])
            ->push(['data' => ['orderUpdate' => ['order' => ['id' => 'gid://shopify/Order/1', 'note' => 'Old'], 'userErrors' => []]]])]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $this->ordersClient()->updateOrderNote($this->store(), '1', 'Fragile');
                $this->fail('An unconfirmed note must not be reported as saved.');
            } catch (ShopifyGraphqlException $exception) {
                $this->assertSame('Shopify did not confirm the requested order note. Review the order before retrying.', $exception->getMessage());
            }
        }
        Http::assertSentCount(3);
    }

    use BuildsShopifyClients;

    public function test_update_order_note_sends_the_order_gid_and_note(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://acme.myshopify.com/admin/api/2026-10/graphql.json' => Http::response(['data' => ['orderUpdate' => ['order' => ['id' => 'gid://shopify/Order/1', 'note' => 'Fragile'], 'userErrors' => []]]])]);

        $this->ordersClient()->updateOrderNote($this->store(), '1', 'Fragile');

        Http::assertSent(fn (Request $request): bool => $request['variables'] === ['id' => 'gid://shopify/Order/1', 'note' => 'Fragile']);
    }

    public function test_update_order_note_throws_on_a_shopify_user_error(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://acme.myshopify.com/admin/api/2026-10/graphql.json' => Http::response(['data' => ['orderUpdate' => ['order' => null, 'userErrors' => [['field' => ['note'], 'message' => 'Note is too long.']]]]])]);

        $this->expectException(ShopifyGraphqlException::class);
        $this->expectExceptionMessage('Shopify orderUpdate error: Note is too long.');

        $this->ordersClient()->updateOrderNote($this->store(), '1', str_repeat('x', 10000));
    }

    public function test_update_order_note_rejects_an_invalid_order_id_before_requesting(): void
    {
        Http::preventStrayRequests();

        $this->expectException(InvalidArgumentException::class);

        $this->ordersClient()->updateOrderNote($this->store(), '123 OR id:*', 'note');
    }

    public function test_update_order_note_accepts_an_empty_string_to_clear_the_note(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://acme.myshopify.com/admin/api/2026-10/graphql.json' => Http::response(['data' => ['orderUpdate' => ['order' => ['id' => 'gid://shopify/Order/1', 'note' => ''], 'userErrors' => []]]])]);

        $this->ordersClient()->updateOrderNote($this->store(), '1', '');

        Http::assertSent(fn (Request $request): bool => $request['variables']['note'] === '');
    }
}
