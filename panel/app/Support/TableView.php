<?php

declare(strict_types=1);

namespace NimVor\Support;

use NimVor\Http\Request;

/**
 * Server-side sorting and paging of a list that is already complete in memory (what the runtime reports).
 * Only the columns named by the caller can be sorted by, and only the listed page sizes are accepted.
 */
final class TableView
{
    public const SIZES = [12, 25, 50, 100];

    /** @param list<array<string, mixed>> $rows this page's rows */
    private function __construct(
        public readonly array $rows,
        public readonly string $sort,
        public readonly string $dir,
        public readonly int $per,
        public readonly int $page,
        public readonly int $pages,
        public readonly int $total,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, \Closure(array<string, mixed>): (int|float|string)> $columns sortable columns
     */
    public static function of(array $rows, Request $request, array $columns, int $defaultPer = 25): self
    {
        $sort = (string) $request->query('sort', '');
        $sort = isset($columns[$sort]) ? $sort : ''; // '': the order the list came in
        $dir = $request->query('dir', '') === 'desc' ? 'desc' : 'asc';
        $per = (int) $request->query('per', 0);
        $per = in_array($per, self::SIZES, true) ? $per : $defaultPer;

        if (isset($columns[$sort])) {
            $value = $columns[$sort];
            usort($rows, static function (array $a, array $b) use ($value, $dir): int {
                $x = $value($a);
                $y = $value($b);
                $order = is_string($x) || is_string($y) ? strnatcasecmp((string) $x, (string) $y) : $x <=> $y;
                return $dir === 'desc' ? -$order : $order;
            });
        }
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $per));
        $page = max(1, min($pages, (int) $request->query('page', 1)));
        return new self(array_slice($rows, ($page - 1) * $per, $per), $sort, $dir, $per, $page, $pages, $total);
    }

    /** The query for another page or order, keeping the filters. @param array<string, string> $keep @return array<string, string|int> */
    public function query(array $keep, ?int $page = null, ?string $sort = null): array
    {
        $dir = $this->dir;
        if ($sort !== null) {
            $dir = $sort === $this->sort && $this->dir === 'asc' ? 'desc' : 'asc';
        }
        $order = ($sort ?? $this->sort) !== '' ? ['sort' => $sort ?? $this->sort, 'dir' => $dir] : [];
        return array_filter($keep, static fn (string $v): bool => $v !== '') + $order + ['per' => $this->per, 'page' => $page ?? ($sort !== null ? 1 : $this->page)];
    }
}
