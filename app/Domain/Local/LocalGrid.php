<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Local;

/**
 * A ranking grid: the business's Google Maps position for one keyword at
 * size × size points around the centre, `spacing` metres apart. Points are
 * numbered row by row from the north-west corner.
 */
final readonly class LocalGrid
{
    public const array SIZES = [3, 5, 7];
    public const array SPACINGS = [250 => '250 m', 500 => '500 m', 1000 => '1 km', 2000 => '2 km', 5000 => '5 km'];
    private const float METRES_PER_DEGREE = 111320.0;

    /**
     * @param array<int, ?int> $positions point index => position (null = not in the results); missing = not checked yet
     * @param array<int, list<array{cid: ?string, title: string, position: int}>> $rivals
     *        point index => the local pack's top three results, when the provider sent them
     */
    public function __construct(
        public int $keywordId,
        public string $checkedOn,
        public int $size,
        public int $spacing,
        public LocalArea $center,
        public array $positions,
        public string $status = 'done',
        public array $rivals = [],
    ) {}

    public function points(): int
    {
        return $this->size * $this->size;
    }

    /**
     * The map point of each grid index.
     *
     * @return list<LocalArea>
     */
    public function areas(): array
    {
        $half = intdiv($this->size - 1, 2);
        $areas = [];
        for ($row = 0; $row < $this->size; $row++) {
            for ($col = 0; $col < $this->size; $col++) {
                $north = ($half - $row) * $this->spacing;
                $east = ($col - $half) * $this->spacing;
                $latitude = $this->center->latitude + $north / self::METRES_PER_DEGREE;
                $longitude = $this->center->longitude + $east / (self::METRES_PER_DEGREE * max(0.01, cos(deg2rad($this->center->latitude))));
                $areas[] = new LocalArea(round(max(-90, min(90, $latitude)), 6), round(fmod($longitude + 540, 360) - 180, 6), $this->center->zoom);
            }
        }

        return $areas;
    }

    /**
     * Positions row by row; null = not found, false = not checked yet.
     *
     * @return list<list<int|false|null>>
     */
    public function rows(): array
    {
        $rows = [];
        for ($row = 0; $row < $this->size; $row++) {
            $cells = [];
            for ($col = 0; $col < $this->size; $col++) {
                $index = $row * $this->size + $col;
                $cells[] = array_key_exists($index, $this->positions) ? $this->positions[$index] : false;
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    public function found(): int
    {
        return count(array_filter($this->positions, static fn(?int $p): bool => $p !== null));
    }

    /**
     * Average position over the checked points; a point where the business is
     * not in the results counts as 21 (one below the results read).
     */
    public function averagePosition(): ?float
    {
        if ($this->positions === []) {
            return null;
        }

        return round(array_sum(array_map(static fn(?int $p): int => $p ?? 21, $this->positions)) / count($this->positions), 1);
    }

    public function isComplete(): bool
    {
        return count($this->positions) >= $this->points();
    }

    /**
     * Share of local voice (1.8.x): the share of the grid's points whose local
     * pack puts this business in the top three, 0-100. A grid saved before the
     * winners were recorded has none, so this returns null instead of zero.
     */
    public function shareOfVoice(?string $cid, string $title): ?float
    {
        if ($this->rivals === []) {
            return null;
        }
        $held = count(array_filter($this->rivals, static fn(array $pack): bool => self::holds($pack, $cid, $title)));

        return round(100 * $held / count($this->rivals), 1);
    }

    /**
     * The businesses the grid's local packs showed, the ones holding the most
     * of the neighbourhood first. Same business means same Google ID, or the
     * same name when the response had no ID.
     *
     * @return list<array{cid: ?string, title: string, points: int, share: float}>
     */
    public function leaderboard(): array
    {
        $seen = [];
        foreach ($this->rivals as $pack) {
            foreach ($pack as $entry) {
                $key = $entry['cid'] !== null && $entry['cid'] !== '' ? 'cid:' . $entry['cid'] : 'title:' . $entry['title'];
                $seen[$key] ??= ['cid' => $entry['cid'], 'title' => $entry['title'], 'points' => 0];
                ++$seen[$key]['points'];
            }
        }
        $points = count($this->rivals);
        $list = array_values(array_map(static fn(array $row): array => [...$row, 'share' => $points > 0 ? round(100 * $row['points'] / $points, 1) : 0.0], $seen));
        usort($list, static fn(array $a, array $b): int => [$b['points'], $a['title']] <=> [$a['points'], $b['title']]);

        return $list;
    }

    /**
     * The stored local pack winners per point; a grid saved before they were
     * recorded, or with a NULL column, simply has none.
     *
     * @return array<int, list<array{cid: ?string, title: string, position: int}>>
     */
    public static function rivalsFromJson(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : (is_array($json) ? $json : null);
        $rivals = [];
        foreach (is_array($decoded) ? $decoded : [] as $index => $pack) {
            $entries = [];
            foreach (is_array($pack) ? $pack : [] as $entry) {
                if (is_array($entry) && is_string($entry['title'] ?? null) && is_int($entry['position'] ?? null)) {
                    $entries[] = ['cid' => is_string($entry['cid'] ?? null) ? $entry['cid'] : null, 'title' => $entry['title'], 'position' => $entry['position']];
                }
            }
            if ($entries !== []) {
                $rivals[(int) $index] = $entries;
            }
        }
        ksort($rivals);

        return $rivals;
    }

    /**
     * @param list<array{cid: ?string, title: string, position: int}> $pack
     */
    private static function holds(array $pack, ?string $cid, string $title): bool
    {
        foreach ($pack as $entry) {
            if ($cid !== null && $cid !== '' && $entry['cid'] === $cid) {
                return true;
            }
            if (mb_strtolower(trim($entry['title'])) === mb_strtolower(trim($title))) {
                return true;
            }
        }

        return false;
    }
}
