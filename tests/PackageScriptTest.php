<?php

namespace Limon\NativeDesktopKit\Tests;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * bin/native-desktop-package is run from a project folder. These tests run it inside a throwaway git project, to prove it
 * works for any app and only ever ships what a web server needs.
 */
class PackageScriptTest extends TestCase
{
    private string $project;

    private string $bin;

    protected function setUp(): void
    {
        parent::setUp();

        if ((new ExecutableFinder)->find('git') === null) {
            $this->markTestSkipped('git is not available.');
        }

        $this->bin = dirname(__DIR__).'/bin/native-desktop-package';
        $this->project = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ndk-pkg-'.bin2hex(random_bytes(4));
        mkdir($this->project);

        $this->write('artisan', "<?php // artisan\n");
        $this->write('app/Foo.php', "<?php // v1\n");
        $this->write('app/Providers/NativeAppServiceProvider.php', "<?php // desktop only\n");
        $this->write('config/app.php', "<?php return [];\n");
        $this->write('config/nativephp.php', "<?php return [];\n");
        $this->write('tests/FooTest.php', "<?php // test\n");
        $this->write('nativephp/electron/package.json', "{}\n");
        $this->write('.env', "APP_KEY=secret\n");
        $this->write('.env.production.example', "APP_ENV=production\n");
        $this->write('resources/views/a.blade.php', "a\n");
        $this->write('composer.json', json_encode([
            'name' => 'acme/app',
            'scripts' => [
                'post-update-cmd' => ['@php artisan vendor:publish', '@php artisan native:install --force', '@php artisan desktop:patch'],
                'native:dev' => ['npx concurrently ...'],
                'test' => ['@php artisan test'],
            ],
        ], JSON_PRETTY_PRINT));
        $this->write('composer.lock', json_encode(['packages' => [['name' => 'a/b', 'version' => '1.0.0']], 'packages-dev' => []]));

        $this->git('init', '-q');
        $this->git('config', 'user.email', 'test@example.test');
        $this->git('config', 'user.name', 'Test');
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', 'initial');
    }

