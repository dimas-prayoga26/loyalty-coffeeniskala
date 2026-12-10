<?php

namespace App\Services\Loyalty;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * A POS order as its outlet's POS sends it with POST /api/pos/stamps: the
 * loyalty app does not read the POS database, so the order's facts come in
 * the request, from the POS backend (server to server, the outlet's own
 * token), never from a browser.
 *
 * orderId is the outlet's orders.id. linesTotal / bundleLinesTotal /
 * bundleLines: the sum of the order lines and of its bundling lines (menus
 * of a category marked is_bundle in the POS), and how many those are.
 */
final readonly class PosOrderData
{
    public function __construct(
        public int $orderId,
        public ?string $orderCode,
        public string $orderType,
        public CarbonInterface $orderDate,
        public ?string $customerPhone,
        public ?string $customerName,
        public float $totalWithTax,
        public float $linesTotal,
        public float $bundleLinesTotal,
        public int $bundleLines,
        public ?int $cashierId = null,
        public ?string $cashierName = null,
    ) {}

    /**
     * @param  array{order_id: int|string, order_code?: string|null, order_type: string, order_date: string, customer_phone?: string|null, customer_name?: string|null, total_with_tax: int|float|string, lines_total?: int|float|string|null, bundle_lines_total?: int|float|string|null, bundle_lines?: int|string|null, cashier_id?: int|string|null, cashier_name?: string|null}  $data  validated request data
     */
    public static function fromArray(array $data): self
    {
        $total = (float) $data['total_with_tax'];

        return new self(
            orderId: (int) $data['order_id'],
            orderCode: self::blankToNull($data['order_code'] ?? null),
            orderType: (string) $data['order_type'],
            orderDate: Carbon::parse($data['order_date']),
            customerPhone: self::blankToNull($data['customer_phone'] ?? null),
            customerName: self::blankToNull($data['customer_name'] ?? null),
            totalWithTax: $total,
            linesTotal: isset($data['lines_total']) ? (float) $data['lines_total'] : $total,
            bundleLinesTotal: (float) ($data['bundle_lines_total'] ?? 0),
            bundleLines: (int) ($data['bundle_lines'] ?? 0),
            cashierId: isset($data['cashier_id']) ? (int) $data['cashier_id'] : null,
            cashierName: self::blankToNull($data['cashier_name'] ?? null),
        );
    }

    /**
     * What the customer pays for the part of the order that can earn a
     * stamp: total_with_tax less the share of its bundling lines, by line
     * value, so tax and charges follow each line.
     *
     * @return array{0: float, 1: bool} [total, has bundling]
     */
    public function stampTotal(): array
    {
        if ($this->bundleLines === 0) {
            return [$this->totalWithTax, false];
        }

        $others = $this->linesTotal - $this->bundleLinesTotal;

        return [$this->linesTotal > 0 ? round($this->totalWithTax * $others / $this->linesTotal, 2) : 0.0, true];
    }

    /**
     * The POS names walk-in customers Guest-1, Guest-2, ...: not a name.
     */
    public function customerNameOrNull(): ?string
    {
        $name = trim((string) $this->customerName);

        return $name === '' || preg_match('/^guest(-\d+)?$/i', $name) ? null : $name;
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
