<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class ManagementList
{
    /** @param list<string> $searchColumns */
    public static function paginate(Builder $query, array $filters, array $searchColumns, string $statusColumn = 'status'): LengthAwarePaginator
    {
        $search = $filters['q'] ?? null;
        if ($search !== null) {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $grammar = $query->getQuery()->getGrammar();

            $query->where(function (Builder $nested) use ($searchColumns, $pattern, $grammar): void {
                foreach ($searchColumns as $column) {
                    $nested->orWhereRaw("LOWER({$grammar->wrap($column)}) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
                }
            });
        }

        $status = $filters['status'] ?? null;
        if ($status !== null) {
            $query->where($statusColumn, $status === 'active');
        }

        return $query->orderBy('name')->orderBy('id')->paginate(15)->appends(array_filter([
            'q' => $search,
            'status' => $status,
        ], fn ($value): bool => $value !== null));
    }
}
