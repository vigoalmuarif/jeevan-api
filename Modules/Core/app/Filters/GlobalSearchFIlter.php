<?php

namespace Modules\Core\Filters;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

class GlobalSearchFilter implements Filter
{
    public function __construct(private readonly array $columns) {}

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $raw);
        $keyword = '%'.$escaped.'%';
        $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        $query->where(function (Builder $q) use ($keyword, $operator) {
            $grammar = $q->getGrammar();
            foreach ($this->columns as $column) {
                $wrapped = $grammar->wrap($column);
                $q->orWhereRaw("{$wrapped} {$operator} ? ESCAPE '\\'", [$keyword]);
            }
        });
    }
}
