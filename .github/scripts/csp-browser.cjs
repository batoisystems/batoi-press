// Run with Playwright on NODE_PATH, PHP on PATH and Google Chrome installed.
// node .github/scripts/csp-browser.cjs [screenshot-directory]
// All state is synthetic. Never accepts a site URL or an existing installation.
'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const { execFileSync, spawn } = require('node:child_process');
const { once } = require('node:events');
const { setTimeout: delay } = require('node:timers/promises');
const { chromium } = require('playwright');

const checkout = path.resolve(__dirname, '../..');
const screenshots = path.resolve(process.argv[2] || 'output/playwright/csp');
const password = crypto.randomBytes(24).toString('hex');
const script = "document.querySelector('#next').addEventListener('click', () => { document.querySelector('#slide').textContent = 'Second slide'; });";
const hash = "'sha256-" + crypto.createHash('sha256').update(script).digest('base64') + "'";

function install(root, base) {
    // Copy only application code and bundled assets. No live settings, sessions, content or plugins.
    for (const part of ['autoload.php', 'admin', 'aif', 'api', 'application', 'core', 'helpers', 'mcp',
        'security', 'updates', 'theme/default', 'uif']) {
        fs.cpSync(path.join(checkout, 'radpress', part), path.join(root, 'radpress', part), { recursive: true });
    }
    for (const part of ['index.php', 'assets/css', 'assets/js', 'assets/img', 'assets/uif']) {
        fs.cpSync(path.join(checkout, 'public_html', part), path.join(root, 'public_html', part), { recursive: true });
    }
    for (const dir of ['config', 'content/posts', 'content/menus', 'data/cache', 'data/locks', 'data/log',
        'data/security', 'data/tmp', 'data/sessions']) {
        fs.mkdirSync(path.join(root, 'radpress', dir), { recursive: true });
    }
    const json = (file, data) => fs.writeFileSync(path.join(root, 'radpress', file + '.json'), JSON.stringify(data));
    json('config/paths', { public_root: 'public_html', radpress: 'radpress', app: 'radpress/app',
        config: 'radpress/config', content: 'radpress/content', data: 'radpress/data', theme: 'radpress/theme' });
    json('config/site', { name: 'Press QA', base_url: base, homepage: 'home', theme: 'default',
        locale: 'en', timezone: 'UTC', show_theme_toggle: true, public_page_cache: true, public_page_cache_paths: ['/'] });
    json('config/security', { headers: { csp_mode: 'enforce', csp_managed: true } });
    json('config/users', { users: [{ username: 'owner', role: 'owner', created_at: '2021-01-01T00:00:00Z',
        password_hash: execFileSync('php', ['-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'],
            { input: password, encoding: 'utf8' }) }] });
    json('config/update', { current_version: '4.21.0' });
    json('content/menus/main', { items: [
        { id: 'mi_home', type: 'link', label: 'Home', url: '/' },
        { id: 'mi_contact', type: 'link', label: 'Contact', url: '/contact' },
    ] });
    for (const slug of ['home', 'contact']) {
        const folder = 'content/pages/' + slug;
        fs.mkdirSync(path.join(root, 'radpress', folder), { recursive: true });
        json(folder + '/meta', { id: 'pg_' + slug, slug, status: 'published', title: slug === 'home' ? 'Home' : 'Contact',
            template: slug === 'home' ? 'page' : 'contact' });
        fs.writeFileSync(path.join(root, 'radpress', folder, 'body.html'), '<p>Press browser test</p>');
    }
    // Only this literal theme script should receive a hash. Test the real Versatile menu and color toggle.
    const file = path.join(root, 'radpress/theme/default/layouts/page.php');
    fs.appendFileSync(file, `<section aria-label="Slideshow"><p id="slide">First slide</p>
<button class="bp-button" id="next">Next slide</button></section><script>${script}</script>\n`);
    fs.writeFileSync(path.join(root, 'router.php'), `<?php
$web = __DIR__ . '/public_html';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$asset = realpath($web . $path);
if ($asset && str_starts_with($asset, $web . '/assets/') && is_file($asset)) return false;
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $web . '/index.php';
require $_SERVER['SCRIPT_FILENAME'];
`);
}

