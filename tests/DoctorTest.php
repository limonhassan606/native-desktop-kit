<?php

namespace Limon\NativeDesktopKit\Tests;

use Limon\NativeDesktopKit\Console\DoctorCommand;

class DoctorTest extends TestCase
{
    public function test_it_reads_module_names_from_php_dash_m(): void
    {
        $out = "[PHP Modules]\nCore\ncurl\nXMLwriter\n\n[Zend Modules]\nZend OPcache\n";

        $this->assertSame(['core', 'curl', 'xmlwriter', 'zend opcache'], DoctorCommand::parseModules($out));
    }

    public function test_it_collects_the_extensions_the_app_and_its_production_packages_require(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ndk-doctor-'.bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents("$dir/composer.json", json_encode(['require' => ['php' => '^8.3', 'ext-pdo_mysql' => '*']]));
        file_put_contents("$dir/composer.lock", json_encode([
            'packages' => [
                ['name' => 'openspout/openspout', 'require' => ['ext-xmlwriter' => '*', 'ext-zip' => '*', 'php' => '^8.3']],
                ['name' => 'a/b', 'require' => ['ext-zip' => '*']],
            ],
            'packages-dev' => [['name' => 'phpunit/phpunit', 'require' => ['ext-dom' => '*']]], // dev packages are not shipped
        ]));

        $required = DoctorCommand::requiredExtensions("$dir/composer.lock", "$dir/composer.json");

        $this->assertEqualsCanonicalizing(['pdo_mysql', 'xmlwriter', 'zip'], array_keys($required));
        $this->assertArrayNotHasKey('dom', $required, 'dev-only requirement ignored');
        $this->assertSame(['openspout/openspout', 'a/b'], $required['zip']);
        $this->assertSame(['your app'], $required['pdo_mysql']);

        @unlink("$dir/composer.json");
        @unlink("$dir/composer.lock");
        @rmdir($dir);
    }

    public function test_it_explains_when_the_bundled_php_is_not_there_yet(): void
    {
        $this->artisan('desktop:doctor', ['--php' => '/definitely/not/php'])
            ->expectsOutputToContain('bundled PHP was not found')
            ->assertExitCode(1);
    }

    public function test_it_checks_a_given_php_binary(): void
    {
        $this->artisan('desktop:doctor', ['--php' => PHP_BINARY])
            ->expectsOutputToContain('Bundled PHP:');
    }
}
