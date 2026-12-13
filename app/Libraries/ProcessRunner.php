<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Runs an external program without a shell: the command is an argument array,
 * so request data can never be interpreted by cmd.exe or sh.
 *
 * Output goes to temporary files rather than pipes. That avoids full-pipe
 * deadlocks and works on Windows, where non-blocking pipe reads are unsupported.
 */
class ProcessRunner
{
    /**
     * @param list<string>          $command Executable followed by its arguments.
     * @param array<string, string> $env     Extra environment variables (merged over the current environment).
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function run(array $command, string $cwd, array $env = [], int $timeout = 60): array
    {
        if (! function_exists('proc_open')) {
            throw new RuntimeException('proc_open is disabled on this server.');
        }

        $out = tmpfile();
        $err = tmpfile();
        $env = array_merge(getenv(), $env);

        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => $out, 2 => $err], $pipes, $cwd, $env, ['bypass_shell' => true]);

        if (! is_resource($process)) {
            throw new RuntimeException(basename($command[0]) . ' could not be started.');
        }

        fclose($pipes[0]);

        $deadline = microtime(true) + $timeout;
        $code     = -1;

        while (true) {
            $status = proc_get_status($process);

            if (! $status['running']) {
                // Read the exit code here: proc_close() returns -1 once the status has been consumed.
                $code = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
                break;
            }

            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);

                throw new RuntimeException(basename($command[0]) . ' ' . ($command[1] ?? '') . " timed out after {$timeout} seconds.");
            }

            usleep(50_000);
        }

        proc_close($process);

        $read = static function ($handle): string {
            rewind($handle);
            $data = stream_get_contents($handle);
            fclose($handle);

            return rtrim((string) $data); // keep leading spaces: `git status --porcelain` columns depend on them
        };

        $stdout = $read($out);
        $stderr = $read($err);

        // Unknown exit code: treat any error output as a failure.
        if ($code === -1) {
            $code = $stderr === '' ? 0 : 1;
        }

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
