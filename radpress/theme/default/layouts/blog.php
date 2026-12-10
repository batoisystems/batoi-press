<?php
declare(strict_types=1);
use Batoi\Press\Core\PostCategoryView;

$category = (string)($category ?? '');
$categoryView ??= PostCategoryView::options([]);
$hasArchiveWidget = trim((string)($archiveWidget ?? '')) !== '';
?>
<div class="bp-archive-layout<?php echo $hasArchiveWidget ? ' bp-archive-with-widget' : ''; ?>">
<section class="bp-listing-page"<?php echo ($site['posts_load_more'] ?? true) ? ' data-bp-load-more' : ''; ?>>
    <header class="bp-page-heading"><p class="bp-eyebrow">Insights</p><h1><?php echo bp_esc((string)($title ?? 'Blog')); ?></h1><p>News, ideas, and practical guidance from <?php echo bp_esc((string)($site['name'] ?? 'our team')); ?>.</p></header>
    <?php if (!empty($categories)): ?>
        <search aria-label="Filter posts by category">
        <form class="bp-category-filter" method="get" action="<?php echo bp_attr(bp_url($archivePath ?? '/blog')); ?>">
            <label>Category <select name="category">
                <option value="">All categories</option>
                <?php foreach ($categories as $choice): ?>
                    <option value="<?php echo bp_attr($choice); ?>"<?php echo $choice === $category ? ' selected' : ''; ?>><?php echo bp_esc($choice); ?></option>
                <?php endforeach; ?>
            </select></label>
            <button type="submit" class="bp-button bp-button-secondary">Apply</button>
        </form>
        </search>
    <?php endif; ?>
    <?php if (empty($posts)): ?>
        <p>No published posts yet.</p>
    <?php else: ?>
        <div class="bp-post-grid<?php echo $category !== '' ? ' bp-post-category-' . $categoryView['layout'] : ''; ?>">
            <?php foreach ($posts as $item): ?>
                <article class="bp-post-card">
                    <?php $postUrl = (string)(($postUrls ?? [])[(string)($item['slug'] ?? '')] ?? ('/blog/' . rawurlencode((string)($item['slug'] ?? '')))); ?>
                    <?php if (($category === '' || $categoryView['show_image']) && !empty($item['featured_image'])): $featuredImage = (string)$item['featured_image']; ?><a class="bp-post-card-media" href="<?php echo bp_attr(bp_url($postUrl)); ?>"><img src="<?php echo bp_attr(preg_match('#^https?://#i', $featuredImage) === 1 ? $featuredImage : bp_url($featuredImage)); ?>" alt="<?php echo bp_attr((string)($item['featured_image_alt'] ?? '')); ?>"></a><?php endif; ?>
                    <?php if ($category === '' || $categoryView['show_date']): ?><p class="bp-meta"><?php echo bp_esc(bp_date((string)($item['published_at'] ?? ''))); ?></p><?php endif; ?>
                    <?php if ($category !== '' && $categoryView['show_author'] && !empty($item['author'])): ?><p class="bp-meta">By <?php echo bp_esc((string)$item['author']); ?></p><?php endif; ?>
                    <h2><a href="<?php echo bp_attr(bp_url($postUrl)); ?>"><?php echo bp_esc((string)$item['title']); ?></a></h2>
                    <p><?php echo bp_esc((string)($item['subtitle'] ?? '')); ?></p>
                    <a class="bp-text-link" href="<?php echo bp_attr(bp_url($postUrl)); ?>">Read article <span aria-hidden="true">&rarr;</span></a>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if (($pageCount ?? 1) > 1): ?>
        <nav class="bp-pagination" aria-label="Blog pages">
            <?php if (($pageNumber ?? 1) > 1): ?><a class="bp-button bp-button-secondary" rel="prev" href="<?php echo bp_attr(bp_url(PostCategoryView::url($archivePath ?? '/blog', $category, (int)$pageNumber - 1))); ?>">Previous</a><?php endif; ?>
            <span>Page <?php echo (int)($pageNumber ?? 1); ?> of <?php echo (int)$pageCount; ?></span>
            <?php if (($pageNumber ?? 1) < $pageCount): ?><a class="bp-button bp-button-secondary" rel="next" href="<?php echo bp_attr(bp_url(PostCategoryView::url($archivePath ?? '/blog', $category, (int)$pageNumber + 1))); ?>"><?php echo ($site['posts_load_more'] ?? true) ? 'Load More' : 'Next'; ?></a><?php endif; ?>
        </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($hasArchiveWidget): ?><aside class="bp-post-sidebar" aria-label="Archive widget"><?php echo $archiveWidget; ?></aside><?php endif; ?>
</div>
