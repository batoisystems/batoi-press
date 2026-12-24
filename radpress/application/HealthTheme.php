<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\Paths;

/** Only execute the inspected, bundled template code during an assessment. */
final class HealthTheme
{
    private const FILES = [
        'layouts/404.php' => '656fe7dd4ea4a6b7e6c9a3eed97bdae861932b049df75e78527c9ab2844db42e',
        'layouts/account.php' => '169e2ba6aefe04fb906c21ad514f708ebfe4e4fbb7a7c961ab2679d4ddd1a4e3',
        'layouts/archive.php' => '1f15de3b478e9c03ea27f99e19a2c144ef38765d0a155f0153710dc5128d244b',
        'layouts/base.php' => 'e52418bf9eea0e798f2b5ee896ab3fa4640035e9a44845b51ac9a512ccd2a7e5',
        'layouts/blog.php' => 'd28dea12bac4bd930c38d9c192fe1498088a92bd02f9666d1b5d5e6cc6710f87',
        'layouts/cart.php' => 'efc9730f6fe73469f8a3f3ecbc50f0e5dba2c7422f1c7db4d03134e1739d49eb',
        'layouts/checkout.php' => '4a6c85faacffa673538b3518441fc4854212a81d71772ff39e886a5af37a5c4e',
        'layouts/contact.php' => '2d177b7a7ba3f4c53e74c135f58e46070de388bc99b33f3769ca69faf7a239aa',
        'layouts/landing.php' => '723aecd2671b631203a5567ce5226a38495e273e9e7d62f47cea081d69ac16f6',
        'layouts/page.php' => '41eda304e7ff00e5234c89466d42211822bb988387812e8c5dd36a7461460c4f',
        'layouts/post.php' => '709118170b4663bc812e75f0f593314af60d8f8704d1dc93cef4c96d3a4635d3',
        'layouts/product.php' => '1111891302b295dd8547db4ea1a3a0f446a39e160d646ea75fd3dbf2563fa49d',
        'layouts/search.php' => '6f448bb56f2e6c3dfedd95cbf0aff40ee1378fc471a4c3d9117fc292c21628c2',
        'layouts/shop.php' => '9142fa1066c92b6dccf10ceb4dfda24ba3f4a5531a9aa57312be6c7a8ee28504',
        'partials/blocks/gallery.php' => '1268bd64474a04a7860335a9ac3fed86ef068d08f8046ff302e0357364e60245',
        'partials/blocks/posts.php' => 'f574e7184c10b5461bb7fa4da36db6589677fc5fc465e1120ea6a8bcdaa9b011',
        'partials/blocks/products.php' => '6fedd40ccff711d7b0d8299da5b8fd84e9fb098fd710ff32264fbe5550502cdc',
        'partials/blocks/widget.php' => '69264d31a326dc526a249e07312140de719391228e407ba96bf9308cab459737',
        'partials/collection.php' => 'daf0b3fc75425a00191cc2ade5e0ae4fe5a82f048107d79be2b783e4eee59160',
        'partials/comments.php' => '33b8046ea8117c63b87d6cea621560a1d638b37fef455c2aeaa3c1409f37958e',
        'partials/email.php' => 'faa817e61b8147e4e69b0456d4be08c4f077655042adf02321da526612acf7c2',
        'partials/footer.php' => '377e1d39940da1865d1ed899244be7739c3456ae5d8089186e93441ee5d44367',
        'partials/header.php' => '5872c58741b545b1e3e87f53f26612f780e57b23c9abdb8aa5924e3768a99623',
        'partials/latest-posts.php' => '0d988b65d43ab90a45fbe2b22da69f7400406cefdd7cd07fb89d5140097f596d',
        'theme.json' => '83f683f89ac6a1c56175d3bb08908eb87c38ebeb431d2fc502c01d624b36fcb7',
    ];

    /** Bind samples and assessments to the actual template revision, even for in-place edits. */
    public static function revision(Paths $paths, string $slug): ?string
    {
        $root = $paths->themePath($slug);
        if (is_link($paths->themePath()) || is_link($root) || !is_dir($root)) return null;
        $files = ['plugins' => $paths->dataPath('plugins/registry.json'),
            'regions' => $paths->contentPath('layout/page-regions.json'),
            'widgets' => $paths->contentPath('widgets/sidebar.json')];
        $count = $bytes = 0;
        try {
            $menus = $paths->contentPath('menus');
            if (is_link($menus)) return null;
            if (is_dir($menus)) {
                foreach (new \FilesystemIterator($menus, \FilesystemIterator::SKIP_DOTS) as $menu) {
                    if (++$count > 2000 || $menu->isLink()) return null;
                    if ($menu->getExtension() === 'json') $files['menu:' . $menu->getFilename()] = $menu->getPathname();
                }
            }
            $tree = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($tree as $entry) {
                if (++$count > 2000 || $entry->isLink()) return null;
                if ($entry->isFile() && in_array(strtolower($entry->getExtension()), ['php', 'json', 'html'], true)) {
                    $files['theme:' . substr($entry->getPathname(), strlen($root) + 1)] = $entry->getPathname();
                }
            }
            $hashes = [];
            foreach ($files as $key => $file) {
                if (is_link($file)) return null;
                if (!is_file($file)) continue;
                $size = @filesize($file);
                if ($size === false || ($bytes += $size) > 4194304 || !($hashes[$key] = @hash_file('sha256', $file))) return null;
            }
            return ContentRevision::for($hashes);
        } catch (\RuntimeException) {
            return null;
        }
    }

    public static function canRender(Paths $paths, string $slug): bool
    {
        // A copy can change branding and assets, but all executable files must still match.
        $root = $paths->themePath($slug);
        if (is_link($paths->themePath()) || is_link($root) || !is_dir($root)) return false;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $count = 0;
        foreach ($iterator as $entry) {
            if (++$count > 1000 || $entry->isLink()) return false;
            $relative = substr($entry->getPathname(), strlen($root) + 1);
            if (str_ends_with(strtolower($relative), '.php') && !isset(self::FILES[$relative])) return false;
        }
        foreach (self::FILES as $relative => $hash) {
            if ($relative === 'theme.json' && $slug !== 'default') continue;
            $file = $root . '/' . $relative;
            if (!is_file($file) || filesize($file) > 131072 || hash_file('sha256', $file) !== $hash) return false;
        }
        $comments = __DIR__ . '/../theme/default/partials/comments.php';
        if (is_link($comments) || !is_file($comments) || filesize($comments) > 131072
            || hash_file('sha256', $comments) !== self::FILES['partials/comments.php']) return false;
        // Avoid loading installed extension packages or running their hooks.
        $registry = $paths->dataPath('plugins/registry.json');
        if (is_file($registry)) {
            if (is_link($registry) || filesize($registry) > 65536) return false;
            $settings = json_decode((string)file_get_contents($registry), true);
            if (!is_array($settings) || in_array(true, (array)($settings['enabled'] ?? []), true)) return false;
        }
        return true;
    }
}
