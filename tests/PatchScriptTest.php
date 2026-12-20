<?php

namespace Limon\NativeDesktopKit\Tests;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Electron patches are text edits of NativePHP's own source, so they are tested against the real, pristine files that
 * ship in the installed nativephp/desktop. If a NativePHP release moves the code they anchor to, this fails before an app does.
 */
class PatchScriptTest extends TestCase
{
    private const FILES = ['index.ts', 'server/api.ts', 'server/api/window.ts', 'server/php.ts'];

    private string $project;

    private string $script;

    protected function setUp(): void
    {
        parent::setUp();

        $node = (new ExecutableFinder)->find('node');
        $vendor = dirname(__DIR__).'/vendor/nativephp/desktop/resources/electron/electron-plugin/src';
        if ($node === null || ! is_file("$vendor/index.ts")) {
            $this->markTestSkipped('Node.js or the NativePHP Electron sources are not available.');
        }

        $this->script = dirname(__DIR__).'/resources/electron/apply-overrides.mjs';
        $this->project = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ndk-patch-'.bin2hex(random_bytes(4));
        foreach (self::FILES as $file) {
            $dest = "{$this->project}/nativephp/electron/electron-plugin/src/{$file}";
            @mkdir(dirname($dest), 0777, true);
            copy("$vendor/$file", $dest);
        }
        @mkdir("{$this->project}/nativephp/electron/src/main", 0777, true);
        foreach (['index.js', 'splash.js'] as $file) {
            copy(dirname($vendor, 2)."/src/main/$file", "{$this->project}/nativephp/electron/src/main/$file");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->project) && is_dir($this->project)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->project, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->project);
        }
        parent::tearDown();
    }

    private function applyPatches(): Process
    {
        $p = new Process([(new ExecutableFinder)->find('node'), $this->script, '--project='.$this->project], null, null, null, 120);
        $p->run();

        return $p;
    }

    private function read(string $file): string
    {
        return (string) file_get_contents("{$this->project}/nativephp/electron/electron-plugin/src/{$file}");
    }

    private function snapshot(): string
    {
        return md5(implode('|', array_map(fn ($f) => $this->read($f), self::FILES)));
    }

    public function test_it_adds_the_icon_route_the_page_window_hook_and_close_to_tray(): void
    {
        $p = $this->applyPatches();

        $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());

        $window = $this->read('server/api/window.ts');
        $this->assertStringContainsString("router.post('/icon'", $window);
        $this->assertStringContainsString('native-desktop-kit: every platform', $window);          // new windows get the icon
        $this->assertStringContainsString('native-desktop-kit: keep running in the tray', $window);
        $this->assertStringContainsString("import { desktop } from './desktop.js';", $window);

        $this->assertStringContainsString('native-desktop-kit: windows the page opens', $this->read('index.ts'));
        $this->assertStringContainsString('desktopRoutes', $this->read('server/api.ts'));
        $this->assertFileEquals(dirname(__DIR__).'/resources/electron/desktop.ts', "{$this->project}/nativephp/electron/electron-plugin/src/server/api/desktop.ts");
    }

    public function test_it_rebuilds_the_views_only_for_a_new_build(): void
    {
        $this->assertSame(0, $this->applyPatches()->getExitCode());

        $php = $this->read('server/php.ts');
        $this->assertStringContainsString("['--except=views']", $php);
        $this->assertStringContainsString("store.set('views_cached_build', build)", $php);
        $this->assertStringContainsString('reject(new Error(`The PHP server stopped', $php); // no endless wait
    }

    public function test_it_quits_with_a_message_when_startup_leaves_no_window(): void
    {
        $this->assertSame(0, $this->applyPatches()->getExitCode());

        $index = $this->read('index.ts');
        $this->assertStringContainsString('native-desktop-kit: startup check', $index);
        $this->assertStringContainsString('.then(() => this.checkStarted())', $index);
        $this->assertStringContainsString('dialog.showErrorBox', $index);
        $this->assertStringContainsString('this.quitting ? app.relaunch() : this.showRunningInstance()', $index);
    }

    public function test_the_loading_screen_can_draw_and_stays_until_a_window_shows(): void
    {
        $this->assertSame(0, $this->applyPatches()->getExitCode());

        $php = $this->read('server/php.ts');
        $this->assertStringContainsString("await runPhp(['artisan', 'optimize'", $php);
        $this->assertStringContainsString("await runPhp(['artisan', 'migrate'", $php);

        $main = (string) file_get_contents("{$this->project}/nativephp/electron/src/main/index.js");
        $this->assertStringContainsString("window.once('show'", $main);
        $this->assertStringNotContainsString('did-navigate', $main);

        $splash = (string) file_get_contents("{$this->project}/nativephp/electron/src/main/splash.js");
        $this->assertStringContainsString("path.join(baseDir, 'public/splash.html')", $splash);
        $this->assertStringNotContainsString('alwaysOnTop: true', $splash);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->applyPatches();
        $before = $this->snapshot();

        $second = $this->applyPatches();

        $this->assertSame(0, $second->getExitCode());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, substr_count($this->read('server/api/window.ts'), "router.post('/icon'"), 'not patched twice');
    }

    public function test_a_project_patched_with_the_earlier_gms_markers_is_not_patched_again(): void
    {
        $this->applyPatches();
        foreach (['index.ts', 'server/api/window.ts'] as $file) {
            file_put_contents("{$this->project}/nativephp/electron/electron-plugin/src/{$file}", str_replace('native-desktop-kit:', 'GMS:', $this->read($file)));
        }
        $before = $this->snapshot();

        $again = $this->applyPatches();

        $this->assertSame(0, $again->getExitCode(), $again->getErrorOutput());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_it_stops_loudly_when_nativephp_has_moved_the_code_it_anchors_to(): void
    {
        file_put_contents("{$this->project}/nativephp/electron/electron-plugin/src/server/api/window.ts", "// a future NativePHP rewrote this file\n");

        $p = $this->applyPatches();

        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString('Cannot patch window.ts', $p->getErrorOutput());
    }

    public function test_it_does_nothing_when_the_electron_project_is_not_published(): void
    {
        $empty = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ndk-empty-'.bin2hex(random_bytes(3));
        mkdir($empty);
        $p = new Process([(new ExecutableFinder)->find('node'), $this->script, '--project='.$empty]);
        $p->run();
        @rmdir($empty);

        $this->assertSame(0, $p->getExitCode());
        $this->assertStringContainsString('not published', $p->getOutput());
    }
}
