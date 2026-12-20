<?php

namespace App\Services;

use App\Models\ViolationIssued;
use Illuminate\Support\Facades\Schema;

class ViolationCatalog
{
    public const COMMON_GROUPS = [
        'Driving without D/L', 'Unregistered Vehicle', 'Illegal parking',
        'Disregarding Traffic Sign', 'Obstruction', 'Truck Ban',
        'Operating Along National Highway', 'No helmet', 'Defective Head Light',
        'Anti-Littering', 'Anti-Smoking', 'Anti-Urinating and Defecating',
    ];

    public static function groupFor(string $label): string
    {
        $normalized = strtolower(trim(preg_replace('/\s+/', ' ', $label)));

        return match ($normalized) {
            'no helmet' => 'No helmet',
            'illegal parking' => 'Illegal parking',
            'no driver\'s license', 'no drivers license', 'driving without d/l' => 'Driving without D/L',
            'unregistered vehicle' => 'Unregistered Vehicle',
            'disregarding traffic sign' => 'Disregarding Traffic Sign',
            'obstruction', 'road obstruction' => 'Obstruction',
            'truck ban' => 'Truck Ban',
            'operating along national highway' => 'Operating Along National Highway',
            'defective headlight', 'defective head light' => 'Defective Head Light',
            default => collect(self::COMMON_GROUPS)->first(fn ($group) => strtolower($group) === $normalized) ?? trim($label),
        };
    }

    /** Only split the old checkbox format when EVERY item is a known form option. */
    public static function legacyLabels(string $text): array
    {
        $currentLabels = Schema::hasColumn('violation_issued', 'label')
            ? ViolationIssued::query()->pluck('label')->map(fn ($label) => mb_strtolower(trim($label)))
            : collect();
        // An edited category name can itself contain a comma.
        if ($currentLabels->contains(mb_strtolower(trim($text)))) {
            return [trim($text)];
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', $text))));
        $known = collect($parts)->every(fn ($part) => in_array(self::groupFor($part), self::COMMON_GROUPS, true)
            || $currentLabels->contains(mb_strtolower($part)));

        return $known && count($parts) > 1 ? array_values(array_unique($parts)) : [trim($text)];
    }

    public static function formOptionFor(string $label): ViolationIssued
    {
        $group = self::groupFor($label);

        // Earlier schema migrations use this helper before form_key exists.
        $hasFormKey = Schema::hasColumn('violation_issued', 'form_key');
        $option = ViolationIssued::query()
            ->where(fn ($query) => $query->whereRaw('LOWER(label) = ?', [mb_strtolower($group)])
                ->when($hasFormKey, fn ($query) => $query->orWhereRaw('LOWER(form_key) = ?', [mb_strtolower($group)])))
            ->first();

        return $option ?? ViolationIssued::query()
            ->where(fn ($query) => $query->where('label', 'Others')
                ->when($hasFormKey, fn ($query) => $query->orWhere('form_key', 'Others')))
            ->firstOrFail();
    }

    public static function defaultGroupFor(object $type): string
    {
        if (isset($type->section_id)) {
            return $type->formOption->label;
        }
        if ($type->section_number === null) {
            return self::groupFor($type->description);
        }
        if ($type->ordinance_code !== 'CO 2000-01') {
            return 'Others';
        }

        return match ((string) $type->section_number) {
            '7' => 'Illegal parking', '16' => 'Obstruction', '19' => 'Unregistered Vehicle',
            '20' => 'Driving without D/L', '38', '42', '43', '44' => 'Disregarding Traffic Sign',
            default => 'Others',
        };
    }
}
