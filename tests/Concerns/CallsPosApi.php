<?php

namespace Tests\Concerns;

use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * An outlet's pos-backend calling /api/pos/*. posOrder() keeps the orders
 * this test's POS saved (the loyalty app has no access to the POS
 * database); a stamp request for one of them carries the order, as
 * pos-backend sends it.
 */
trait CallsPosApi
{
    private int $orderSequence = 0;

    /**
     * The orders of this test's POS, by id.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $orders = [];

    /**
     * A call of the POS whose token is $token. $data may change what a stamp
     * request sends of its order.
     */
    private function apiAs(string $token, string $method, string $uri, array $data = []): TestResponse
    {
        if ($method === 'post' && $uri === '/api/pos/stamps' && isset($this->orders[$data['order_id'] ?? null])) {
            $data = [...$this->orderPayload($data['order_id']), ...$data];
        }

        return $this->withToken($token)->json($method, $uri, $data);
    }

    /**
     * An order saved by this test's POS; returns its id.
     */
    private function posOrder(array $overrides = []): int
    {
        $id = 1000 + ++$this->orderSequence;

        $this->orders[$id] = [
            'order_code' => 'LOYALTY-TEST-'.$id,
            'customer_name' => 'Pelanggan Uji',
            'customer_phone' => null,
            'order_type' => 'Offline',
            'order_date' => now(),
            'total_with_tax' => 100000,
            'lines' => [],
            ...$overrides,
        ];

        return $id;
    }

    /**
     * A line of an order of this test's POS: a menu of a Kategori Promo
     * (bundling) when $bundle.
     */
    private function orderLine(int $orderId, string $name, int $price, bool $bundle = false): void
    {
        $this->orders[$orderId]['lines'][] = ['name' => $name, 'price' => $price, 'bundle' => $bundle];
    }

    /**
     * What pos-backend sends with POST /api/pos/stamps for one of its orders.
     *
     * @return array<string, mixed>
     */
    private function orderPayload(int $orderId): array
    {
        $order = $this->orders[$orderId];
        $lines = collect($order['lines']);
        $bundleLines = $lines->where('bundle', true);

        return [
            'order_id' => $orderId,
            'order_code' => $order['order_code'],
            'order_type' => $order['order_type'],
            'order_date' => Carbon::parse($order['order_date'])->toDateTimeString(),
            'customer_phone' => $order['customer_phone'],
            'customer_name' => $order['customer_name'],
            'total_with_tax' => $order['total_with_tax'],
            'lines_total' => $lines->sum('price'),
            'bundle_lines_total' => $bundleLines->sum('price'),
            'bundle_lines' => $bundleLines->count(),
        ];
    }
}
