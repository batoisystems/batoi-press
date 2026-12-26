<?php
declare(strict_types=1);

require dirname(__DIR__) . '/radpress/autoload.php';
require dirname(__DIR__) . '/radpress/helpers/url.php';

use Batoi\Press\Core\SocialMetadata;
use Batoi\Press\Security\Password;
use Batoi\Press\Update\DeploymentPermissions;

$root = dirname(__DIR__);
$configDir = $root . '/radpress/config';
$lock = $configDir . '/installed.lock';

header('Content-Type: text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; frame-src 'none'; form-action 'self'; script-src 'self'; script-src-attr 'none'; style-src 'self'; img-src 'self' data:");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

function bp_install_esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bp_install_layout(string $title, string $body): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . bp_install_esc($title) . ' | Batoi Press</title><link rel="stylesheet" href="' . bp_install_esc(bp_url('/assets/uif/uif.css')) . '"><link rel="stylesheet" href="' . bp_install_esc(bp_url('/assets/css/style.css')) . '"><script src="' . bp_install_esc(bp_url('/assets/uif/uif.iife.js')) . '" defer></script><script src="' . bp_install_esc(bp_url('/assets/uif/uif.js')) . '" defer></script></head><body class="bp-install-body"><main class="bp-installer-shell">' . $body . '</main></body></html>';
}

function bp_install_write(string $path, array|string $data): void
{
    $previousMask = umask(umask() | 0022);
    try {
        $store = new \Batoi\Press\Core\FileStore();
        if (is_array($data)) {
            $store->writeJson($path, $data);
        } else {
            $store->write($path, $data);
        }
    } finally {
        umask($previousMask);
    }
}

function bp_install_ensure_dirs(string $root): bool
{
    foreach ([
        'radpress/content/media',
        'radpress/data/backups',
        'radpress/data/cache',
        'radpress/data/export',
        'radpress/data/log',
        'radpress/data/sessions',
        'radpress/data/tmp',
        'radpress/data/versions',
        'public_html/assets/site',
    ] as $dir) {
        $path = $root . '/' . $dir;
        if (!is_dir($path) && !mkdir($path, 0755, true) && !is_dir($path)) return false;
        if ($dir !== 'public_html/assets/site' && !is_writable($path)) return false;
    }
    return true;
}

function bp_install_has_owner(string $configDir): bool
{
    $usersFile = $configDir . '/users.json';
    $decoded = is_file($usersFile) ? json_decode((string)file_get_contents($usersFile), true) : [];
    $users = is_array($decoded) && is_array($decoded['users'] ?? null) ? $decoded['users'] : [];

    foreach ($users as $user) {
        if (is_array($user) && ($user['role'] ?? '') === 'owner' && ($user['username'] ?? '') !== '') {
            return true;
        }
    }

    return false;
}

$hasOwner = bp_install_has_owner($configDir);
$hasLock = is_file($lock);

if ($hasOwner || $hasLock) {
    bp_install_layout('Installation Already Complete', '<section class="bp-installer-panel bp-uif-surface"><div class="bp-section-kicker">Setup locked</div><h1>Installation Already Complete</h1><p>Browser setup is closed when an owner or installation lock exists. Removing the lock alone cannot replace an existing owner.</p><p>Use the admin login or the documented server recovery procedure.</p><p class="bp-actions"><a class="bp-button bp-button-secondary" href="' . bp_install_esc(bp_url('/')) . '">View site</a><a class="bp-button" href="' . bp_install_esc(bp_url('/admin/login')) . '">Admin login</a></p></section>');
    exit;
}

$usersPath = $configDir . '/users.json';
if (is_file($usersPath) && !is_array(json_decode((string)file_get_contents($usersPath), true))) {
    http_response_code(503);
    bp_install_layout('Setup requires recovery', '<h1>Setup requires recovery</h1><p>Account storage is unreadable. Repair it through server access; browser setup cannot replace it.</p>');
    exit;
}

