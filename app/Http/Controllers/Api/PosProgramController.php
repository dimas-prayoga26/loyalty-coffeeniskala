<?php

namespace App\Http\Controllers\Api;

use App\Enums\LoyaltyRewardKind;
use App\Exceptions\LoyaltyRuleException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticatePosApi;
use App\Models\LoyaltyCustomer;
use App\Models\LoyaltyOutlet;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Models\LoyaltyRewardMenu;
use App\Models\LoyaltyStamp;
use App\Services\Loyalty\ActivityLog;
use App\Services\Loyalty\LoyaltyCustomerSummary;
use App\Services\Loyalty\StampCardProgram;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * /api/pos/program and /api/pos/rewards: Program Promo → Stamp Card in the
 * POS (pos-backend lets admins only). The stamp card is one for every
 * outlet: its rules and rewards are changed from the HQ outlet only
 * (refused with reason not_hq elsewhere); every outlet picks the menu its
 * own POS gives for a reward. Every answer is the whole program, as the
 * calling outlet sees it, except the histories (GET /api/pos/stamps and
 * /api/pos/redemptions, all outlets unless ?outlet=<code>).
 */
class PosProgramController extends Controller
{
    /**
     * GET /api/pos/program: the stamp card, its rules and its rewards.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(StampCardProgram::summary(AuthenticatePosApi::outlet($request)));
    }

    /**
     * PUT /api/pos/program { active?, stamps_per_card?, min_order_total?,
     * max_stamps_per_day?, card_valid_months? } (HQ): switches the stamp
     * card on or off and sets its rules. Stamps per card counts for cards
     * started from now; it can't go below a reward's stamp.
     */
    public function update(Request $request): JsonResponse
    {
        $this->refuseUnlessHq($request);

        $limits = StampCardProgram::LIMITS;
        $data = $request->validate([
            'active' => ['sometimes', 'boolean'],
            ...collect($limits)
                ->map(fn (array $range) => ['sometimes', 'integer', 'min:'.$range[0], 'max:'.$range[1]])
                ->all(),
        ], [
            'stamps_per_card.*' => "Stamp per kartu harus {$limits['stamps_per_card'][0]} sampai {$limits['stamps_per_card'][1]}.",
            'min_order_total.*' => 'Minimal belanja tidak valid.',
            'max_stamps_per_day.*' => "Maksimal stamp per hari harus {$limits['max_stamps_per_day'][0]} sampai {$limits['max_stamps_per_day'][1]} (0 = tanpa batas).",
            'card_valid_months.*' => "Masa berlaku kartu harus {$limits['card_valid_months'][0]} sampai {$limits['card_valid_months'][1]} bulan.",
        ]);

        if (isset($data['stamps_per_card'])) {
            $beyond = LoyaltyReward::query()
                ->where('is_active', true)
                ->where('stamps_required', '>', $data['stamps_per_card'])
                ->orderBy('stamps_required')
                ->first();
            if ($beyond !== null) {
                throw ValidationException::withMessages([
                    'stamps_per_card' => "{$beyond->reward_name} ada di stamp ke-{$beyond->stamps_required}. Pindahkan atau hapus hadiah itu dulu.",
                ]);
            }
        }

        $program = StampCardProgram::program();
        $wasActive = $program->is_active;
        $rulesBefore = StampCardProgram::rules($program);

        DB::transaction(function () use ($data): void {
            // A switched-off reward past the card's new end leaves the card
            // (the cards that started with it keep it).
            if (isset($data['stamps_per_card'])) {
                LoyaltyReward::query()
                    ->where('is_active', false)
                    ->where('stamps_required', '>', $data['stamps_per_card'])
                    ->update(['stamps_required' => null]);
            }
            if (array_key_exists('active', $data)) {
                StampCardProgram::setActive((bool) $data['active']);
            }
            StampCardProgram::updateRules($data);
        });
        ActivityLog::programChanged($wasActive, $rulesBefore);

        return $this->show($request);
    }

    /**
     * POST /api/pos/rewards { stamps, label, short?, kind? } (HQ): a new
     * reward, on cards started from now. None once the card's last stamp
     * has an active one: the card is full (move a reward or add stamps to it
     * first). A switched-off reward on its stamp gives the stamp up.
     */
    public function storeReward(Request $request): JsonResponse
    {
        $this->refuseUnlessHq($request);
        $this->refuseWhenCardFull();

        $data = $request->validate([
            'stamps' => $this->stampRules(),
            'label' => ['required', 'string', 'max:100'],
            'short' => ['nullable', 'string', 'max:30'],
            'kind' => ['nullable', Rule::enum(LoyaltyRewardKind::class)],
        ], $this->stampMessages());

        $reward = DB::transaction(function () use ($data): LoyaltyReward {
            $this->releaseStamp((int) $data['stamps']);

            return LoyaltyReward::create([
                'stamps_required' => $data['stamps'],
                'reward_name' => trim($data['label']),
                'short_name' => isset($data['short']) ? trim($data['short']) : null,
                'kind' => $data['kind'] ?? LoyaltyRewardKind::Other,
                'is_active' => true,
            ]);
        });
        ActivityLog::rewardAdded($reward);

        return response()->json(StampCardProgram::summary(AuthenticatePosApi::outlet($request)), 201);
    }