async function policy(response, category, status = 200) {
    assert.equal(response.status(), status, response.url());
    const headers = (await response.headersArray()).filter(h => /^content-security-policy(-report-only)?$/i.test(h.name));
    assert.equal(headers.length, 1, 'Expected one policy');
    assert.equal(headers[0].name.toLowerCase(), 'content-security-policy');
    const value = headers[0].value;
    assert.match(value, /script-src-attr 'none'/);
    assert.doesNotMatch(value, /script-src[^;]*(unsafe-inline|unsafe-eval|\*)/);
    assert.ok(value.includes('report-uri /csp-report?category=' + category), value);
    return value;
}

async function snapshot(page, name) {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    await page.screenshot({ path: path.join(screenshots, name + '.png'), animations: 'disabled' });
    assert.ok(overflow <= 1, name + ' horizontal overflow ' + overflow);
}

async function denial(page, root, revision) {
    await page.evaluate(() => {
        window.violations = [];
        document.addEventListener('securitypolicyviolation', e => window.violations.push(e.blockedURI));
        const inline = document.createElement('script');
        inline.textContent = 'window.unexpectedExecution = true;';
        document.body.append(inline);
        const external = document.createElement('script');
        external.src = 'https://blocked.example.test/never.js?secret=omit';
        document.body.append(external);
    });
    await page.waitForFunction(() => window.violations.includes('inline')
        && window.violations.some(url => url.startsWith('https://blocked.example.test')));
    assert.equal(await page.evaluate(() => window.unexpectedExecution), undefined);
    const file = path.join(root, 'radpress/data/security/csp-reports.json');
    for (let i = 0; i < 50; i++) {
        if (fs.existsSync(file)) {
            const raw = fs.readFileSync(file, 'utf8');
            assert.doesNotMatch(raw, /never\.js|secret=omit|unexpectedExecution/);
            const rows = Object.values(JSON.parse(raw).groups).filter(row =>
                row.category === 'public' && row.revision === revision && row.theme === 'default');
            if (['inline', 'https://blocked.example.test'].every(origin => rows.some(row => row.origin === origin))) return;
        }
        await delay(100);
    }
    assert.fail('Missing Chrome reports for revision ' + revision);
}

async function signIn(page) {
    assert.ok(!(await policy(await page.goto('/admin/login'), 'admin')).includes(hash));
    await page.fill('[name=username]', 'owner');
    await page.fill('[name=password]', password);
    await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Log In' }).click()]);
    const admin = await policy(await page.goto('/admin/security#csp'), 'admin');
    assert.ok(!admin.includes(hash));
    const panel = page.locator('#csp');
    await panel.waitFor();
    return panel;
}

async function exercise(browser, base, root, mobile) {
    const name = mobile ? 'mobile' : 'desktop';
    const context = await browser.newContext({ baseURL: base, colorScheme: 'light', isMobile: mobile, hasTouch: mobile,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 960 } });
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors = [];
    let injecting = false;
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', msg => {
        if (msg.type() === 'error' && /content security policy/i.test(msg.text()) && !injecting) errors.push(msg.text());
    });
    const fresh = await page.goto('/?uncached=1');
    const baseline = await policy(fresh, 'public');
    assert.equal(fresh.headers()['x-press-cache'], undefined);
    assert.ok(baseline.includes(hash), 'Trusted script missing from ' + baseline);
    const warm = await page.goto('/');
    assert.equal(await policy(warm, 'public'), baseline);
    assert.ok(['MISS', 'HIT'].includes(warm.headers()['x-press-cache']), 'Cache unavailable');
    if (!mobile) assert.equal(warm.headers()['x-press-cache'], 'MISS');
    const hit = await page.goto('/');
    assert.equal(hit.headers()['x-press-cache'], 'HIT');
    assert.equal(await policy(hit, 'public'), baseline);
    await page.locator('#next').click();
    assert.equal(await page.locator('#slide').innerText(), 'Second slide');
    await snapshot(page, name + '-home');
    assert.deepEqual(errors, []);
    if (!mobile) {
        injecting = true;
        await denial(page, root, baseline.match(/revision=([0-9a-f]{16})/)[1]);
        injecting = false;
    }
    if (mobile) {
        await page.locator('.bp-nav-toggle').click();
        assert.equal(await page.locator('.bp-nav-toggle').getAttribute('aria-expanded'), 'true');
    }
    await page.locator('[data-bp-mode-toggle]').click();
    assert.equal(await page.locator('html').getAttribute('data-bp-color-mode'), 'dark');
    const [contact] = await Promise.all([page.waitForNavigation(), page.locator('nav a[href="/contact"]').click()]);
    assert.ok(!(await policy(contact, 'public')).includes(hash));
    assert.equal(await page.locator('html').getAttribute('data-bp-color-mode'), 'dark');
    // Exercise the actual form POST and error rendering. Leave required fields empty so no mail is generated.
    const [invalid] = await Promise.all([page.waitForNavigation(), page.locator('.bp-contact-form').evaluate(form => {
        form.noValidate = true;
        form.requestSubmit();
    })]);
    await policy(invalid, 'public', 422);
    assert.match(await page.locator('body').innerText(), /Enter your message/);
    await snapshot(page, name + '-contact');
    const panel = await signIn(page);
    for (const action of ['validate', 'rebuild']) {
        const [result] = await Promise.all([page.waitForNavigation(), panel.locator('button[value="' + action + '"]').click()]);
        await policy(result, 'admin');
        assert.match(await page.locator('body').innerText(), action === 'validate' ? /Website policy validated/ : /Policy rebuilt/);
    }
    await panel.locator('summary').filter({ hasText: 'Recent violations' }).click();
    assert.match(await panel.innerText(), /blocked\.example\.test/);
    await panel.evaluate(element => element.scrollIntoView());
    await snapshot(page, name + '-security');
    await panel.locator('summary').filter({ hasText: 'Advanced' }).click();
    await panel.locator('pre').scrollIntoViewIfNeeded();
    await snapshot(page, name + '-policy');
    assert.deepEqual(errors, []);
    await context.close();
    console.log(name + ' passed');
}

