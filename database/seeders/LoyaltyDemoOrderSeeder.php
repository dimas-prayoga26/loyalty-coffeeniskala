<?php

namespace Database\Seeders;

use App\Models\LoyaltyCustomer;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyStamp;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Local demo receipts (POS orders) for the demo stamps and rewards, so the
 * POS Member Stamp Card tabs show a nota and a cashier instead of
 * "Tanpa nota":
 *
 *     php artisan db:seed --class=LoyaltyDemoOrderSeeder
 *
 * Run it after the other demo seeders. A stamp without an order gets the
 * order that earned it, on the stamp's date: Offline, the member's number,
 * menus worth at least the stamp minimum. A redemption without an order
 * gets the order it was claimed with, as the POS saves a Tukar: the
 * reward's Promo loyalty menu at 100% off with its choices picked. Orders
 * are numbered in date order, like the POS numbers them (YYMM-NNNN).
 *
 * Writes POS orders (orders, order_items, order_item_bundle_choices), so
 * local only. Its orders carry the note NOTE, and each run deletes them
 * and builds them again: a stamp or reward deleted since loses its order,
 * and a changed promo menu shows. The same stamp gets the same menus and
 * cashier every time.
 */
class LoyaltyDemoOrderSeeder extends Seeder
{
    public const NOTE = 'Nota demo loyalty';

    private const ORDER_TYPE = 'Offline';

    private const ORDER_STATUS = 'In Progress';

    /** Menus below this price would make a stamp order a pile of add-ons. */
    private const MIN_MENU_PRICE = 10000;

    /** @var Collection<int, object{id: int, category_id: int, name: string, regular_price: string, hpp_cost: string}> */
    private Collection $menus;

    /** @var Collection<int, int> */
    private Collection $cashierIds;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->error('Seeder demo ini hanya untuk lokal.');

