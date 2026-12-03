<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\Forecasting;

/** Forward residuals only; no retraining or backtest residuals enter calibration. */
final class ForecastCalibration
{
    /** @param list<array{issued: string, target: string, prediction: float, actual: float}> $scored
     * @return array{radius: ?float, sample: int, mae: ?float}
     */
    public function summarize(array $scored): array
    {
        usort($scored, static fn(array $a, array $b): int => strcmp($a['issued'], $b['issued']));
        $errors = [];
        $previousEnd = '';
        foreach ($scored as $record) {
            if ($record['issued'] < $previousEnd) {
                continue;
            }
            $errors[] = abs($record['prediction'] - $record['actual']);
            $previousEnd = $record['target'];
        }
        sort($errors);
        $n = count($errors);
        // Finite-sample 80% conformal rank; time dependence prevents a coverage guarantee.
        $rank = (int) ceil(($n + 1) * .8);
        return ['radius' => $n >= 20 && $rank <= $n ? $errors[$rank - 1] : null, 'sample' => $n, 'mae' => $n > 0 ? array_sum($errors) / $n : null];
    }

    /**
     * Detects an early anomaly when actual values breach the 80% conformal interval
     * in the same direction for at least $consecutiveDays consecutive days (#36).
     *
     * @param list<array{date: string, prediction: float, actual: float}> $recentDaily chronological daily observations
     * @return array{direction: string, days: int, from: string, to: string}|null
     */
    public static function anomalyAlert(array $recentDaily, float $radius, int $consecutiveDays = 3): ?array
    {
        if ($radius <= 0.0 || $consecutiveDays < 1 || count($recentDaily) < $consecutiveDays) {
            return null;
        }
        $streakDir = null;
        $streakStart = null;
        $streakCount = 0;
        $lastDate = '';
        foreach ($recentDaily as $row) {
            $diff = $row['actual'] - $row['prediction'];
            $dir = abs($diff) > $radius ? ($diff < 0.0 ? 'below' : 'above') : null;
            if ($dir !== null && $dir === $streakDir) {
                $streakCount++;
            } elseif ($dir !== null) {
                $streakDir = $dir;
                $streakStart = $row['date'];
                $streakCount = 1;
            } else {
                $streakDir = null;
                $streakStart = null;
                $streakCount = 0;
            }
            $lastDate = $row['date'];
        }
        if ($streakDir === null || $streakStart === null || $streakCount < $consecutiveDays) {
            return null;
        }

        return ['direction' => $streakDir, 'days' => $streakCount, 'from' => $streakStart, 'to' => $lastDate];
    }
}
