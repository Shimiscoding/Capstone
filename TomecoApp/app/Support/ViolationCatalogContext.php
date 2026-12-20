<?php

namespace App\Support;

use Illuminate\Http\Request;

class ViolationCatalogContext
{
    /** Keep list filters on saves without accepting an arbitrary redirect URL. */
    public static function query(Request $request, string $catalog): array
    {
        $query = ['catalog' => $catalog];
        $search = $request->query('search');
        if (is_string($search) && ($search = trim(mb_substr($search, 0, 255))) !== '') {
            $query['search'] = $search;
        }

        if ($catalog === 'sections' && ($category = self::positiveInteger($request->query('category'))) !== null) {
            $query['category'] = $category;
        }

        if (($page = self::positiveInteger($request->query('page'))) !== null && $page > 1) {
            $query['page'] = $page;
        }

        return $query;
    }

    private static function positiveInteger(mixed $value): ?int
    {
        $integer = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        return $integer === false ? null : $integer;
    }
}
