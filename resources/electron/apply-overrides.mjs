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

// ---- compile
const built = existsSync(compiled) ? readFileSync(compiled, 'utf8') : '';
const builtIndex = existsSync(indexCompiled) ? readFileSync(indexCompiled, 'utf8') : '';
const builtDesktop = existsSync(desktopCompiled) ? readFileSync(desktopCompiled, 'utf8') : '';
if (changed || indexChanged || desktopChanged || !built.includes("router.post('/icon'") || !builtIndex.includes('nativeImage') || !builtIndex.includes('showRunningInstance') || !builtDesktop.includes('/behaviour')) {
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
        !existsSync(desktopCompiled) || !readFileSync(desktopCompiled, 'utf8').includes('/behaviour')
    ) {
        console.error(`${tag} The Electron plugin did not compile with the overrides.`);
        process.exit(1);
    }
}

console.log(`${tag} Electron overrides are in place.`);
