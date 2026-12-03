<?php
/**
 * Header of every project page: name, domain, status line, actions and the
 * project tabs. The page's other headings start at h2.
 *
 * @var SeoControlCenter\Core\View\Template $view
 * @var SeoControlCenter\Domain\Projects\Project $project
 * @var string $active  overview|performance|pages|keywords|rankings|competitors|article-ideas|topic-plans|backlinks|ai-visibility|local|opportunities|site-audit|reports|settings
 * @var string|null $meta  status line after the domain
 * @var string|null $metaStatus  ok|warn|error: colour of the status dot
 * @var string|null $actions  trusted HTML (buttons, forms)
 * @var string|null $notice  trusted HTML: a compact notice beside the title
 */
$base = '/projects/' . $project->publicId;
$primaryTabs = [
    'overview' => ['Overview', ''],
    'performance' => ['Performance', '/performance'],
    'analytics' => ['Analytics', '/analytics'],
    'opportunities' => ['Opportunities', '/opportunities'],
];
/**
 * Single source of truth for project dropdowns and module sub-navigation (#48).
 * Every dropdown and its sub-nav bar render from this exact map so they never drift.
 */
$navGroups = [
    'Research' => [
        'pages' => ['Pages', '/pages'],
        'inventory' => ['Content inventory', '/inventory'],
        'keywords' => ['Keywords', '/keywords'],
        'research' => ['Keyword research', '/keywords/research'],
        'article-ideas' => ['Article ideas', '/article-ideas'],
        'topic-plans' => ['Topic plans', '/topic-plans'],
        'topics' => ['Topics & owners', '/keywords/topics'],
        'on-file' => ['Research on file', '/keywords/research/on-file'],
        'investigations' => ['Investigations', '/investigations'],
        'rankings' => ['Rankings', '/rankings'],
        'changes' => ['Results-page changes', '/rankings/changes'],
        'competitors' => ['Competitors', '/competitors'],
    ],
    'Improve' => [
        'content-briefs' => ['Content briefs', '/content-briefs'],
        'site-audit' => ['Site audit', '/site-audit'],
        'internal-links' => ['Internal links', '/site-audit/links'],
        'lab-tests' => ['Speed tests', '/lab-tests'],
        'page-monitoring' => ['Page monitoring', '/page-monitoring'],
        'site-migration' => ['Site migration', '/site-migration'],
        'bot-logs' => ['Bot logs', '/bot-logs'],
        'backlinks' => ['Backlinks', '/backlinks'],
    ],
    'Visibility' => [
        'site-health' => ['Site health', '/site-health'],
        'indexing' => ['Google indexing', '/indexing'],
        'ai-visibility' => ['AI visibility', '/ai-visibility'],
        'local' => ['Local rankings', '/local'],
        'locations' => ['Locations & reviews', '/local/locations'],
    ],
    'Manage' => [
        'annotations' => ['Change timeline', '/annotations'],
        'change-bundles' => ['Change bundles', '/change-bundles'],
        'data-quality' => ['Data quality', '/data-quality'],
        'reports' => ['Reports', '/reports'],
        'settings' => ['Settings', '/edit'],
    ],
];
$initial = mb_strtoupper(mb_substr($project->name, 0, 1)) ?: '?';
$groupIcons = ['Research' => 'search', 'Improve' => 'pulse', 'Visibility' => 'eye', 'Manage' => 'settings'];
?>
<header class="project-header">
    <div class="project-title-row">
        <span class="project-avatar" aria-hidden="true"><?= $view->e($initial) ?></span>
        <div class="project-title">
            <h1><?= $view->e($project->name) ?></h1>
            <div class="project-meta">
                <span><?= $view->e($project->primaryDomain) ?></span>
                <?php if (($meta ?? null) !== null): ?>
                    <span class="sep" aria-hidden="true"></span>
                    <span class="status-dot<?= isset($metaStatus) ? ' is-' . $view->e($metaStatus) : '' ?>" aria-hidden="true"></span>
                    <span><?= $view->e($meta) ?></span>
                <?php endif; ?>
            </div>
        </div>
        <?= $notice ?? '' ?>
        <a class="button button-ghost button-small" href="/quests?chapter=foundations&amp;project=<?= $view->e($project->publicId) ?>">Setup guide</a>
        <?php if (($actions ?? null) !== null): ?>
            <div class="actions"><?= $actions ?></div>
        <?php endif; ?>
    </div>
    <div class="project-nav-row">
    <nav class="project-primary-tabs" aria-label="Primary project sections">
        <?php foreach ($primaryTabs as $key => [$label, $suffix]): ?>
            <a href="<?= $view->e($base . $suffix) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= $view->e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <nav class="project-navigation" aria-label="Project sections">
        <?php foreach ($navGroups as $group => $items): ?>
            <details class="project-nav-group" name="project-sections" data-project-nav<?= array_key_exists($active, $items) ? ' data-active-group' : '' ?>>
                <summary>
                    <?= $view->icon($groupIcons[$group]) ?>
                    <span class="project-nav-label"><?= $view->e($group) ?></span>
                    <svg class="project-nav-chevron" viewBox="0 0 16 16" width="16" height="16" fill="none" aria-hidden="true"><path d="m4 6 4 4 4-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </summary>
                <div class="project-nav-links">
                    <?php foreach ($items as $key => [$label, $suffix]): ?>
                        <a href="<?= $view->e($base . $suffix) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><span><?= $view->e($label) ?></span><?php if ($key === $active): ?><span class="project-nav-check" aria-hidden="true">✓</span><?php endif; ?></a>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endforeach; ?>
    </nav>
    </div>
</header>

<?= $view->partial('partials/module-navigation', ['project' => $project, 'active' => $active, 'groups' => $navGroups]) ?>
