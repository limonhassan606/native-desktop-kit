// GMS: desktop behaviour that NativePHP does not expose.
//   POST /api/desktop/behaviour    { closeToTray, openLabel, quitLabel, tooltip }
//        closeToTray=true  -> closing the main window hides it; a tray icon (Open / Quit) keeps the app running.
//        closeToTray=false -> normal behaviour; the tray icon is removed.
//   POST /api/desktop/refresh-tray {}  re-reads the current app icon (after the company logo changed).
// Copied into electron-plugin/src/server/api/desktop.ts by nativephp/apply-overrides.mjs.
import { app, BrowserWindow, Menu, nativeImage, Tray } from 'electron';
import express from 'express';
import state from '../state.js';

const router = express.Router();

/** Shared with window.ts: its 'close' handler hides the main window instead of closing it while closeToTray is on. */
export const desktop = { closeToTray: false, quitting: false };

let tray: Tray | null = null;

// A real quit (menu, tray "Quit", OS shutdown/logoff, app.quit()) must never be blocked by close-to-tray.
app.on('before-quit', () => {
    desktop.quitting = true;
});
app.on('browser-window-created', (_event, win) => {
    win.on('session-end', () => {
        desktop.quitting = true;
    });
});

function showMainWindow(): void {
    const win: BrowserWindow | undefined = state.windows['main'];

    if (!win || win.isDestroyed()) {
        return;
    }
    if (win.isMinimized()) {
        win.restore();
    }
    win.show();
    win.focus();
}

function trayImage() {
    const image = state.icon ? nativeImage.createFromPath(state.icon) : nativeImage.createEmpty();

    return image.isEmpty() ? image : image.resize({ width: 16, height: 16 });
}

router.post('/behaviour', (req, res) => {
    const { closeToTray, openLabel, quitLabel, tooltip } = req.body;

    desktop.closeToTray = closeToTray === true;

    if (desktop.closeToTray) {
        if (!tray) {
            tray = new Tray(trayImage());
            tray.on('click', showMainWindow);
            tray.on('double-click', showMainWindow);
        } else {
            tray.setImage(trayImage());
        }

        tray.setToolTip(String(tooltip ?? app.getName()));
        tray.setContextMenu(
            Menu.buildFromTemplate([
                { label: String(openLabel ?? 'Open'), click: showMainWindow },
                { type: 'separator' },
                {
                    label: String(quitLabel ?? 'Quit'),
                    click: () => {
                        desktop.quitting = true;
                        app.quit();
                    },
                },
            ]),
        );
    } else if (tray) {
        tray.destroy();
        tray = null;
    }

    console.log(`[gms] close-to-tray ${desktop.closeToTray ? 'on (tray icon shown)' : 'off (tray icon removed)'}`);

    res.sendStatus(200);
});

router.post('/refresh-tray', (_req, res) => {
    tray?.setImage(trayImage());

    res.sendStatus(200);
});

export default router;