    /**
     * PUT /api/pos/rewards/{reward} { active?, label?, short?, kind?,
     * stamps?, promo_menu_item_id? }: the reward itself is HQ's to change
     * (switch on or off, rename, move to another stamp for cards started
     * from now); promo_menu_item_id, the menu Tukar gives at the calling
     * outlet (pos-backend checks it is one of its Promo loyalty menus; null:
     * none), is every outlet's own. Switched off, a reward keeps its stamp
     * until another reward takes it; switched back on without one, it needs
     * a free stamp (stamps) on a card not full yet.
     */
    public function updateReward(Request $request, LoyaltyReward $reward): JsonResponse
    {
        $outlet = AuthenticatePosApi::outlet($request);
        if ($request->hasAny(['active', 'label', 'short', 'kind', 'stamps'])) {
            $this->refuseUnlessHq($request);
        }

        $data = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'label' => ['sometimes', 'string', 'max:100'],
            'short' => ['sometimes', 'nullable', 'string', 'max:30'],
            'kind' => ['sometimes', Rule::enum(LoyaltyRewardKind::class)],
            'stamps' => ['sometimes', ...array_slice($this->stampRules($reward), 1)],
            'promo_menu_item_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            // The menu's name in that POS, for the activity log only.
            'promo_menu_name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ], $this->stampMessages());

        $isBackOnCard = $reward->stamps_required === null && ($data['active'] ?? $reward->is_active);
        if ($isBackOnCard) {
            if (! isset($data['stamps'])) {
                throw ValidationException::withMessages(['stamps' => 'Pilih stamp untuk hadiah ini.']);
            }
            $this->refuseWhenCardFull($reward);
        }

        $before = $reward->only(['is_active', 'reward_name', 'short_name', 'kind', 'stamps_required']);
        $menuBefore = $reward->menus()->where('loyalty_outlet_id', $outlet->id)->value('menu_item_id');

        DB::transaction(function () use ($data, $reward, $outlet): void {
            if (array_key_exists('promo_menu_item_id', $data)) {
                $this->setRewardMenu($reward, $outlet, $data['promo_menu_item_id']);
            }
            if (isset($data['stamps'])) {
                $this->releaseStamp((int) $data['stamps'], $reward);
            }

            $reward->fill(array_filter([
                'is_active' => array_key_exists('active', $data) ? (bool) $data['active'] : null,
                'reward_name' => isset($data['label']) ? trim($data['label']) : null,
                'kind' => $data['kind'] ?? null,
                'stamps_required' => $data['stamps'] ?? null,
            ], fn ($value) => $value !== null));
            if (array_key_exists('short', $data)) {
                $reward->short_name = $data['short'] !== null ? trim($data['short']) : null;
            }
            $reward->save();
        });

        if (array_key_exists('promo_menu_item_id', $data)) {
            $menuAfter = $data['promo_menu_item_id'] !== null ? (int) $data['promo_menu_item_id'] : null;
            if ($menuAfter !== ($menuBefore !== null ? (int) $menuBefore : null)) {
                ActivityLog::rewardMenuChanged($reward, $menuAfter, $data['promo_menu_name'] ?? null);
            }
        }
        ActivityLog::rewardChanged($reward, $before);

        return $this->show($request);
    }

    /**
     * DELETE /api/pos/rewards/{reward} (HQ): a reward never handed over.
     * One that was stays in the history; it can only be switched off.
     */
    public function destroyReward(Request $request, LoyaltyReward $reward): JsonResponse
    {
        $this->refuseUnlessHq($request);

        if ($reward->redemptions()->exists()) {
            return $this->refused(LoyaltyRuleException::rewardInUse($reward->reward_name));
        }

        $reward->delete();
        ActivityLog::rewardDeleted($reward);

        return $this->show($request);
    }

