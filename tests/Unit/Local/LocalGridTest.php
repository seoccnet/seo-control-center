<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Local;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\Local\LocalArea;
use SeoControlCenter\Domain\Local\LocalGrid;

final class LocalGridTest extends TestCase
{
    public function testPointsAreSpacedAroundTheCentre(): void
    {
        $grid = new LocalGrid(1, '2026-10-03', 3, 1000, new LocalArea(45.0, 18.0, 14), []);
        $areas = $grid->areas();

        self::assertCount(9, $areas);
        self::assertSame([45.0, 18.0], [$areas[4]->latitude, $areas[4]->longitude], 'the middle point is the centre');
        self::assertSame(14, $areas[0]->zoom);
        self::assertEqualsWithDelta(45.008983, $areas[0]->latitude, 0.000001, 'north-west: 1 km north');
        self::assertEqualsWithDelta(17.987297, $areas[0]->longitude, 0.000002, '1 km west at 45° N');
        self::assertEqualsWithDelta(44.991017, $areas[8]->latitude, 0.000001, 'south-east');
        self::assertGreaterThan(18.0, $areas[8]->longitude);
        self::assertSame($areas[1]->longitude, 18.0, 'the middle column keeps the longitude');
    }

    public function testPositionsRowsAndAverage(): void
    {
        $grid = new LocalGrid(1, '2026-10-03', 3, 500, new LocalArea(1.0, 1.0), [0 => 1, 1 => 4, 2 => null, 4 => 12]);

        self::assertSame([[1, 4, null], [false, 12, false], [false, false, false]], $grid->rows());
        self::assertSame(3, $grid->found());
        self::assertSame(9.5, $grid->averagePosition(), '(1 + 4 + 21 + 12) / 4');
        self::assertFalse($grid->isComplete());
        self::assertNull((new LocalGrid(1, '2026-10-03', 3, 500, new LocalArea(1.0, 1.0), []))->averagePosition());
    }

    /** #26: the local pack winners are stored per point, so a grid can measure share of voice. */
    public function testShareOfVoiceAndLeaderboard(): void
    {
        $grid = new LocalGrid(1, '2026-10-03', 3, 500, new LocalArea(1.0, 1.0), [0 => 1, 1 => 2, 2 => 3, 3 => null], rivals: [
            0 => [self::entry('acme', 'Acme Shop', 1), self::entry('rival', 'Rival Store', 2), self::entry('third', 'Third Place', 3)],
            1 => [self::entry('rival', 'Rival Store', 1), self::entry('acme', 'Acme Shop', 2)],
            2 => [self::entry('rival', 'Rival Store', 1), self::entry('third', 'Third Place', 2)],
            3 => [self::entry('rival', 'Rival Store', 1)],
        ]);

        self::assertSame(50.0, $grid->shareOfVoice('acme', 'Acme Shop'), 'In the top three on two of four points.');
        self::assertSame(100.0, $grid->shareOfVoice('rival', 'Rival Store'));
        self::assertSame(50.0, $grid->shareOfVoice('third', 'Third Place'));
        self::assertSame(0.0, $grid->shareOfVoice('absent', 'Nobody'), 'A business no pack showed holds nothing.');
        self::assertSame(50.0, $grid->shareOfVoice(null, 'acme shop'), 'Without an ID the name decides, case-insensitively.');

        $board = $grid->leaderboard();
        self::assertSame(['Rival Store', 'Acme Shop', 'Third Place'], array_column($board, 'title'), 'Most of the grid first.');
        self::assertSame([4, 2, 2], array_column($board, 'points'));
        self::assertSame([100.0, 50.0, 50.0], array_column($board, 'share'));
        self::assertSame('rival', $board[0]['cid']);
    }

    public function testALegacyGridHasNoRivalsToMeasure(): void
    {
        $grid = new LocalGrid(1, '2026-10-03', 3, 500, new LocalArea(1.0, 1.0), [0 => 1, 1 => 4]);

        self::assertSame([], $grid->rivals, 'A grid saved before winners were recorded reads as having none.');
        self::assertNull($grid->shareOfVoice('acme', 'Acme Shop'), 'Nothing stored means nothing measured, not zero.');
        self::assertSame([], $grid->leaderboard());
        self::assertSame([], LocalGrid::rivalsFromJson(null));
        self::assertSame([], LocalGrid::rivalsFromJson('not json'));
    }

    public function testRivalsAreReadFromStoredJson(): void
    {
        $stored = '{"3":[{"cid":"acme","title":"Acme Shop","position":1},{"cid":null,"title":"Rival Store","position":2}],"5":[]}';
        $rivals = LocalGrid::rivalsFromJson($stored);

        self::assertSame([3], array_keys($rivals), 'An empty pack is not stored.');
        self::assertSame([['cid' => 'acme', 'title' => 'Acme Shop', 'position' => 1], ['cid' => null, 'title' => 'Rival Store', 'position' => 2]], $rivals[3]);
    }

    /** @return array{cid: ?string, title: string, position: int} */
    private static function entry(string $cid, string $title, int $position): array
    {
        return ['cid' => $cid, 'title' => $title, 'position' => $position];
    }
}