    protected function tearDown(): void
    {
        if (isset($this->project) && is_dir($this->project)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->project, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                @chmod($f->getPathname(), 0777); // git objects are read-only on Windows
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->project);
        }
        parent::tearDown();
    }

    private function write(string $path, string $content): void
    {
        @mkdir(dirname("{$this->project}/{$path}"), 0777, true);
        file_put_contents("{$this->project}/{$path}", $content);
    }

    private function git(string ...$args): void
    {
        (new Process(['git', ...$args], $this->project))->mustRun();
    }

    /** @return array{0:int,1:string} */
    private function runScript(string ...$args): array
    {
        $p = new Process([PHP_BINARY, $this->bin, ...$args], $this->project, null, null, 300);
        $p->run();

        return [(int) $p->getExitCode(), $p->getOutput().$p->getErrorOutput()];
    }

    /** @return list<string> */
    private function zipEntries(string $output): array
    {
        preg_match('/Created (\S+\.zip)/', $output, $m);
        $this->assertNotEmpty($m, 'a zip was created: '.$output);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open("{$this->project}/{$m[1]}") === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $this->composer = $zip->getFromName('composer.json') ?: null;
        $zip->close();

        return $names;
    }

    private ?string $composer = null;

    public function test_help_and_bad_arguments(): void
    {
        [$code, $out] = $this->runScript('--help');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('FULL', $out);
        $this->assertStringContainsString('update', $out);

        [$code, $out] = $this->runScript('sideways');
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Unknown mode', $out);
    }

    public function test_an_update_ships_only_server_files_and_a_server_safe_composer_json(): void
    {
        $this->write('app/Foo.php', "<?php // v2\n");
        $this->write('app/New.php', "<?php // new, untracked\n");
        $this->write('tests/FooTest.php', "<?php // changed test\n");
        $this->write('app/Providers/NativeAppServiceProvider.php', "<?php // changed desktop only\n");
        $this->write('config/nativephp.php', "<?php return ['x'];\n");
        $this->write('nativephp/electron/package.json', "{\"changed\":true}\n");
        $this->write('.env', "APP_KEY=changed\n");
        $this->write('composer.json', (string) file_get_contents("{$this->project}/composer.json")."\n");

        [$code, $out] = $this->runScript('update');
        $this->assertSame(0, $code, $out);
        $names = $this->zipEntries($out);

        $this->assertEqualsCanonicalizing(['app/Foo.php', 'app/New.php', 'composer.json'], $names);
        $scripts = json_decode((string) $this->composer, true)['scripts'];
        $this->assertArrayNotHasKey('native:dev', $scripts);
        $this->assertSame(['@php artisan vendor:publish'], $scripts['post-update-cmd']);
        $this->assertArrayHasKey('test', $scripts);
    }

    public function test_deleted_files_are_listed_because_a_zip_cannot_delete(): void
    {
        $this->write('app/Foo.php', "<?php // v2\n");
        unlink("{$this->project}/app/Foo.php");
        $this->write('app/Other.php', "<?php // other\n");

        [, $out] = $this->runScript('update');
        $names = $this->zipEntries($out);

        $this->assertContains('_deleted_files.txt', $names);
        $this->assertContains('app/Other.php', $names);
        $this->assertStringContainsString('app/Foo.php', $out);
    }

    public function test_the_last_n_commits_are_packaged_with_the_same_arguments_as_zip_updates(): void
    {
        $this->write('app/Foo.php', "<?php // v2\n");
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', 'second');
        $this->write('app/Uncommitted.php', "<?php\n");

        [, $only] = $this->runScript('update', '1');
        $this->assertEqualsCanonicalizing(['app/Foo.php'], $this->zipEntries($only));

        [, $plus] = $this->runScript('1+');   // shortcut form
        $this->assertEqualsCanonicalizing(['app/Foo.php', 'app/Uncommitted.php'], $this->zipEntries($plus));
    }

    public function test_extra_exclusions_come_from_desktop_package_json(): void
    {
        $this->write('desktop-package.json', json_encode(['exclude' => ['app/Private/', '.secret-notes.md']]));
        $this->write('app/Private/Key.php', "<?php\n");
        $this->write('.secret-notes.md', "notes\n");
        $this->write('app/Public.php', "<?php\n");

        [, $out] = $this->runScript('update');
        $names = $this->zipEntries($out);

        $this->assertContains('app/Public.php', $names);
        $this->assertNotContains('app/Private/Key.php', $names);
        $this->assertNotContains('.secret-notes.md', $names);
    }

    public function test_a_full_package_without_vendor_has_the_source_and_nothing_that_must_not_ship(): void
    {
        $this->write('public/build/manifest.json', '{}');
        $this->write('public/index.php', "<?php\n");

        [$code, $out] = $this->runScript('full', '--no-vendor');
        $this->assertSame(0, $code, $out);
        $names = $this->zipEntries($out);

        foreach (['artisan', 'app/Foo.php', 'config/app.php', 'resources/views/a.blade.php', 'public/index.php', 'public/build/manifest.json', '.env.production.example', 'storage/logs/.gitignore', 'bootstrap/cache/.gitignore'] as $wanted) {
            $this->assertContains($wanted, $names, $wanted);
        }
        foreach ($names as $n) {
            $this->assertDoesNotMatchRegularExpression('#^(\.env$|tests/|nativephp/|config/nativephp\.php|app/Providers/NativeAppServiceProvider\.php)#', $n, "must not ship: {$n}");
        }

        $this->assertStringContainsString('composer install --no-dev', $out);
    }

    public function test_a_full_package_needs_built_assets(): void
    {
        [$code, $out] = $this->runScript('full', '--no-vendor');

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('public/build is missing', $out);
    }
}
