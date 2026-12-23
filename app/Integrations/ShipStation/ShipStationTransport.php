<?php

namespace App\Integrations\ShipStation;

use App\Integrations\Concerns\ConfiguresIntegrationRequests;
use App\Integrations\Concerns\RetriesTransientRequests;
use App\Integrations\Exceptions\UnexpectedResponse;
use App\Integrations\IntegrationThrottle;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Sleep;
use SensitiveParameter;
use Throwable;

/**
 * HTTP transport for the ShipStation V1 API: authenticated requests, GET retries, rate-limit pauses,
 * page-confirmed pagination and Pacific-time date bounds shared by every capability client.
 */
class ShipStationTransport
{
    use ConfiguresIntegrationRequests;
    use RetriesTransientRequests;

    private const string BASE_URL = 'https://ssapi.shipstation.com';

    public const int PAGE_SIZE = 500;

    /** ShipStation API V1 reads and returns every date-time in Pacific time. */
    private const string API_TIMEZONE = 'America/Los_Angeles';

    public function __construct(
        #[SensitiveParameter] private readonly string $apiKey,
        #[SensitiveParameter] private readonly string $apiSecret,
        private readonly string $shopTimezone = 'UTC',
        private readonly ?int $storeId = null,
    ) {}

    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query): array
    {
        $response = $this->request()
            ->retry(
                $this->retryAttempts(),
                fn (int $attempt, mixed $exception): int => $this->retryDelayInMilliseconds($attempt, $exception),
                when: fn (?Throwable $exception, PendingRequest $request, ?string $method): bool => $exception !== null && $method === 'GET' && $this->isTransientFailure($exception),
                throw: false,
            )
            ->get($path, $query);
        $this->checked($response);
        $this->pauseWhenRateLimitIsExhausted($response);

        if (! $response->successful()) {
            throw new UnexpectedResponse('ShipStation returned an unexpected HTTP status.');
        }

        return $this->decode($response);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body): array
    {
        // ponytail: no retry on POST — a retried createorder after a transient
        // failure risks creating the order twice; a failed push should surface
        // to the operator to retry manually, not double-create silently.
        $response = $this->request()->post($path, $body);
        $this->checked($response);
        $this->pauseWhenRateLimitIsExhausted($response);

        return $this->decode($response);
    }

    public function request(): PendingRequest
    {
        Context::add('store_id', $this->storeId);

        return $this->integrationRequest(self::BASE_URL)
            ->withBasicAuth($this->apiKey, $this->apiSecret)
            ->withoutRedirecting()
            ->beforeSending(fn () => app(IntegrationThrottle::class)->shipStation($this->apiKey));
    }

    /**
     * Rejects redirects and failed statuses with the shared integration exceptions.
     */
    public function checked(Response $response): Response
    {
        return $this->checkedResponse($response);
    }

    /**
     * ShipStation allows 40 requests per minute per API key; when a response says none are left,
     * wait for the window to reset instead of spending the next request on a 429.
     */
    public function pauseWhenRateLimitIsExhausted(Response $response): void
    {
        if (trim($response->header('X-Rate-Limit-Remaining')) !== '0') {
            return;
        }

        $seconds = $this->rateLimitWaitSeconds($response->header('X-Rate-Limit-Reset'));
        if ($seconds !== null) {
            Sleep::for($seconds)->seconds();
        }
    }

    /**
     * The first second of a calendar day in the shop's timezone, as ShipStation's Pacific time.
     */
    public function dayStart(string $date): string
    {
        return CarbonImmutable::parse($date, $this->shopTimezone)->startOfDay()->setTimezone(self::API_TIMEZONE)->format('Y-m-d H:i:s');
    }

    /**
     * The last second of a calendar day in the shop's timezone, as ShipStation's Pacific time.
     */
    public function dayEnd(string $date): string
    {
        return CarbonImmutable::parse($date, $this->shopTimezone)->endOfDay()->setTimezone(self::API_TIMEZONE)->format('Y-m-d H:i:s');
    }

    /**
     * @param  array<string, scalar>  $filters
     * @return list<array<string, mixed>>
     */
    public function paginate(string $path, array $filters, string $itemsKey, bool $confirmPages = false, ?int $maximumPages = null): array
    {
        $items = [];
        $page = 1;
        $expectedPages = null;

        do {
            $payload = $this->get($path, [
                ...$filters,
                'pageSize' => self::PAGE_SIZE,
                'page' => $page,
            ]);
            if ($confirmPages && (! is_array($payload[$itemsKey] ?? null) || ! is_int($payload['pages'] ?? null) || $payload['pages'] < 0 || ($payload['pages'] === 0 && $payload[$itemsKey] !== []) || ($expectedPages !== null && $payload['pages'] !== $expectedPages))) {
                throw new UnexpectedResponse('ShipStation could not confirm pagination.');
            }
            $expectedPages = $payload['pages'] ?? null;
            $pageItems = $this->items($payload, $itemsKey);
            array_push($items, ...$pageItems);

            $totalPages = max(1, (int) ($payload['pages'] ?? 1));
            if ($maximumPages !== null && $totalPages > $maximumPages) {
                throw new UnexpectedResponse('ShipStation monitoring pagination exceeds the safe scan limit.');
            }
            $page++;
        } while ($page <= $totalPages);

        return $items;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function items(array $payload, string $key): array
    {
        $items = $payload[$key] ?? [];

        if (! is_array($items)) {
            throw new UnexpectedResponse("ShipStation returned an invalid {$key} collection.");
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new UnexpectedResponse("ShipStation returned an invalid {$key} collection.");
            }
        }

        return array_values($items);
    }

    /**
     * Posts an order action and requires ShipStation's explicit success flag.
     *
     * @param  array<string, mixed>  $body
     */
    public function confirmedOrderAction(string $path, array $body): void
    {
        $result = $this->post($path, $body);
        if (($result['success'] ?? false) !== true) {
            throw new UnexpectedResponse('ShipStation did not confirm the order action.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $payload = $response->json();

        if (! is_array($payload)) {
            throw new UnexpectedResponse('ShipStation returned an invalid JSON payload.');
        }

        return $payload;
    }
}
