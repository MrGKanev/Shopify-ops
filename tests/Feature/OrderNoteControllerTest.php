<?php

namespace Tests\Feature;

use App\Application\Orders\SaveOrderNote;
use App\Integrations\Shopify\Exceptions\ShopifyGraphqlException;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderNoteControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidNoteInputs')]
    public function test_invalid_note_input_does_not_call_shopify(array $overrides, string $field, string $message): void
    {
        [$operator] = $this->makeUserAndStore(true);
        $this->mock(SaveOrderNote::class)->shouldNotReceive('handle');
        $input = ['order_id' => '123', 'order_number' => '1001', 'note' => 'Fragile'];

        $this->actingAs($operator)->post(route('orders.note.update'), [...$input, ...$overrides])
            ->assertSessionHasErrors([$field => $message]);
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function invalidNoteInputs(): array
    {
        return [
            'order id required' => [['order_id' => null], 'order_id', 'The order id field is required.'],
            'order id too long' => [['order_id' => str_repeat('1', 21)], 'order_id', 'The order id field must be between 1 and 20 digits.'],
            'order id nonnumeric' => [['order_id' => '12a'], 'order_id', 'The order id field must be between 1 and 20 digits.'],
            'order number required after normalization' => [['order_number' => '#'], 'order_number', 'The order number field is required.'],
            'order number type' => [['order_number' => ['1001']], 'order_number', 'The order number field must be a string.'],
            'order number length' => [['order_number' => str_repeat('1', 65)], 'order_number', 'The order number field must not be greater than 64 characters.'],
            'note length' => [['note' => str_repeat('a', 5001)], 'note', 'The note field must not be greater than 5000 characters.'],
        ];
    }

    public function test_only_an_operator_can_save_a_note(): void
    {
        $this->mock(SaveOrderNote::class)->shouldNotReceive('handle');
        $this->post(route('orders.note.update'), ['order_id' => '123', 'order_number' => '1001', 'note' => 'x'])->assertRedirect(route('login'));

        [$viewer] = $this->makeUserAndStore(false);
        $this->actingAs($viewer)->post(route('orders.note.update'), ['order_id' => '123', 'order_number' => '1001', 'note' => 'x'])->assertForbidden();
    }

    public function test_saves_the_note_and_flashes_a_status_message(): void
    {
        [$operator] = $this->makeUserAndStore(true);
        $saveOrderNote = Mockery::mock(SaveOrderNote::class);
        $saveOrderNote->shouldReceive('handle')->once()->with(Mockery::type(Store::class), '123', 'Fragile')->andReturnNull();
        $this->app->instance(SaveOrderNote::class, $saveOrderNote);

        $this->actingAs($operator)->post(route('orders.note.update'), ['order_id' => '123', 'order_number' => '#1001', 'note' => 'Fragile'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Note saved for order #1001.');
    }

    public function test_redirects_with_an_error_when_shopify_rejects_the_update(): void
    {
        [$operator] = $this->makeUserAndStore(true);
        $saveOrderNote = Mockery::mock(SaveOrderNote::class);
        $saveOrderNote->shouldReceive('handle')->once()->andThrow(new ShopifyGraphqlException([], 'Shopify orderUpdate error: Note is too long.'));
        $this->app->instance(SaveOrderNote::class, $saveOrderNote);

        $this->actingAs($operator)->post(route('orders.note.update'), ['order_id' => '123', 'order_number' => '1001', 'note' => 'x'])
            ->assertRedirect()
            ->assertSessionHasErrors('note');
    }

    public function test_allows_an_empty_note_to_clear_it(): void
    {
        [$operator] = $this->makeUserAndStore(true);
        $saveOrderNote = Mockery::mock(SaveOrderNote::class);
        $saveOrderNote->shouldReceive('handle')->once()->with(Mockery::type(Store::class), '123', '')->andReturnNull();
        $this->app->instance(SaveOrderNote::class, $saveOrderNote);

        $this->actingAs($operator)->post(route('orders.note.update'), ['order_id' => '123', 'order_number' => '1001', 'note' => ''])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();
    }

    public function test_order_id_must_be_numeric(): void
    {
        [$operator] = $this->makeUserAndStore(true);

        $this->actingAs($operator)->post(route('orders.note.update'), ['order_id' => 'gid://shopify/Order/1', 'order_number' => '1001', 'note' => 'x'])
            ->assertSessionHasErrors('order_id');
    }

    /** @return array{User, Store} */
    private function makeUserAndStore(bool $operator): array
    {
        $user = $operator ? User::factory()->operator()->create() : User::factory()->create();
        $store = Store::factory()->create();
        $user->stores()->attach($store);

        return [$user, $store];
    }
}