async function permissionChanges(browser, base, root) {
    // A template change requests a new third-party script. The owner and public visitor have separate sessions.
    const source = 'https://press-cdn.example.org/slider.js';
    const template = path.join(root, 'radpress/theme/default/layouts/page.php');
    const original = fs.readFileSync(template);
    fs.appendFileSync(template, '<script src="' + source + '"></script>');
    const owner = await browser.newPage({ baseURL: base, viewport: { width: 390, height: 844 }, isMobile: true });
    const visitor = await browser.newPage({ baseURL: base });
    owner.setDefaultTimeout(6000);
    let loads = 0;
    await visitor.route(source, route => {
        loads++;
        return route.fulfill({ contentType: 'application/javascript', body: 'window.sliderLoaded = true;' });
    });
    const check = async (approved, cache) => {
        // Chrome disables caching during interception. Check the same policy on an ordinary anonymous GET.
        const cached = await visitor.request.get('/');
        assert.equal(cached.headers()['x-press-cache'], cache);
        const header = await policy(await visitor.goto('/?slider=1'), 'public');
        assert.equal(header, cached.headers()['content-security-policy']);
        assert.equal(header.includes(source), approved);
        assert.equal(await visitor.evaluate(() => window.sliderLoaded === true), approved);
    };
    await check(false, 'MISS');
    const panel = await signIn(owner);
    for (const [action, valid] of [['approve', false], ['approve', true], ['revoke', true]]) {
        if (action === 'revoke') await panel.locator('summary').filter({ hasText: 'Approved external services' }).click();
        const item = panel.locator('.bp-csp-request').filter({ hasText: source });
        await item.locator('summary').click();
        if (!valid) await snapshot(owner, 'mobile-permission');
        await item.locator('[name=current_password]').fill(valid ? password : 'incorrect');
        const [response] = await Promise.all([owner.waitForNavigation(), item.locator('button[value="' + action + '"]').click()]);
        const admin = await policy(response, 'admin', valid ? 200 : 403);
        assert.ok(!admin.includes(source));
        await check(valid && action === 'approve', valid ? 'MISS' : 'HIT');
        if (action === 'approve' && valid) await check(true, 'HIT');
    }
    assert.equal(loads, 2);
    await owner.close();
    await visitor.close();
    fs.writeFileSync(template, original);
    console.log('Owner reauthentication, approval, revocation and anonymous cache invalidation passed');
}