            return;
        }

        [$stamped, $redeemed] = DB::transaction(function (): array {
            $this->removeDemoOrders();
            $this->menus = $this->sellableMenus();
            $this->cashierIds = $this->cashierIds();

            $stamps = LoyaltyStamp::query()->whereNull('order_id')->whereNull('order_code')
                ->with('card.customer')->orderBy('id')->get();
            $redemptions = LoyaltyRedemption::query()->whereNull('order_id')
                ->with(['customer', 'reward'])->orderBy('id')->get();

            // One timeline, so a month's order codes follow the dates.
            $stamps->map(fn (LoyaltyStamp $stamp) => [$stamp->stamped_at, fn () => $this->giveStampOrder($stamp)])
                ->concat($redemptions->map(fn (LoyaltyRedemption $redemption) => [$redemption->redeemed_at, fn () => $this->giveRedemptionOrder($redemption)]))
                ->sortBy(fn (array $event) => $event[0]->getTimestamp())
                ->each(fn (array $event) => $event[1]());

            return [$stamps->count(), $redemptions->count()];
        });

        $this->command?->info("Nota demo dibuat: {$stamped} stamp, {$redeemed} hadiah.");
    }

    /**
     * The order a stamp came from: menus worth at least the stamp minimum.
     */
    private function giveStampOrder(LoyaltyStamp $stamp): void
    {
        $random = new Randomizer(new Mt19937($stamp->id));
        $minimum = (int) config('loyalty.stamp_min_order_total');

        /** @var array<int, array{menu: object, quantity: int}> $lines */
        $lines = [];
        $total = 0.0;
        while ($lines === [] || $total < $minimum) {
            $menu = $this->pick($random, $this->menus);
            $lines[$menu->id] ??= ['menu' => $menu, 'quantity' => 0];
            $lines[$menu->id]['quantity']++;
            $total += (float) $menu->regular_price;
        }

        $at = $stamp->stamped_at;
        $paymentMethod = $this->pick($random, collect(['QRIS', 'Tunai']));
        [$orderId, $orderCode] = $this->insertOrder($stamp->card->customer, $at, $total, $paymentMethod);

        foreach ($lines as ['menu' => $menu, 'quantity' => $quantity]) {
            DB::table('order_items')->insert([
                'order_id' => $orderId,
                'item_key' => "{$menu->category_id}-{$menu->id}",
                'menu_item_id' => $menu->id,
                'name' => $menu->name,
                'quantity' => $quantity,
                'price_per_quantity' => $menu->regular_price,
                'hpp_cost' => $menu->hpp_cost,
                'price' => (float) $menu->regular_price * $quantity,
                'created_at' => $at,
            ]);
        }

        $stamp->forceFill([
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'created_by' => $stamp->created_by ?? $this->pick($random, $this->cashierIds),
        ])->save();
    }

    /**
     * The order a reward went out with: its Promo loyalty menu, free, with
     * the promo's choices picked (none when the reward has no promo menu).
     * Named as the POS names a redemption: "Promo loyalty 5 stamp (Americano)".
     */
    private function giveRedemptionOrder(LoyaltyRedemption $redemption): void
    {
        $random = new Randomizer(new Mt19937($redemption->id));
        $reward = $redemption->reward;
        $promo = $reward?->promo_menu_item_id
            ? DB::table('menu_items')->where('id', $reward->promo_menu_item_id)->first(['id', 'name'])
            : null;
        $picks = collect($promo ? $this->picksOf($promo->id, $random) : [])->groupBy('id');
        $lineName = $promo->name ?? $reward?->reward_name ?? 'Hadiah loyalty';

        $at = $redemption->redeemed_at;
        [$orderId] = $this->insertOrder($redemption->customer, $at, 0, 'Tunai');

        $lineId = DB::table('order_items')->insertGetId([
            'order_id' => $orderId,
            'item_key' => sprintf('loyalty-%d-%d-1', $reward?->stamps_required ?? 0, $promo->id ?? 0),
            'menu_item_id' => $promo?->id,
            'name' => $lineName,
            'variant' => $reward?->reward_name,
            'quantity' => 1,
            'price_per_quantity' => 0,
            'hpp_cost' => $picks->flatten()->sum(fn (object $menu) => (float) $menu->hpp_cost),
            'discount_percent' => 100,
            'discount_amount' => $picks->flatten()->sum(fn (object $menu) => (float) $menu->regular_price),
            'price' => 0,
            'created_at' => $at,
        ]);

        foreach ($picks as $sameMenu) {
            DB::table('order_item_bundle_choices')->insert([
                'order_item_id' => $lineId,
                'menu_item_id' => $sameMenu->first()->id,
                'menu_item_name' => $sameMenu->first()->name,
                'quantity' => $sameMenu->count(),
                'created_at' => $at,
            ]);
        }

        $picked = $picks->map(fn (Collection $sameMenu) => $sameMenu->count() > 1
            ? "{$sameMenu->count()}x {$sameMenu->first()->name}"
            : $sameMenu->first()->name)->implode(', ');

        $redemption->forceFill([
            'order_id' => $orderId,
            'menu_item_id' => $promo?->id,
            'menu_name' => mb_substr($picked !== '' ? "{$lineName} ({$picked})" : $lineName, 0, 120),
            'redeemed_by' => $redemption->redeemed_by ?? $this->pick($random, $this->cashierIds),
        ])->save();
    }

    /**
     * A POS order of $customer at $at, numbered like the POS numbers it:
     * the month's highest YYMM-NNNN code plus one.
     *
     * @return array{0: int, 1: string} [order id, order code]
     */
    private function insertOrder(LoyaltyCustomer $customer, CarbonInterface $at, float $total, string $paymentMethod): array
    {
        $prefix = $at->format('ym');
        $lastSequence = (int) DB::table('orders')
            ->whereRaw('order_code REGEXP ?', ["^{$prefix}-[0-9]{4}$"])
            ->max(DB::raw('CAST(SUBSTRING(order_code, 6, 4) AS UNSIGNED)'));
        $code = sprintf('%s-%04d', $prefix, $lastSequence + 1);

        $id = DB::table('orders')->insertGetId([
            'order_code' => $code,
            'customer_name' => $customer->customer_name ?: 'Pelanggan',
            'customer_phone' => $this->localNumber($customer->phone_number),
            'order_type' => self::ORDER_TYPE,
            'order_status' => self::ORDER_STATUS,
            'order_date' => $at,
            'total' => $total,
            'tax' => 0,
            'total_with_tax' => $total,
            'payment_method' => $paymentMethod,
            'note' => self::NOTE,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        return [$id, $code];
    }

    /**
     * The orders of an earlier run, unlinked from their stamps and
     * redemptions first so those get theirs again. The cashier stays.
     */
    private function removeDemoOrders(): void
    {
        $orderIds = DB::table('orders')->where('note', self::NOTE)->pluck('id');

        LoyaltyStamp::query()->whereIn('order_id', $orderIds)->update(['order_id' => null, 'order_code' => null]);
        LoyaltyRedemption::query()->whereIn('order_id', $orderIds)->update(['order_id' => null, 'menu_item_id' => null, 'menu_name' => null]);
        DB::table('orders')->whereIn('id', $orderIds)->delete();
    }

    /**
     * Menus a customer can buy (not Kategori Promo, not catering), with a
     * price of at least MIN_MENU_PRICE.
     *
     * @return Collection<int, object{id: int, category_id: int, name: string, regular_price: string, hpp_cost: string}>
     */
    private function sellableMenus(): Collection
    {
        $menus = DB::table('menu_items as mi')
            ->join('categories as c', 'c.id', '=', 'mi.category_id')
            ->join('menu_item_prices as p', 'p.menu_item_id', '=', 'mi.id')
            ->where('c.is_bundle', false)
            ->where('c.is_active', true)
            ->where('c.name', 'not like', '%catering%')
            ->where('mi.is_available', true)
            ->where('p.regular_price', '>=', self::MIN_MENU_PRICE)
            ->orderBy('mi.id')
            ->get(['mi.id', 'mi.category_id', 'mi.name', 'p.regular_price', 'p.hpp_cost']);

        if ($menus->isEmpty()) {
            throw new RuntimeException('Nota demo memerlukan menu POS yang punya harga.');
        }

        return $menus;
    }

    /**
     * What the cashier picks in a promo menu: for each of its choices, as
     * many menus as the choice's quantity, from the menus listed for it or,
     * when none are listed, from its category (as the POS offers them).
     *
     * @return list<object{id: int, name: string, regular_price: string|null, hpp_cost: string|null}>
     */
    private function picksOf(int $promoMenuId, Randomizer $random): array
    {
        $choices = DB::table('menu_item_bundle_choices')->where('bundle_menu_item_id', $promoMenuId)
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'category_id', 'quantity']);

        $picks = [];
        foreach ($choices as $choice) {
            $listed = DB::table('menu_item_bundle_choice_menus')->where('bundle_choice_id', $choice->id)->pluck('menu_item_id');
            $options = DB::table('menu_items as mi')
                ->leftJoin('menu_item_prices as p', 'p.menu_item_id', '=', 'mi.id')
                ->when(
                    $listed->isNotEmpty(),
                    fn ($query) => $query->whereIn('mi.id', $listed),
                    fn ($query) => $query->where('mi.category_id', $choice->category_id),
                )
                ->orderBy('mi.id')
                ->get(['mi.id', 'mi.name', 'p.regular_price', 'p.hpp_cost']);

            for ($unit = 0; $unit < (int) $choice->quantity; $unit++) {
                if ($menu = $this->pick($random, $options)) {
                    $picks[] = $menu;
                }
            }
        }

        return $picks;
    }

    /**
     * The POS cashiers, or every POS user when there is no cashier.
     *
     * @return Collection<int, int>
     */
    private function cashierIds(): Collection
    {
        $cashiers = DB::table('users')->where('role', 'Cashier')->orderBy('id')->pluck('id');

        return $cashiers->isNotEmpty() ? $cashiers : DB::table('users')->orderBy('id')->pluck('id');
    }

    /**
     * One of $items, the same one for the same seed; null when empty.
     *
     * @template TItem
     *
     * @param  Collection<int, TItem>  $items
     * @return TItem|null
     */
    private function pick(Randomizer $random, Collection $items): mixed
    {
        return $items->isEmpty() ? null : $items->values()->get($random->getInt(0, $items->count() - 1));
    }

    /**
     * 6281234567890 -> 081234567890, the number as a cashier types it.
     */
    private function localNumber(string $stored): string
    {
        return str_starts_with($stored, '62') ? '0'.substr($stored, 2) : $stored;
    }
}
