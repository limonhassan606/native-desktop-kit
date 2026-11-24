<?php

namespace Limon\NativeDesktopKit\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Applies the kit's patches to the project's published Electron project (idempotent; safe to run any time). */
class PatchCommand extends Command
{
    protected $signature = 'desktop:patch';

    protected $description = 'Apply the native-desktop-kit patches (live window icon, page-opened windows, close to tray) to nativephp/electron';

    public function handle(): int
    {
        if (! is_dir(base_path('nativephp/electron'))) {
            $this->warn('nativephp/electron is not published yet. Run: php artisan native:install --publish   then run this command again.');

            return self::SUCCESS;
        }

        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            $this->error('Node.js was not found on PATH; it is needed to apply the Electron patches.');

            return self::FAILURE;
        }

        $script = dirname(__DIR__, 2).'/resources/electron/apply-overrides.mjs';
        $process = new Process([$node, $script, '--project='.base_path()], base_path(), null, null, 600);
        $process->run(fn ($type, $buffer) => $this->output->write($buffer));

        return $process->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
