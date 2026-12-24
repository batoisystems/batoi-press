<?php
declare(strict_types=1);

use Batoi\Press\Core\WidgetRenderer;

$postLayout = (string)($post['layout'] ?? 'full');
$sidebar = match ($postLayout) {
    'sidebar-left' => 'left_sidebar',
    'sidebar-right' => 'right_sidebar',
    default => null,
};
$sidebarWidgets = $sidebar ? array_filter((array)($widgets ?? []), static fn($widget): bool =>
    is_array($widget) && in_array($widget['target'] ?? 'all_sidebars', ['all_sidebars', $sidebar], true)
) : [];
if (!$sidebarWidgets) $postLayout = 'full';
?>
<div class="bp-post-shell bp-post-layout-<?php echo bp_attr($postLayout); ?>">
<article class="bp-article bp-prose bp-post">
    <header class="bp-post-header"><p class="bp-eyebrow">Article</p><h1><?php echo bp_esc((string)($post['title'] ?? 'Untitled')); ?></h1><?php if (!empty($post['subtitle'])): ?><p class="bp-post-subtitle"><?php echo bp_esc((string)$post['subtitle']); ?></p><?php endif; ?><p class="bp-meta"><?php echo bp_esc(bp_date((string)($post['published_at'] ?? ''))); ?><?php echo !empty($post['author']) ? ' · ' . bp_esc((string)$post['author']) : ''; ?></p></header>
    <?php if (!empty($post['featured_image'])): $featuredImage = (string)$post['featured_image']; ?><figure class="bp-post-featured"><img src="<?php echo bp_attr(preg_match('#^https?://#i', $featuredImage) === 1 ? $featuredImage : bp_url($featuredImage)); ?>" alt="<?php echo bp_attr((string)($post['featured_image_alt'] ?? '')); ?>"></figure><?php endif; ?>
    <div class="bp-post-content"><?php echo $post['body'] ?? ''; ?></div>
    <?php if (is_array($previousPost ?? null) || is_array($nextPost ?? null)): ?>
    <nav class="bp-post-navigation" aria-label="Article navigation">
        <?php if (is_array($previousPost ?? null)): $previousSlug = (string)($previousPost['slug'] ?? ''); ?><a class="bp-button bp-button-secondary" rel="prev" href="<?php echo bp_attr(bp_url((string)(($postUrls ?? [])[$previousSlug] ?? ('/blog/' . rawurlencode($previousSlug))))); ?>"><span>Previous Article</span><strong><?php echo bp_esc((string)($previousPost['title'] ?? 'Untitled')); ?></strong></a><?php endif; ?>
        <?php if (is_array($nextPost ?? null)): $nextSlug = (string)($nextPost['slug'] ?? ''); ?><a class="bp-button bp-button-secondary bp-post-navigation-next" rel="next" href="<?php echo bp_attr(bp_url((string)(($postUrls ?? [])[$nextSlug] ?? ('/blog/' . rawurlencode($nextSlug))))); ?>"><span>Next Article</span><strong><?php echo bp_esc((string)($nextPost['title'] ?? 'Untitled')); ?></strong></a><?php endif; ?>
    </nav>
    <?php endif; ?>
</article>
<?php if ($sidebarWidgets): ?>
<aside class="bp-post-sidebar" aria-label="Post sidebar">
    <?php
    $allPosts = (array)($recentPosts ?? []);
    $otherPosts = null;
    $tagCounts = null;
    foreach ($sidebarWidgets as $widget):
        $type = $widget['type'] ?? 'html';
        $label = $widget['title'] ?? (WidgetRenderer::TYPES[$type] ?? '');
        ?>
        <section class="bp-sidebar-widget">
            <h2><?php echo bp_esc((string)$label); ?></h2>
            <?php if ($type === 'tag_cloud'):
                if ($tagCounts === null) {
                    $tagCounts = [];
                    foreach ($allPosts as $recent) {
                        foreach ((array)($recent['tags'] ?? []) as $tag) {
                            $tagCounts[(string)$tag] = ($tagCounts[(string)$tag] ?? 0) + 1;
                        }
                    }
                    ksort($tagCounts, SORT_NATURAL | SORT_FLAG_CASE);
                }
                ?>
                <div class="bp-tag-cloud"><?php foreach ($tagCounts as $tag => $count): ?><span><?php echo bp_esc((string)$tag); ?> <small><?php echo (int)$count; ?></small></span><?php endforeach; ?></div>
            <?php else:
                if ($type === 'recent_posts') {
                    $otherPosts ??= array_values(array_filter($allPosts, static fn(array $recent): bool =>
                        ($recent['slug'] ?? '') !== ($post['slug'] ?? '')
                    ));
                }
                echo WidgetRenderer::render($widget, $type === 'recent_posts' ? $otherPosts : $allPosts, (array)($postUrls ?? []), $themePaths ?? null, $site);
            endif; ?>
        </section>
    <?php endforeach; ?>
</aside>
<?php endif; ?>
</div>
