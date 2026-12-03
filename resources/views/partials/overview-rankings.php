<?php $ranking = $evidence['ranking']; ?>
<section class="card overview-side" aria-labelledby="overview-buckets-heading">
<div class="card-header"><div><p class="integration-kicker">Tracked rankings</p><h2 id="overview-buckets-heading">Where keywords rank</h2></div></div>
<?php if ($ranking['date'] === null): ?><p class="muted">No saved rank checks yet.</p><a href="<?= $view->e($base) ?>/rankings">Set up rank tracking →</a>
<?php else: ?>
<?php $top3 = (int) ($ranking['counts']['1–3'] ?? 0); $top10 = $top3 + (int) ($ranking['counts']['4–10'] ?? 0); $bucketClasses = ['1–3' => 'is-good', '4–10' => 'is-accent', '11–20' => 'is-violet', '21–50' => 'is-warn', '51–100' => 'is-muted', 'Not found' => 'is-dim']; ?>
<div class="overview-mini-stats" aria-label="Ranking distribution summary">
<div class="overview-mini-stat is-good"><span class="overview-mini-label">Top 3</span><strong class="overview-mini-value"><?= $top3 ?></strong></div>
<div class="overview-mini-stat is-accent"><span class="overview-mini-label">Top 10</span><strong class="overview-mini-value"><?= $top10 ?></strong></div>
<div class="overview-mini-stat"><span class="overview-mini-label">Checked</span><strong class="overview-mini-value"><?= $ranking['sample'] ?></strong></div>
</div>
<?php if ($ranking['sample'] > 0): ?>
<div class="overview-stacked-bar" aria-hidden="true"><?php foreach ($ranking['counts'] as $label => $count): if ($count <= 0) continue; $pct = ($count / $ranking['sample']) * 100; ?><span class="overview-stacked-seg <?= $bucketClasses[$label] ?? 'is-dim' ?>" style="width: <?= number_format($pct, 2, '.', '') ?>%" title="<?= $view->e($label . ': ' . $count) ?>"></span><?php endforeach; ?></div>
<?php endif; ?>
<p class="muted small"><?= $view->e($ranking['date'] . ' · ' . $ranking['device']) ?> · <?= $ranking['sample'] ?> checked keywords</p>
<table class="table table-dense" data-no-table-controls><thead><tr><th scope="col">Position</th><th scope="col" class="num">Now</th><th scope="col" class="num">Δ same cohort</th></tr></thead><tbody>
<?php foreach ($ranking['counts'] as $label => $count): $cohortDiff = $ranking['common'] > 0 ? $ranking['matched'][$label] - $ranking['prior'][$label] : null; $isNotFound = $label === 'Not found'; ?><tr><th scope="row"><span class="overview-rank-swatch <?= $bucketClasses[$label] ?? 'is-dim' ?>" aria-hidden="true"></span><span class="overview-rank-label<?= $label === '1–3' ? ' overview-rank-leading' : ($label === '4–10' ? ' overview-rank-visible' : '') ?>"><?= $view->e($label) ?></span></th><td class="num"><strong><?= $count ?></strong><span class="overview-cell-note"><?= $ranking['sample'] > 0 ? number_format($count / $ranking['sample'] * 100, 1) : '0' ?> %</span></td><td class="num"><?php if ($cohortDiff !== null): ?><span class="overview-delta-pill <?= $cohortDiff === 0 ? 'is-flat' : (($isNotFound ? $cohortDiff < 0 : $cohortDiff > 0) ? 'delta-good' : 'delta-bad') ?>"><?= sprintf('%+d', $cohortDiff) ?></span><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table>
<a href="<?= $view->e($base) ?>/rankings">Review rankings →</a>
<details class="overview-about"><summary><?= $view->icon('info') ?>About this data</summary><p>Not found = checked but absent from the first 100 results. <?= $ranking['unrepresented'] ?> tracked keywords have no snapshot on this date.</p><?php if ($ranking['common'] > 0): ?><p>Change compares <?= $ranking['common'] ?> keywords checked on both <?= $view->e($ranking['previousDate']) ?> and <?= $view->e($ranking['date']) ?>. Counts above include all latest-day checks.</p><?php else: ?><p>No shared checked cohort for comparison.</p><?php endif; ?></details>
<?php endif; ?>
</section>
