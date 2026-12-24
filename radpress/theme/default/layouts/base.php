<?php
declare(strict_types=1);

$seoTitle = $page['seo_title'] ?? $post['seo_title'] ?? '';
$pageTitle = $seoTitle !== '' ? $seoTitle : (isset($title) && $title !== '' ? $title . ' | ' . ($site['name'] ?? 'Batoi Press') : ($site['name'] ?? 'Batoi Press'));
$description = $page['seo_description'] ?? $post['seo_description'] ?? $site['tagline'] ?? '';
$canonical = $canonicalUrl;
$language = str_replace('_', '-', (string)($site['locale'] ?? 'en'));
if (!preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD', $language)) $language = 'en';
// Older installations validated menu links only when saving.
$menuUrl = static function (string $url): string {
    if (is_callable([\Batoi\Press\Content\MenuRepository::class, 'safeUrl'])) {
        return \Batoi\Press\Content\MenuRepository::safeUrl($url) ? $url : '';
    }
    return preg_match('~^(?:/(?!/)|https?://|#[a-z]|mailto:|tel:)~i', $url) && !preg_match('/[\x00-\x1f\x7f\\\\]/', $url) ? $url : '';
};
$bodyClass = 'bp-public-body bp-theme-versatile';
if (isset($page)) {
    $bodyClass .= ' bp-template-' . preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($page['template'] ?? 'page')));
} elseif (isset($post)) {
    $bodyClass .= ' bp-template-post';
}
$favicon = (string)($branding['favicon_url'] ?? '');
$faviconHref = $favicon !== '' ? bp_url($favicon) : '';
$faviconTypes = [
    'ico' => 'image/x-icon',
    'jpeg' => 'image/jpeg',
    'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'svg' => 'image/svg+xml',
    'webp' => 'image/webp',
];
$faviconType = $faviconHref !== '' ? ($faviconTypes[strtolower((string)pathinfo($favicon, PATHINFO_EXTENSION))] ?? 'image/x-icon') : '';
$requestedAppearanceMode = (string)($site['appearance_mode'] ?? 'system');
$appearanceMode = in_array($requestedAppearanceMode, ['light', 'dark', 'system'], true) ? $requestedAppearanceMode : 'system';
$primaryColor = preg_match('/^#[0-9A-F]{6}$/i', (string)($site['brand_primary_color'] ?? '')) === 1 ? (string)$site['brand_primary_color'] : '#0E68B0';
$accentColor = preg_match('/^#[0-9A-F]{6}$/i', (string)($site['brand_accent_color'] ?? '')) === 1 ? (string)$site['brand_accent_color'] : '#00B696';
$fontFamily = preg_replace('/[^A-Za-z0-9 _-]/', '', (string)($site['font_family'] ?? 'proxima-nova')) ?: 'proxima-nova';
$fontStylesheet = (string)($site['font_stylesheet_url'] ?? '');
$fontStylesheet = filter_var($fontStylesheet, FILTER_VALIDATE_URL) && str_starts_with(strtolower($fontStylesheet), 'https://') ? $fontStylesheet : '';
?>
<!doctype html>
<html lang="<?php echo bp_attr($language); ?>" data-bp-color-mode="<?php echo bp_attr($appearanceMode); ?>" style="--bt-blue:<?php echo bp_attr($primaryColor); ?>;--bt-green:<?php echo bp_attr($accentColor); ?>;--bt-font-family:'<?php echo bp_attr($fontFamily); ?>',sans-serif">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo bp_esc((string)$pageTitle); ?></title>
    <meta name="description" content="<?php echo bp_attr((string)$description); ?>">
    <meta name="theme-color" content="<?php echo bp_attr($primaryColor); ?>">
    <style><?php echo \Batoi\Press\Core\Appearance::css($site); ?></style>
    <?php echo \Batoi\Press\Core\SocialMetadata::render($page ?? $post ?? [], $site, (string)$pageTitle, (string)$description, $canonical, isset($post)); ?>
    <?php if ($canonical !== ''): ?><link rel="canonical" href="<?php echo bp_attr($canonical); ?>"><?php endif; ?>
    <?php if ($faviconHref !== ''): ?>
    <link rel="icon" type="<?php echo bp_attr($faviconType); ?>" href="<?php echo bp_attr($faviconHref); ?>">
    <?php endif; ?>
    <?php if ($fontStylesheet !== ''): ?><link rel="stylesheet" href="<?php echo bp_attr($fontStylesheet); ?>"><?php endif; ?>
    <link rel="stylesheet" href="<?php echo bp_attr(bp_url('/assets/uif/uif.css')); ?>">
    <link rel="stylesheet" href="<?php echo bp_attr(bp_url('/assets/css/style.css')); ?>">
    <script src="<?php echo bp_attr(bp_url('/assets/uif/uif.iife.js')); ?>" defer></script>
    <script src="<?php echo bp_attr(bp_url('/assets/js/app.js')); ?>" defer></script>
    <script src="<?php echo bp_attr(bp_url('/assets/uif/uif.js')); ?>" defer></script>
</head>
<body class="<?php echo bp_attr($bodyClass); ?>">
<a class="bp-skip-link" href="#bp-content">Skip to content</a>
<div class="bp-shell">
    <?php require __DIR__ . '/../partials/header.php'; ?>
    <main class="bp-main" id="bp-content" tabindex="-1">
        <?php echo $content; ?>
    </main>
    <?php require __DIR__ . '/../partials/footer.php'; ?>
    <?php if (!empty($site['show_theme_toggle'])): ?><button type="button" class="bp-mode-toggle bp-button bp-button-secondary" data-bp-mode-toggle aria-pressed="false" hidden>Dark mode</button><?php endif; ?>
    <button type="button" class="bp-scroll-top bp-button" data-bp-scroll-top hidden aria-label="Scroll to top">↑</button>
</div>
</body>
</html>