async function integrations(browser, base, root) {
    // Use the real Press integration code. Provider responses are local fixtures, including both frame documents.
    const site = path.join(root, 'radpress/config/site.json');
    fs.writeFileSync(site, JSON.stringify({ ...JSON.parse(fs.readFileSync(site, 'utf8')),
        font_stylesheet_url: 'https://fonts.googleapis.com/css2?family=Example' }));
    fs.writeFileSync(path.join(root, 'radpress/config/integrations.json'), JSON.stringify({
        analytics_measurement_id: 'G-QA00000000', recaptcha_site_key: 'qa-key', recaptcha_version: 'v3',
    }));
    fs.appendFileSync(path.join(root, 'radpress/theme/default/layouts/page.php'), `
<iframe title="Map" src="https://www.google.com/maps/embed?pb=qa"></iframe>
<iframe title="Video" src="https://www.youtube-nocookie.com/embed/example"></iframe>`);
    const providers = new Map([
        ['https://fonts.googleapis.com/css2?family=Example', ['text/css', 'body{--qa-fonts:loaded}']],
        ['https://www.googletagmanager.com/gtag/js?id=G-QA00000000', ['application/javascript', 'window.analyticsLoaded=true;']],
        ['https://www.google.com/recaptcha/api.js?render=qa-key', ['application/javascript',
            'window.grecaptcha={ready:cb=>cb(), execute:(key,options)=>key+"-"+options.action};']],
        ['https://www.google.com/maps/embed?pb=qa', ['text/html', '<p>Map loaded</p>']],
        ['https://www.youtube-nocookie.com/embed/example', ['text/html', '<p>Video loaded</p>']],
    ]);
    const context = await browser.newContext({ baseURL: base, serviceWorkers: 'block' });
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', msg => {
        if (msg.type() === 'error' && /content security policy/i.test(msg.text())) errors.push(msg.text());
    });
    await context.route('**/*', route => {
        const url = route.request().url();
        if (new URL(url).origin === base) return route.continue();
        if (!providers.has(url)) {
            errors.push('Unexpected provider: ' + url);
            return route.abort();
        }
        const [contentType, body] = providers.get(url);
        return route.fulfill({ contentType, body });
    });
    const home = await policy(await page.goto('/?providers=1'), 'public');
    assert.match(home, /fonts\.gstatic\.com\/s\//);
    assert.doesNotMatch(home, /recaptcha/);
    assert.ok(await page.evaluate(() => window.analyticsLoaded && window.dataLayer.some(entry =>
        entry[0] === 'config' && entry[1] === 'G-QA00000000')));
    assert.equal(await page.evaluate(() => getComputedStyle(document.body).getPropertyValue('--qa-fonts')), 'loaded');
    for (const title of ['Map', 'Video']) {
        assert.equal(await page.frameLocator('iframe[title="' + title + '"]').locator('p').innerText(), title + ' loaded');
    }
    const contact = await policy(await page.goto('/contact'), 'public');
    assert.match(contact, /www\.google\.com\/recaptcha\//);
    assert.doesNotMatch(contact, /maps\/embed|youtube-nocookie/);
    const [invalid] = await Promise.all([page.waitForNavigation(), page.locator('.bp-contact-form').evaluate(form => {
        form.noValidate = true;
        form.requestSubmit();
    })]);
    await policy(invalid, 'public', 422);
    assert.equal(new URLSearchParams(invalid.request().postData()).get('g-recaptcha-response'), 'qa-key-contact');
    const admin = await policy(await page.goto('/admin/login'), 'admin');
    assert.doesNotMatch(admin, /google|gstatic|youtube|recaptcha/);
    assert.deepEqual(errors, []);
    await context.close();
    console.log('Intercepted Analytics, reCAPTCHA, map, video and font stylesheet passed');
}

(async () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'press-csp-browser-'));
    let server, browser, diagnostics = '';
    try {
        const socket = net.createServer();
        socket.listen(0, '127.0.0.1');
        await once(socket, 'listening');
        const address = '127.0.0.1:' + socket.address().port;
        socket.close();
        const base = 'http://' + address;
        install(root, base);
        fs.mkdirSync(screenshots, { recursive: true, mode: 0o700 });
        server = spawn('php', ['-d', 'disable_functions=mail', '-S', address, '-t', 'public_html', 'router.php'], { cwd: root });
        server.stderr.on('data', chunk => {
            diagnostics = (diagnostics + String(chunk).split('\n').filter(line => !/Closing|Accepted|\[200\]: GET/.test(line)).join('\n')).slice(-1800);
        });
        browser = await chromium.launch({ channel: 'chrome', headless: true, args: [
            '--disable-background-networking', '--no-proxy-server', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        ] });
        console.log('Chrome ' + browser.version());
        for (const mobile of [false, true]) await exercise(browser, base, root, mobile);
        await permissionChanges(browser, base, root);
        await integrations(browser, base, root);
        console.log('Screenshots in ' + screenshots);
    } catch (error) {
        console.error(diagnostics);
        throw error;
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        fs.rmSync(root, { recursive: true, force: true });
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
