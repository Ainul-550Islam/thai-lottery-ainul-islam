<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\History;

/**
 * One page of Results History: the rows, how many rows match in total, and the
 * query that produced them (echoed back so the page can render its own controls
 * from the response alone).
 */
final class HistoryPage
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function __construct(
        public readonly HistoryQuery $query,
        public readonly array $rows,
        public readonly int $total,
    ) {}

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->query->perPage)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->query->toArray() + [
            'total' => $this->total,
            'lastPage' => $this->lastPage(),
            'rows' => $this->rows,
        ];
    }
}
