<?php
declare(strict_types=1);

use Batoi\Press\Application\SiteSearch;

$searchUrl = bp_url('/search');
$pageUrl = static fn(int $page): string => $searchUrl . '?' . http_build_query(
    ['q' => $search['query'], 'page' => $page], '', '&', PHP_QUERY_RFC3986
);
?>
<section class="bp-site-search">
    <h1>Search the site</h1>
    <form role="search" method="get" action="<?= bp_attr($searchUrl) ?>">
        <label for="bp-site-search-query">Search terms</label>
        <div class="bp-site-search-controls">
            <input type="search" id="bp-site-search-query" name="q" value="<?= bp_attr($search['query']) ?>" maxlength="<?= SiteSearch::QUERY_LIMIT ?>" required>
            <button class="bp-button" type="submit">Search</button>
        </div>
    </form>
    <?php if ($search['query'] === ''): ?>
        <p>Search published pages, posts, and products.</p>
    <?php elseif ($search['count'] === 0): ?>
        <h2>No results found</h2>
        <p>Try a different word or fewer search terms.</p>
    <?php else: ?>
        <h2><?= $search['count'] ?> <?= $search['count'] === 1 ? 'result' : 'results' ?></h2>
        <ul class="bp-site-search-results" role="list">
            <?php foreach ($search['results'] as $result): ?>
                <li>
                    <p class="bp-site-search-type"><?= bp_esc($result['type']) ?></p>
                    <h3><a href="<?= bp_attr(bp_url($result['path'])) ?>"><?= bp_esc($result['title']) ?></a></h3>
                    <?php if ($result['excerpt'] !== ''): ?><p><?= bp_esc($result['excerpt']) ?></p><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($search['lastPage'] > 1): ?>
            <nav class="bp-site-search-pagination" aria-label="Search results pages">
                <?php if ($search['page'] > 1): ?><a href="<?= bp_attr($pageUrl($search['page'] - 1)) ?>" rel="prev">Previous</a><?php endif; ?>
                <span>Page <?= $search['page'] ?> of <?= $search['lastPage'] ?></span>
                <?php if ($search['page'] < $search['lastPage']): ?><a href="<?= bp_attr($pageUrl($search['page'] + 1)) ?>" rel="next">Next</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
