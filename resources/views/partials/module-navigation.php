<?php
/**
 * Context navigation shared by every page in Research, Improve, Visibility and Manage.
 * Receives $groups from partials/project-header.php so dropdowns and sub-nav never drift (#48).
 *
 * @var SeoControlCenter\Core\View\Template $view
 * @var SeoControlCenter\Domain\Projects\Project $project
 * @var string $active
 * @var array<string, array<string, array{0: string, 1: string}>> $groups
 */
$base = '/projects/' . $project->publicId;
$group = null;
foreach ($groups as $name => $items) {
    if (array_key_exists($active, $items)) {
        $group = $name;
        break;
    }
}
if ($group === null) {
    return;
}
$path = $view->path();
$current = null;
$length = 0;
foreach ($groups[$group] as $key => [$label, $suffix]) {
    if (($path === $base . $suffix || str_starts_with($path, $base . $suffix . '/')) && strlen($suffix) > $length) {
        $current = $key;
        $length = strlen($suffix);
    }
}
$description = match ($group) {
    'Research' => 'Understand your pages, keywords and competition.',
    'Improve' => 'Plan changes and review the evidence behind them.',
    'Manage' => 'Record your work, share results and configure this project.',
    'Visibility' => 'Follow how your website appears across search, AI and Maps.',
    default => '',
};
?>
<section class="module-context" aria-label="<?= $view->e($group) ?> navigation">
    <div>
        <p class="portfolio-eyebrow"><?= $view->e($group) ?></p>
        <p class="module-context-description"><?= $view->e($description) ?></p>
    </div>
    <nav class="module-tabs" aria-label="<?= $view->e($group) ?> pages">
        <?php foreach ($groups[$group] as $key => [$label, $suffix]): ?>
            <a href="<?= $view->e($base . $suffix) ?>"<?= $key === $current ? ' aria-current="page"' : '' ?>><?= $view->e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</section>

