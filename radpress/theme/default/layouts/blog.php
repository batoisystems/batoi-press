<?php
declare(strict_types=1);
use Batoi\Press\Core\PostCategoryView;

$category = (string)($category ?? '');
$categoryView ??= PostCategoryView::options([]);
$listingLayout = $archiveOverride ?? ($category !== '' ? $categoryView['layout'] : null);
$isTable = $listingLayout === 'table';
$showImage = $category === '' || $categoryView['show_image'];
$showDate = $category === '' || $categoryView['show_date'];
$showAuthor = $category !== '' && $categoryView['show_author'];
$loadMore = !$isTable && ($site['posts_load_more'] ?? true);
$hasArchiveWidget = trim((string)($archiveWidget ?? '')) !== '';
$postUrls ??= [];
$archivePath ??= '/blog';
$listingPostUrl = static function (array $item) use ($postUrls, $archivePath): string {
    $slug = (string)($item['slug'] ?? '');
    return bp_url((string)($postUrls[$slug] ?? ($archivePath . '/' . rawurlencode($slug))));
};
$listingImageUrl = static function (string $image): string {
    return preg_match('#^https?://#i', $image) === 1 ? $image : bp_url($image);
};
?>
<div class="bp-archive-layout<?php echo isset($archiveOverride) ? ' bp-archive-override' : ''; ?><?php echo $hasArchiveWidget ? ' bp-archive-with-widget' : ''; ?>">
<section class="bp-listing-page"<?php echo $loadMore ? ' data-bp-load-more' : ''; ?>>
    <header class="bp-page-heading">
        <?php if (!isset($archiveOverride)): ?><p class="bp-eyebrow">Insights</p><?php endif; ?>
        <h1 id="bp-post-archive-title"><?php echo bp_esc((string)($title ?? 'Blog')); ?></h1>
        <?php if (!isset($archiveOverride)): ?><p>News, ideas, and practical guidance from <?php echo bp_esc((string)($site['name'] ?? 'our team')); ?>.</p><?php endif; ?>
    </header>
    <?php echo PostCategoryView::filter($archivePath ?? '/blog', $categories ?? [], $category); ?>
    <?php if (empty($posts)): ?>
        <p>No published posts yet.</p>
    <?php else: ?>
        <?php if ($isTable): ?>
        <div class="bp-post-table-scroll" role="region" aria-label="Post table" tabindex="0">
            <table class="bp-post-table" aria-labelledby="bp-post-archive-title">
                <thead><tr><th scope="col">Post</th><?php if ($showAuthor): ?><th scope="col">Author</th><?php endif; ?><?php if ($showDate): ?><th scope="col">Published</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($posts as $item): ?>
                    <tr>
                        <th scope="row">
                            <div class="bp-post-table-summary">
                                <?php if ($showImage && !empty($item['featured_image'])): ?>
                                    <img src="<?php echo bp_attr($listingImageUrl((string)$item['featured_image'])); ?>" alt="<?php echo bp_attr((string)($item['featured_image_alt'] ?? '')); ?>" width="96" height="54" loading="lazy">
                                <?php endif; ?>
                                <div><a href="<?php echo bp_attr($listingPostUrl($item)); ?>"><?php echo bp_esc((string)$item['title']); ?></a>
                                <?php if (!empty($item['subtitle'])): ?><p><?php echo bp_esc((string)$item['subtitle']); ?></p><?php endif; ?></div>
                            </div>
                        </th>
                        <?php if ($showAuthor): ?><td><?php echo bp_esc((string)($item['author'] ?? '')); ?></td><?php endif; ?>
                        <?php if ($showDate): ?><td><?php echo bp_esc(bp_date((string)($item['published_at'] ?? ''))); ?></td><?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="bp-post-grid<?php echo $listingLayout !== null ? ' bp-post-category-' . bp_attr($listingLayout) : ''; ?>">
            <?php $cardIndex = 0; foreach ($posts as $item): ?>
                <article class="bp-post-card">
                    <?php $postUrl = bp_attr($listingPostUrl($item)); ?>
                    <?php if ($showImage && !empty($item['featured_image'])): ?><a class="bp-post-card-media" aria-label="<?php echo bp_attr((string)($item['title'] ?? 'Untitled')); ?>" href="<?php echo $postUrl; ?>"><img<?php if ($cardIndex++ > 0): ?> loading="lazy"<?php endif; ?> decoding="async" src="<?php echo bp_attr($listingImageUrl((string)$item['featured_image'])); ?>" alt="<?php echo bp_attr((string)($item['featured_image_alt'] ?? '')); ?>"></a><?php endif; ?>
                    <?php if ($showDate): ?><p class="bp-meta"><?php echo bp_esc(bp_date((string)($item['published_at'] ?? ''))); ?></p><?php endif; ?>
                    <?php if ($showAuthor && !empty($item['author'])): ?><p class="bp-meta">By <?php echo bp_esc((string)$item['author']); ?></p><?php endif; ?>
                    <h2><a href="<?php echo $postUrl; ?>"><?php echo bp_esc((string)$item['title']); ?></a></h2>
                    <?php if (!empty($item['subtitle'])): ?><p><?php echo bp_esc((string)$item['subtitle']); ?></p><?php endif; ?>
                    <a class="bp-text-link" aria-label="Read article <?php echo bp_attr((string)($item['title'] ?? 'Untitled')); ?>" href="<?php echo $postUrl; ?>">Read article <span aria-hidden="true">&rarr;</span></a>
                </article>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if (($pageCount ?? 1) > 1): ?>
        <nav class="bp-pagination" aria-label="Post archive pages">
            <?php if (($pageNumber ?? 1) > 1): ?><a class="bp-button bp-button-secondary" rel="prev" href="<?php echo bp_attr(bp_url(PostCategoryView::url($archivePath ?? '/blog', $category, (int)$pageNumber - 1))); ?>">Previous</a><?php endif; ?>
            <span>Page <?php echo (int)($pageNumber ?? 1); ?> of <?php echo (int)$pageCount; ?></span>
            <?php if (($pageNumber ?? 1) < $pageCount): ?><a class="bp-button bp-button-secondary" rel="next" href="<?php echo bp_attr(bp_url(PostCategoryView::url($archivePath ?? '/blog', $category, (int)$pageNumber + 1))); ?>"><?php echo $loadMore ? 'Load More' : 'Next'; ?></a><?php endif; ?>
        </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($hasArchiveWidget): ?><aside class="bp-post-sidebar" aria-label="Archive widget"><?php echo $archiveWidget; ?></aside><?php endif; ?>
</div>
