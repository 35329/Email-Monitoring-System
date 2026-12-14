<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Paging and sorting per the contract: {data, meta:{page, per_page, total}}. */
final class Listing
{
    /**
     * @param  array<string, string>  $sortable  API sort name => SQL column
     * @param  callable(mixed): array  $present
     */
    public static function page(Request $request, Builder $query, array $sortable, string $defaultSort, callable $present): array
    {
        $perPage = max(1, min(100, (int) ($request->query('per_page') ?: 25)));
        $page = max(1, (int) ($request->query('page') ?: 1));

        $sort = (string) ($request->query('sort') ?: $defaultSort);
        $desc = str_starts_with($sort, '-');
        $field = ltrim($sort, '-');
        if (! array_key_exists($field, $sortable)) {
            throw new ApiException(400, 'bad_request', "Unknown sort field \"{$field}\".");
        }

        $total = (clone $query)->toBase()->getCountForPagination();
        $rows = $query
            ->orderBy($sortable[$field], $desc ? 'desc' : 'asc')
            ->orderBy($query->getModel()->getQualifiedKeyName(), $desc ? 'desc' : 'asc')
            ->forPage($page, $perPage)
            ->get();

        return [
            'data' => $rows->map($present)->values()->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ];
    }

    /** Escape LIKE wildcards in user text. */
    public static function like(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }

    /** "true"/"1" -> true, "false"/"0" -> false, anything else -> null. */
    public static function bool(mixed $value): ?bool
    {
        return match (is_string($value) ? strtolower($value) : $value) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => null,
        };
    }
}