    /**
     * GET /api/pos/redemptions?page=&per_page=&q=&outlet=: the rewards
     * handed over at every outlet (or the one with code ?outlet), newest
     * first (Program Promo → Riwayat). q: the customer's phone, code or name.
     */
    public function redemptions(Request $request): JsonResponse
    {
        $data = $this->validateHistory($request);
        $search = trim((string) ($data['q'] ?? ''));

        $page = LoyaltyRedemption::query()
            ->with([
                'customer:id,customer_code,customer_name,phone_number',
                'card:id,card_number,slots,reward_slots',
                'reward:id,stamps_required,reward_name',
                'outlet:id,code,name',
            ])
            ->when($search !== '', fn ($query) => $query->whereHas(
                'customer',
                fn ($customer) => $this->matchCustomer($customer, $search),
            ))
            ->when(isset($data['outlet']), fn ($query) => $query->whereRelation('outlet', 'code', $data['outlet']))
            ->orderByDesc('redeemed_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20, ['*'], 'page', $data['page'] ?? 1);

        $rewards = StampCardProgram::rewards(all: true);

        return response()->json([
            'data' => $page->getCollection()->map(fn (LoyaltyRedemption $redemption) => [
                'id' => $redemption->id,
                'redeemed_at' => $redemption->redeemed_at?->toIso8601String(),
                'customer' => [
                    'code' => $redemption->customer?->customer_code,
                    'name' => $redemption->customer?->customer_name,
                    'phone' => $redemption->customer?->phone_number,
                ],
                'reward' => [
                    'id' => (int) $redemption->reward_id,
                    'stamps' => $this->stampOnCard($redemption, $rewards),
                    'label' => $redemption->reward?->reward_name,
                ],
                'menu_name' => $redemption->menu_name,
                'order' => $redemption->order_id || $redemption->order_code
                    ? ['id' => $redemption->order_id ? (int) $redemption->order_id : null, 'code' => $redemption->order_code]
                    : null,
                'cashier' => $redemption->cashier_name,
                'outlet' => $redemption->outlet?->toSummary(),
            ])->values(),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /**
     * GET /api/pos/members?page=&per_page=&q=: the stamp card members, most
     * stamps first (then the latest stamp): all the stamps each has earned
     * at every outlet, their card now and the rewards handed over or ready
     * to hand over.
     */
    public function members(Request $request): JsonResponse
    {
        $data = $this->validateHistory($request);
        $search = trim((string) ($data['q'] ?? ''));

        $page = LoyaltyCustomer::query()
            ->withCount(['stamps', 'redemptions'])
            ->withMax('stamps', 'stamped_at')
            ->with(['cards' => fn ($query) => $query->orderBy('id'), 'cards.redemptions.reward'])
            ->when($search !== '', fn ($query) => $this->matchCustomer($query, $search))
            ->orderByDesc('stamps_count')
            ->orderByDesc('stamps_max_stamped_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20, ['*'], 'page', $data['page'] ?? 1);

        $rewards = StampCardProgram::rewards(all: true);

        return response()->json([
            'data' => $page->getCollection()
                ->map(fn (LoyaltyCustomer $customer) => LoyaltyCustomerSummary::memberRow($customer, $rewards))
                ->values(),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /**
     * POST /api/pos/members/{customer}/reset-pin: a member forgot their PIN
     * (Member Stamp Card → Reset PIN, admins of any outlet). Their PIN is
     * the last 4 digits of their number again, to be replaced on their
     * next visit.
     */
    public function resetMemberPin(LoyaltyCustomer $customer): JsonResponse
    {
        $customer->resetPin();
        ActivityLog::record('member.pin_reset', "PIN member {$customer->customer_name} ({$customer->customer_code}) direset");

        return response()->json(['id' => $customer->id, 'own_pin' => false]);
    }

    /**
     * GET /api/pos/stamps?page=&per_page=&q=&outlet=: the stamps given at
     * every outlet (or the one with code ?outlet), newest first, with the
     * order that earned each and its cashier, as the outlet's POS sent them.
     * One given without an order (loyalty:give-stamps) has none.
     */
    public function stamps(Request $request): JsonResponse
    {
        $data = $this->validateHistory($request);
        $search = trim((string) ($data['q'] ?? ''));

        $page = LoyaltyStamp::query()
            ->with([
                'card:id,loyalty_customer_id,card_number',
                'card.customer:id,customer_code,customer_name,phone_number',
                'outlet:id,code,name',
            ])
            ->when($search !== '', fn ($query) => $query->whereHas(
                'card.customer',
                fn ($customer) => $this->matchCustomer($customer, $search),
            ))
            ->when(isset($data['outlet']), fn ($query) => $query->whereRelation('outlet', 'code', $data['outlet']))
            ->orderByDesc('stamped_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20, ['*'], 'page', $data['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map(fn (LoyaltyStamp $stamp) => [
                'id' => $stamp->id,
                'stamped_at' => $stamp->stamped_at?->toIso8601String(),
                'stamp_number' => $stamp->stamp_number,
                'card_number' => $stamp->card?->card_number,
                'customer' => [
                    'code' => $stamp->card?->customer?->customer_code,
                    'name' => $stamp->card?->customer?->customer_name,
                    'phone' => $stamp->card?->customer?->phone_number,
                ],
                'order' => $stamp->order_id || $stamp->order_code
                    ? ['id' => $stamp->order_id ? (int) $stamp->order_id : null, 'code' => $stamp->order_code]
                    : null,
                'cashier' => $stamp->cashier_name,
                'outlet' => $stamp->outlet?->toSummary(),
            ])->values(),
            'meta' => $this->pageMeta($page),
        ]);
    }

    /**
     * The stamp the redeemed reward is on for its card.
     *
     * @param  Collection<int, array{id: int, stamps: int}>  $rewards
     */
    private function stampOnCard(LoyaltyRedemption $redemption, Collection $rewards): int
    {
        $onCard = $redemption->card ? StampCardProgram::rewardsOf($redemption->card, $rewards) : collect();

        return (int) ($onCard->firstWhere('id', $redemption->reward_id)['stamps'] ?? $redemption->reward?->stamps_required);
    }

    /**
     * @throws LoyaltyRuleException
     */
    private function refuseUnlessHq(Request $request): void
    {
        if (! AuthenticatePosApi::outlet($request)->is_hq) {
            throw LoyaltyRuleException::notHq();
        }
    }

    /**
     * The menu $outlet's POS gives for $reward; null: none.
     */
    private function setRewardMenu(LoyaltyReward $reward, LoyaltyOutlet $outlet, ?int $menuItemId): void
    {
        if ($menuItemId === null) {
            $reward->menus()->where('loyalty_outlet_id', $outlet->id)->delete();

            return;
        }

        LoyaltyRewardMenu::query()->updateOrCreate(
            ['loyalty_reward_id' => $reward->id, 'loyalty_outlet_id' => $outlet->id],
            ['menu_item_id' => $menuItemId],
        );
    }

    /**
     * A reward's stamp: on a card of today's size, and not one another
     * reward is on already.
     *
     * @return list<mixed>
     */
    private function stampRules(?LoyaltyReward $ignore = null): array
    {
        return [
            'required', 'integer', 'min:1', 'max:'.StampCardProgram::stampsPerCard(),
            // Taken by an active reward; a switched-off one gives it up (releaseStamp).
            Rule::unique('loyalty_rewards', 'stamps_required')->where('is_active', true)->ignore($ignore?->id),
        ];
    }

    /**
     * A reward goes on $stamps: a switched-off one there leaves the card. Its
     * history stays: the cards that started with it keep it on its stamp
     * (reward_slots), and it can go back on another stamp.
     */
    private function releaseStamp(int $stamps, ?LoyaltyReward $except = null): void
    {
        LoyaltyReward::query()
            ->where('stamps_required', $stamps)
            ->where('is_active', false)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except->id))
            ->update(['stamps_required' => null]);
    }

    /**
     * No reward is added (or put back) once the card's last stamp has an
     * active one: the card is full.
     *
     * @throws ValidationException
     */
    private function refuseWhenCardFull(?LoyaltyReward $except = null): void
    {
        $lastStamp = StampCardProgram::stampsPerCard();
        $isFull = LoyaltyReward::query()
            ->where('is_active', true)
            ->where('stamps_required', '>=', $lastStamp)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except->id))
            ->exists();

        if ($isFull) {
            throw ValidationException::withMessages([
                'stamps' => "Kartu sudah penuh: stamp ke-{$lastStamp} sudah ada hadiahnya.",
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function stampMessages(): array
    {
        return [
            'stamps.unique' => 'Sudah ada hadiah untuk stamp ke-:input.',
            'stamps.max' => 'Stamp hadiah maksimal :max (isi satu kartu).',
        ];
    }

    /**
     * @return array{page?: int, per_page?: int, q?: string|null, outlet?: string}
     */
    private function validateHistory(Request $request): array
    {
        return $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:50'],
            'outlet' => ['sometimes', 'string', 'max:20'],
        ]);
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $page
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    private function pageMeta(LengthAwarePaginator $page): array
    {
        return [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ];
    }

    private function refused(LoyaltyRuleException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
    }

    /**
     * Code or name containing $search, or a phone containing its digits
     * (typed 08..., stored 628...).
     */
    private function matchCustomer(Builder $query, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $digits = preg_replace('/\D/', '', $search);
        $phone = str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits;

        $query->where(fn ($where) => $where
            ->where('customer_code', 'like', $like)
            ->orWhere('customer_name', 'like', $like)
            ->when($digits !== '', fn ($or) => $or->orWhere('phone_number', 'like', '%'.$phone.'%')));
    }
}
