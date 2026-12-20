// Re-applies the native-desktop-kit customisations to the project's published Electron project (nativephp/electron).
//
// NativePHP re-mirrors that folder from vendor/ on `composer update` (native:install --publish), which would erase
// our changes. This script is idempotent. Run it with `php artisan desktop:patch` (`desktop:install` also adds that to
// composer.json's post-update-cmd, after native:install), or by hand from the project folder:
//     node vendor/limon/native-desktop-kit/resources/electron/apply-overrides.mjs [--project=<path>]
//
// Override 1 - runtime window icon: POST /api/window/icon {path} swaps the icon of every open window (title bar,
// taskbar, sub-windows; dock on macOS) and new windows open with it (see Branding\NativeBranding).
// Override 2 - windows the page opens itself (window.open: statements, print views...) get the current icon too.
// Override 3 - keep running in the tray: closing the main window only hides it (see desktop.ts, Desktop::syncTray()).
// Override 4 - one running instance: opening the app again brings the running one (also from the tray) to the front.
// Override 5 - faster start: compiled views are only rebuilt after an install or update, not on every launch.
// Override 6 - startup check: an app that ends up with no window says so and quits, instead of staying hidden and
// blocking every later launch; opening it again while it is still closing starts it once it has gone.
// Override 7 and 8 - loading screen: startup no longer freezes the app, and NativePHP's splash window (public/splash.html)
// stays until the first window is on screen without covering messages.
import { execSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const projectArg = process.argv.find((a) => a.startsWith('--project='));
const project = projectArg ? projectArg.slice('--project='.length) : process.cwd();
const root = join(project, 'nativephp', 'electron');
const tag = '[desktop-kit]';

const target = join(root, 'electron-plugin', 'src', 'server', 'api', 'window.ts');
const compiled = join(root, 'electron-plugin', 'dist', 'server', 'api', 'window.js');

if (!existsSync(target)) {
    console.log(`${tag} nativephp/electron is not published (run: php artisan native:install --publish); nothing to patch.`);
    process.exit(0);
}

/** A patch is already there when its marker comment (new, or the earlier "GMS:" spelling) is in the source. */
const marked = (text, name) => text.includes(`native-desktop-kit: ${name}`) || text.includes(`GMS: ${name}`);

function anchorsOrExit(text, file, anchors) {
    for (const a of anchors) {
        if (!text.includes(a)) {
            console.error(`${tag} Cannot patch ${file}: an anchor was not found. NativePHP changed; update apply-overrides.mjs.\n  missing: ${a.split('\n')[0]}`);
            process.exit(1);
        }
    }
}

let src = readFileSync(target, 'utf8');
let changed = false;

// ---- Override 1: runtime icon route + every new window opens with the current icon
if (!marked(src, 'swap the icon')) {
    const fromImport = "import { BrowserWindow } from 'electron';";
    const fromRoute = "router.post('/always-on-top', (req, res) => {";
    const fromIcon = "...(process.platform === 'linux' ? { icon: state.icon } : {}),";
    anchorsOrExit(src, 'window.ts', [fromImport, fromRoute, fromIcon]);

    src = src
        .replace(fromImport, "import { app, BrowserWindow, nativeImage } from 'electron';")
        .replace(
            fromRoute,
            `// native-desktop-kit: swap the icon of every open window (title bar + taskbar on Windows/Linux, dock on macOS) and
// remember it so windows opened later get the same one. Body: { path: absolute path to a PNG/ICO/JPG }.
router.post('/icon', (req, res) => {
    const { path } = req.body;
    const image = typeof path === 'string' && path !== '' ? nativeImage.createFromPath(path) : null;

    if (!image || image.isEmpty()) {
        res.status(422).json({ error: 'Icon file is missing or not a readable image.' });
        return;
    }

    state.icon = path;

    for (const win of BrowserWindow.getAllWindows()) {
        if (!win.isDestroyed()) {
            win.setIcon(image);
        }
    }

    if (process.platform === 'darwin' && app.dock) {
        app.dock.setIcon(image);
    }

    res.sendStatus(200);
});

${fromRoute}`,
        )
        .replace(fromIcon, "// native-desktop-kit: every platform, so new windows/sub-windows open with the current icon.\n        ...(state.icon ? { icon: state.icon } : {}),");

    writeFileSync(target, src);
    changed = true;
    console.log(`${tag} Patched electron-plugin window.ts (runtime icon route).`);
}

// ---- Override 2: windows opened by the page itself
const indexTarget = join(root, 'electron-plugin', 'src', 'index.ts');
const indexCompiled = join(root, 'electron-plugin', 'dist', 'index.js');
let index = readFileSync(indexTarget, 'utf8');
let indexChanged = false;

if (!marked(index, 'windows the page opens')) {
    const fromImport = "import CrossProcessExports, { app, powerMonitor, session } from 'electron';";
    const fromHook = `        app.on('browser-window-created', (_, window) => {
            optimizer.watchWindowShortcuts(window);
        });`;
    anchorsOrExit(index, 'index.ts', [fromImport, fromHook]);

    index = index.replace(fromImport, "import CrossProcessExports, { app, nativeImage, powerMonitor, session } from 'electron';").replace(
        fromHook,
        `        app.on('browser-window-created', (_, window) => {
            optimizer.watchWindowShortcuts(window);

            // native-desktop-kit: windows the page opens itself (window.open: statements, print views...) are not created
            // through NativePHP's window API, so give them the current icon here.
            if (state.icon) {
                const image = nativeImage.createFromPath(state.icon);
                if (!image.isEmpty()) {
                    window.setIcon(image);
                }
            }
        });`,
    );
    writeFileSync(indexTarget, index);
    indexChanged = true;
    console.log(`${tag} Patched electron-plugin index.ts (icon for page-opened windows).`);
}

// ---- Override 3: keep running in the tray. A new plugin route file plus two small hooks.
const apiDir = join(root, 'electron-plugin', 'src', 'server');
const desktopSrc = join(here, 'desktop.ts');
const desktopDst = join(apiDir, 'api', 'desktop.ts');
const desktopCompiled = join(root, 'electron-plugin', 'dist', 'server', 'api', 'desktop.js');
let desktopChanged = false;

if (!existsSync(desktopDst) || readFileSync(desktopDst, 'utf8') !== readFileSync(desktopSrc, 'utf8')) {
    writeFileSync(desktopDst, readFileSync(desktopSrc, 'utf8'));
    desktopChanged = true;
    console.log(`${tag} Installed electron-plugin api/desktop.ts.`);
}

const apiTarget = join(apiDir, 'api.ts');
let apiTs = readFileSync(apiTarget, 'utf8');
if (!apiTs.includes('desktopRoutes')) {
    const fromImport = "import windowRoutes from './api/window.js';";
    const fromUse = "httpServer.use('/api/window', windowRoutes);";
    anchorsOrExit(apiTs, 'server/api.ts', [fromImport, fromUse]);
    apiTs = apiTs
        .replace(fromImport, `import desktopRoutes from './api/desktop.js';\n${fromImport}`)
        .replace(fromUse, `${fromUse}\n        httpServer.use('/api/desktop', desktopRoutes);`);
    writeFileSync(apiTarget, apiTs);
    desktopChanged = true;
    console.log(`${tag} Patched electron-plugin server/api.ts (desktop route).`);
}

src = readFileSync(target, 'utf8');
if (!marked(src, 'keep running in the tray')) {
    const fromImport = "import mergePreferences from '../webPreferences.js';";
    const fromClose = `    window.on('close', () => {
        if (state.windows[id]) {`;
    anchorsOrExit(src, 'window.ts (close handler)', [fromImport, fromClose]);
    src = src.replace(fromImport, `${fromImport}\nimport { desktop } from './desktop.js';`).replace(
        fromClose,
        `    window.on('close', (event) => {
        // native-desktop-kit: keep running in the tray - closing the main window only hides it (a real quit sets desktop.quitting first).
        if (id === 'main' && desktop.closeToTray && !desktop.quitting) {
            event.preventDefault();
            window.hide();

            return;
        }

        if (state.windows[id]) {`,
    );
    writeFileSync(target, src);
    desktopChanged = true;
    console.log(`${tag} Patched electron-plugin window.ts (close to tray).`);
}

// ---- Override 4: one running instance. Opening the app again (desktop shortcut, Start menu...) brings the running one to
// the front - also when it only sits in the tray - instead of starting a second copy next to it.
index = readFileSync(indexTarget, 'utf8');
if (!marked(index, 'one running instance')) {
    const fromClass = 'class NativePHP {';
    const fromListeners = '    private addEventListeners(app: Electron.CrossProcessExports.App) {';
    anchorsOrExit(index, 'index.ts (single instance)', [fromClass, fromListeners]);
    index = index
        .replace(
            fromClass,
            `// native-desktop-kit: one running instance - a second launch exits at once (before any window or splash screen);
// the running app shows its window instead (see showRunningInstance).
if (!app.requestSingleInstanceLock()) {
    app.exit(0);
}

${fromClass}`,
        )
        .replace(
            fromListeners,
            `${fromListeners}
        app.on('second-instance', () => this.showRunningInstance());
`,
        )
        .replace(
            fromListeners,
            `    /** native-desktop-kit: bring the main window to the front, also when it is minimized or hidden in the tray. */
    private showRunningInstance() {
        const window = state.windows['main'] ?? Object.values(state.windows)[0];
        if (!window || window.isDestroyed()) {
            return;
        }
        if (window.isMinimized()) {
            window.restore();
        }
        window.show();
        window.focus();
    }

${fromListeners}`,
        );
    writeFileSync(indexTarget, index);
    indexChanged = true;
    console.log(`${tag} Patched electron-plugin index.ts (one running instance).`);
}

// ---- Override 5: faster start. NativePHP runs `artisan optimize` before every launch. The config cache has to be rebuilt
// (it holds this launch's port and secret), but compiled views stay in userData, and rebuilding them is most of the wait.
const phpTarget = join(apiDir, 'php.ts');
const phpCompiled = join(root, 'electron-plugin', 'dist', 'server', 'php.js');
let phpTs = readFileSync(phpTarget, 'utf8');
let phpChanged = false;

if (!marked(phpTs, 'faster start')) {
    const fromOptimize = "const result = callPhpSync(['artisan', 'optimize'], phpOptions, phpIniSettings);";
    const fromStored = "store.set('optimized_version', app.getVersion());";
    const fromExit = 'console.log(`PHP server exited with code ${code}`);';
    anchorsOrExit(phpTs, 'server/php.ts', [fromOptimize, fromStored, fromExit]);

    phpTs = phpTs
        .replace(
            fromOptimize,
            `// native-desktop-kit: faster start - rebuild the views only when the installed build changed (its .env, or the
        // bundle of a secure build, is written anew by every build, also when the version number stays the same).
        const buildFile = join(appPath, runningSecureBuild() ? 'build/__nativephp_app_bundle' : '.env');
        const build = \`\${app.getVersion()}:\${existsSync(buildFile) ? statSync(buildFile).mtimeMs : 0}\`;
        const except = store.get('views_cached_build') === build ? ['--except=views'] : [];
        const result = callPhpSync(['artisan', 'optimize', ...except], phpOptions, phpIniSettings);`,
        )
        .replace(fromStored, `${fromStored}\n            store.set('views_cached_build', build);`)
        // A server that dies before it has started would otherwise leave the launch waiting for ever.
        .replace(fromExit, `${fromExit}\n            reject(new Error(\`The PHP server stopped with code \${code}.\`));`);
    writeFileSync(phpTarget, phpTs);
    phpChanged = true;
    console.log(`${tag} Patched electron-plugin server/php.ts (faster start).`);
}

// ---- Override 6: startup check. Startup errors are only logged, so a launch that fails leaves a process without a window
// that holds the single-instance lock: from then on opening the app seems to do nothing.
index = readFileSync(indexTarget, 'utf8');
if (!marked(index, 'startup check')) {
    const fromImport = "import state from './server/state.js';";
    const fromStart = 'this.bootstrapApp(app);';
    const fromBooted = "await notifyLaravel('booted');";
    const fromSecond = "app.on('second-instance', () => this.showRunningInstance());";
    const fromListeners = '    private addEventListeners(app: Electron.CrossProcessExports.App) {';
    anchorsOrExit(index, 'index.ts (startup check)', [fromImport, fromStart, fromBooted, fromSecond, fromListeners]);

    index = index
        .replace(fromImport, `${fromImport}\nimport { dialog } from 'electron';\nimport { join as joinPath } from 'path';`)
        .replace(
            fromStart,
            `// native-desktop-kit: startup check - whatever happens, do not stay running without a window.
        this.bootstrapApp(app)
            .then(() => this.checkStarted())
            .catch((error) => {
                console.error(error);
                this.checkStarted(String(error?.message ?? error));
            });`,
        )
        .replace(
            fromBooted,
            `const watchdog = setTimeout(() => this.checkStarted('It took too long to open its window.'), 120_000);
        ${fromBooted}
        clearTimeout(watchdog);`,
        )
        // Opened again while still closing: start afresh once this process has gone.
        .replace(fromSecond, "app.on('second-instance', () => (this.quitting ? app.relaunch() : this.showRunningInstance()));")
        .replace(
            fromListeners,
            `    /** native-desktop-kit: startup check - say what happened and quit when startup left no window (or menu bar). */
    private checkStarted(reason = 'No window was opened.') {
        if (this.quitting || Object.keys(state.windows).length > 0 || state.activeMenuBar) {
            return;
        }
        dialog.showErrorBox(
            \`\${app.getName()} could not start\`,
            \`\${reason}\\n\\nPlease open it again. If this keeps happening, send this file to support:\\n\${joinPath(app.getPath('userData'), 'storage', 'logs', 'laravel.log')}\`,
        );
        app.quit();
    }

${fromListeners}`,
        );
    writeFileSync(indexTarget, index);
    indexChanged = true;
    console.log(`${tag} Patched electron-plugin index.ts (startup check).`);
}

// ---- Override 7: loading screen, part 1. NativePHP runs optimize and migrate synchronously, which freezes the app: a
// loading screen cannot draw until they are done, and Windows marks its window "not responding".
phpTs = readFileSync(phpTarget, 'utf8');
if (!marked(phpTs, 'loading screen')) {
    const fromSync = 'function callPhpSync(args, options, phpIniSettings = {}) {';
    const fromOptimize = "callPhpSync(['artisan', 'optimize', ...except], phpOptions, phpIniSettings);";
    const fromMigrate = "callPhpSync(['artisan', 'migrate', '--force'], phpOptions, phpIniSettings);";
    anchorsOrExit(phpTs, 'server/php.ts (loading screen)', [fromSync, fromOptimize, fromMigrate]);

    phpTs = phpTs
        .replace(fromOptimize, () => "await runPhp(['artisan', 'optimize', ...except], phpOptions, phpIniSettings);")
        .replace(fromMigrate, () => "await runPhp(['artisan', 'migrate', '--force'], phpOptions, phpIniSettings);")
        .replace(
            fromSync,
            () => [
                '/** native-desktop-kit: loading screen - run PHP to the end without freezing the app. */',
                'function runPhp(args, options, phpIniSettings = {}): Promise<{ status: number | null; stderr: string }> {',
                '    return new Promise((resolve) => {',
                '        const child = callPhp(args, options, phpIniSettings);',
                "        let stderr = '';",
                '        child.stdout.resume(); // unread output would fill the pipe and stall PHP',
                "        child.stderr.on('data', (data) => (stderr += data));",
                "        child.on('error', (error) => resolve({ status: null, stderr: error.message }));",
                "        child.on('close', (status) => resolve({ status, stderr }));",
                '    });',
                '}',
                '',
                fromSync,
            ].join('\n'),
        );
    writeFileSync(phpTarget, phpTs);
    phpChanged = true;
    console.log(`${tag} Patched electron-plugin server/php.ts (start without freezing).`);
}

// ---- Override 8: loading screen, part 2 (NativePHP's own splash window in src/main, built by native:build).
const mainTarget = join(root, 'src', 'main', 'index.js');
const splashTarget = join(root, 'src', 'main', 'splash.js');
if (existsSync(mainTarget) && existsSync(splashTarget)) {
    let main = readFileSync(mainTarget, 'utf8').replace(/\r\n/g, '\n');
    if (!marked(main, 'loading screen')) {
        const fromNavigate = [
            "        window.webContents.on('did-navigate', (evt, url) => {",
            "            if (url.startsWith('http://127.0.0.1') || url.startsWith('http://localhost')) {",
            '                if (splashWindow) {',
            '                    splashWindow.close();',
            '                    splashWindow = null;',
            '                }',
            '            }',
            '        });',
        ].join('\n');
        anchorsOrExit(main, 'src/main/index.js', [fromNavigate]);
        main = main.replace(fromNavigate, () =>
            [
                '        // native-desktop-kit: loading screen - stay until a window is really on screen, not only navigating.',
                "        window.once('show', () => {",
                '            if (splashWindow && !splashWindow.isDestroyed()) {',
                '                splashWindow.close();',
                '            }',
                '            splashWindow = null;',
                '        });',
            ].join('\n'),
        );
        writeFileSync(mainTarget, main);
        console.log(`${tag} Patched src/main/index.js (loading screen stays until the window shows).`);
    }

    let splash = readFileSync(splashTarget, 'utf8').replace(/\r\n/g, '\n');
    if (!marked(splash, 'loading screen')) {
        const fromEnabled = "const enabled = getEnvConfig(baseDir, 'NATIVEPHP_SPLASH_ENABLED', 'false') === 'true';";
        const fromTop = '        alwaysOnTop: true,\n';
        anchorsOrExit(splash, 'src/main/splash.js', [fromEnabled, fromTop]);
        splash = splash
            .replace(fromEnabled, () =>
                [
                    '// native-desktop-kit: loading screen - on as soon as the app has public/splash.html (NATIVEPHP_SPLASH_ENABLED=false turns it off).',
                    "    const present = fs.existsSync(path.join(baseDir, 'public/splash.html'));",
                    "    const enabled = getEnvConfig(baseDir, 'NATIVEPHP_SPLASH_ENABLED', present ? 'true' : 'false') === 'true';",
                ].join('\n'),
            )
            // Not above everything else: it would hide error and welcome messages.
            .replace(fromTop, () => '');
        writeFileSync(splashTarget, splash);
        console.log(`${tag} Patched src/main/splash.js (on when public/splash.html exists).`);
    }
}

// ---- compile
const built = existsSync(compiled) ? readFileSync(compiled, 'utf8') : '';
const builtPhp = existsSync(phpCompiled) ? readFileSync(phpCompiled, 'utf8') : '';
const builtIndex = existsSync(indexCompiled) ? readFileSync(indexCompiled, 'utf8') : '';
const builtDesktop = existsSync(desktopCompiled) ? readFileSync(desktopCompiled, 'utf8') : '';
if (changed || indexChanged || desktopChanged || phpChanged || !builtPhp.includes('views_cached_build') || !builtPhp.includes('runPhp') || !builtIndex.includes('checkStarted') || !built.includes("router.post('/icon'") || !builtIndex.includes('nativeImage') || !builtIndex.includes('showRunningInstance') || !builtDesktop.includes('/behaviour')) {
    if (!existsSync(join(root, 'node_modules'))) {
        console.log(`${tag} Electron dependencies are not installed yet; run \`php artisan native:install\`, then this script again.`);
        process.exit(0);
    }
    console.log(`${tag} Compiling the Electron plugin...`);
    try {
        execSync('npm run plugin:build', { cwd: root, stdio: 'inherit' });
    } catch {
        // tsc reports missing typings for optional packages but still emits; judge by the output instead of the exit code.
    }
    if (
        !existsSync(compiled) || !readFileSync(compiled, 'utf8').includes("router.post('/icon'") ||
        !existsSync(indexCompiled) || !readFileSync(indexCompiled, 'utf8').includes('nativeImage') || !readFileSync(indexCompiled, 'utf8').includes('showRunningInstance') ||
        !existsSync(desktopCompiled) || !readFileSync(desktopCompiled, 'utf8').includes('/behaviour') ||
        !existsSync(phpCompiled) || !readFileSync(phpCompiled, 'utf8').includes('views_cached_build') || !readFileSync(indexCompiled, 'utf8').includes('checkStarted') || !readFileSync(phpCompiled, 'utf8').includes('runPhp')
    ) {
        console.error(`${tag} The Electron plugin did not compile with the overrides.`);
        process.exit(1);
    }
}

console.log(`${tag} Electron overrides are in place.`);
