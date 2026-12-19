<?php

namespace App\Services;

use Illuminate\Validation\Rule;

final class WeddingWishAvatar
{
    public static function rules(): array
    {
        return [
            'avatar' => ['sometimes', 'nullable', 'array:skin,hair,hair_color,outfit', 'min:4'],
            'avatar.skin' => ['required_with:avatar', Rule::in(['porcelain', 'golden', 'umber', 'deep'])],
            'avatar.hair' => ['required_with:avatar', Rule::in([
                'crop', 'bob', 'waves', 'bun', 'side_part', 'curls_glasses', 'quiff', 'swept_beard',
                'space_buns', 'braids', 'ponytail', 'curly_bob', 'buzz_cut', 'curtains', 'spikes', 'high_curls',
            ])],
            'avatar.hair_color' => ['required_with:avatar', Rule::in(['espresso', 'chestnut', 'honey', 'silver'])],
            'avatar.outfit' => ['required_with:avatar', Rule::in(['rose', 'jade', 'sky', 'plum', 'gold', 'navy'])],
        ];
    }

    public static function encode(?array $avatar): ?string
    {
        return $avatar === null ? null : json_encode($avatar, JSON_THROW_ON_ERROR);
    }

    public static function decode(?string $avatar): ?array
    {
        return $avatar === null ? null : json_decode($avatar, true, 512, JSON_THROW_ON_ERROR);
    }
}