$setupCsrf = new \Batoi\Press\Security\Csrf(new \Batoi\Press\Security\Session('batoi_press_setup', $root . '/radpress/data/sessions'));

$checks = [
    'Config writable' => is_writable($configDir),
    'Content writable' => is_writable($root . '/radpress/content'),
    'Data writable' => is_writable($root . '/radpress/data'),
    'Theme readable' => is_readable($root . '/radpress/theme'),
];

foreach (\Batoi\Press\Core\RuntimeCapabilities::rows() as $capability) {
    if ($capability['level'] === 'core') $checks[$capability['name']] = $capability['available'];
}

$errors = [];
foreach ($checks as $label => $ok) {
    if (!$ok) {
        $errors[] = $label . ' check failed.';
    }
}

if (DIRECTORY_SEPARATOR === '/') {
    foreach (['index.php', 'admin.php', 'install.php'] as $script) {
        $mode = @fileperms(__DIR__ . '/' . $script);
        if ($mode === false || ($mode & 0022) !== 0) {
            $errors[] = 'Set public_html/' . $script . ' to mode 0644 and check its hosting account ownership.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors === []) {
    if (!$setupCsrf->validate(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) $errors[] = 'Security token expired. Reload setup before submitting.';
    $siteName = trim((string)($_POST['site_name'] ?? ''));
    $baseUrl = trim((string)($_POST['base_url'] ?? ''));
    $username = trim((string)($_POST['username'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($siteName === '') {
        $errors[] = 'Site name is required.';
    }
    if (SocialMetadata::siteBase($baseUrl) === '') {
        $errors[] = 'A valid base URL is required.';
    }
    if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
        $errors[] = 'Username must be 3-64 characters and use letters, numbers, dot, underscore, or dash.';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Email address is invalid.';
    }
    if (strlen($password) < 10) {
        $errors[] = 'Password must be at least 10 characters.';
    }

    if ($errors === []) {
        DeploymentPermissions::repairLegacy($root);
        $previousMask = umask(0077);
        try {
            $setupLock = fopen($configDir . '/setup.lock', 'c+');
        } finally {
            umask($previousMask);
        }
        if ($setupLock === false || !flock($setupLock, LOCK_EX) || is_file($lock) || bp_install_has_owner($configDir)) {
            http_response_code(409);
            bp_install_layout('Setup unavailable', '<h1>Setup unavailable</h1><p>Another setup request completed or account storage is unavailable. Reload before continuing.</p>');
            exit;
        }
        if (!bp_install_ensure_dirs($root)) {
            http_response_code(503);
            bp_install_layout('Setup storage unavailable', '<h1>Setup storage unavailable</h1><p>Check that the PHP account can write to the Batoi Press runtime directories, then reload setup.</p>');
            exit;
        }

        bp_install_write($configDir . '/site.json', [
            'name' => $siteName,
            'tagline' => 'A secure, database-free CMS and publishing engine aligned with Batoi RAD.',
            'base_url' => rtrim($baseUrl, '/'),
            'theme' => 'default',
            'search_enabled' => true,
            'brand_display' => 'text',
            'brand_logo_alt' => $siteName,
            'locale' => 'en',
            'timezone' => date_default_timezone_get() ?: 'UTC',
        ]);

        bp_install_write($configDir . '/users.json', [
            'users' => [[
                'username' => $username,
                'email' => $email,
                'role' => 'owner',
                'password_hash' => Password::hash($password),
                'created_at' => date(DATE_ATOM),
            ]],
        ]);

        $securityFile = $configDir . '/security.json';
        $security = is_file($securityFile) ? json_decode((string)file_get_contents($securityFile), true) : [];
        $security = is_array($security) ? $security : [];
        $security['headers']['csp_mode'] ??= 'enforce';
        if (!array_key_exists('content_security_policy', $security['headers'])) $security['headers']['csp_managed'] ??= true;
        $security['security_key'] = bin2hex(random_bytes(32));
        $security['installer_lock'] = 'radpress/config/installed.lock';
        bp_install_write($securityFile, $security);

        bp_install_write($lock, 'installed ' . date(DATE_ATOM) . "\n");
        flock($setupLock, LOCK_UN);
        fclose($setupLock);

        bp_install_layout('Installation Complete', '<section class="bp-installer-panel bp-uif-surface"><div class="bp-section-kicker">Ready</div><h1>Installation Complete</h1><p>The installer is now locked by <code>radpress/config/installed.lock</code>.</p><p class="bp-actions"><a class="bp-button" href="' . bp_install_esc(bp_url('/admin/login')) . '">Log in to admin</a><a class="bp-button bp-button-secondary" href="' . bp_install_esc(bp_url('/')) . '">View site</a></p></section>');
        exit;
    }
}

$body = '<section class="bp-installer-hero"><div><div class="bp-section-kicker">Batoi Press</div><h1>Install Batoi Press</h1><p>Set up your database-free CMS and create the first owner account.</p></div><div class="bp-installer-badge">PHP ' . bp_install_esc(PHP_VERSION) . '</div></section>';
if ($errors !== []) {
    $body .= '<section class="bp-error" aria-labelledby="bp-install-errors" tabindex="-1" autofocus><h2 id="bp-install-errors">Review required</h2><ul>';
    foreach ($errors as $error) {
        $body .= '<li>' . bp_install_esc($error) . '</li>';
    }
    $body .= '</ul></section>';
}
if ($hasLock && !$hasOwner) {
    $body .= '<div class="bp-notice"><strong>Setup lock will be refreshed:</strong> <code>radpress/config/installed.lock</code> exists, but no owner account was found. Complete the form below to repair setup and create the first owner.</div>';
}

$body .= '<dl class="bp-stats bp-checks">';
foreach ($checks as $label => $ok) {
    $body .= '<div class="' . ($ok ? 'is-ok' : 'is-error') . '"><dt>' . bp_install_esc($label) . '</dt><dd>' . ($ok ? 'Ready' : 'Needs attention') . '</dd></div>';
}
$body .= '</dl>';

if ($errors === [] || $_SERVER['REQUEST_METHOD'] === 'POST') {
    $detectedBase = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost') . bp_base_path();
    $siteValue = bp_install_esc(trim((string)($_POST['site_name'] ?? 'Batoi Press')));
    $baseValue = bp_install_esc(trim((string)($_POST['base_url'] ?? $detectedBase)));
    $usernameValue = bp_install_esc(trim((string)($_POST['username'] ?? '')));
    $emailValue = bp_install_esc(trim((string)($_POST['email'] ?? '')));
    $body .= '<form method="post" class="bp-form bp-installer-form bp-uif-surface">';
    $body .= $setupCsrf->field();
    $body .= '<div class="bp-form-section"><div><h2>Site</h2><p>Name the site and confirm the public URL used for links and feeds.</p></div><div class="bp-form-grid"><label>Site Name <input type="text" name="site_name" value="' . $siteValue . '" required></label><label>Base URL <input type="url" name="base_url" value="' . $baseValue . '" required></label></div></div>';
    $body .= '<div class="bp-form-section"><div><h2>Owner</h2><p>Create the first owner account. Use a strong password of at least 10 characters.</p></div><div class="bp-form-grid">'
        . '<div><label for="bp-install-username">Owner Username</label><input type="text" id="bp-install-username" name="username" value="' . $usernameValue . '" autocomplete="username" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9._\-]{3,64}" aria-describedby="bp-install-username-help"><span class="bp-field-help" id="bp-install-username-help">Use 3–64 letters, numbers, dots, underscores, or dashes.</span></div>'
        . '<label>Owner Email <input type="email" name="email" value="' . $emailValue . '" autocomplete="email"></label><label class="bp-field-wide">Owner Password <input type="password" name="password" autocomplete="new-password" required minlength="10"></label></div></div>';
    $body .= '<div class="bp-form-actions"><button type="submit">Install Batoi Press</button></div>';
    $body .= '</form>';
}

bp_install_layout('Install', $body);
