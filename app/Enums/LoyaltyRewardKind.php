<?php

namespace App\Enums;

/**
 * What a reward is, for the stamp card's pictures (loyalty_rewards.kind):
 * the slots leading to a reward show photos of its kind
 * (config loyalty.stamp_images), and its own slot the printed roti kukus or
 * cup (public/images/card). Other keeps the sunburst with its name.
 */
enum LoyaltyRewardKind: string
{
    case Bun = 'bun';
    case Drink = 'drink';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Bun => 'Roti',
            self::Drink => 'Minuman',
            self::Other => 'Lainnya',
        };
    }

    /**
     * The picture printed on the reward's own slot (public/images/card).
     */
    public function cardPicture(): ?string
    {
        return match ($this) {
            self::Bun => 'roti-kukus',
            self::Drink => 'minuman',
            self::Other => null,
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $kind) => ['value' => $kind->value, 'label' => $kind->label()], self::cases());
    }
}
