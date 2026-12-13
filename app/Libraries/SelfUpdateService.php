<?php

namespace App\Libraries;

use RuntimeException;
use Throwable;

/**
 * Pull-based self-update. The only component that runs Git.
 *
 * apply(): lock → re-check remote → refuse on Git error / detached HEAD / wrong
 * branch / local edits → database backup → snapshot .env → git pull --ff-only
 * → restore .env → run pending migrations. Never resets, rebases or cleans.
 *
 * Results are values, not exceptions: expected refusals return success=false.
 */
class SelfUpdateService
{
    /** Production-only tracked files that are snapshotted and never block an update. */
    private const PRESERVED_FILES = ['.env'];

    private const TIMEOUT = 60;

    private string $root;
    private string $git;
    private string $remote;

    /** @var callable(list<string>): array{code:int,stdout:string,stderr:string} */
    private $runner;

    public function __construct(
        private ?GitCredentialService $credentials = null,
        private ?UpdateSettingsService $settings = null,
        ?callable $runner = null,
    ) {
        $config            = config('Puntino');
        $this->root        = rtrim(str_replace('\\', '/', ROOTPATH), '/');
        $this->git         = $config->gitBinary;
        $this->remote      = $config->updateRemote;
        $this->credentials ??= service('gitCredentials');
        $this->settings    ??= service('updateSettings');
        $this->runner      = $runner ?? fn (array $command) => ProcessRunner::run($command, $this->root, $this->environment(), self::TIMEOUT);
    }

    public function status(bool $fetch = true): array
    {
        $expected = $this->settings->branch();
        $status   = [
            'available'      => false,
            'branch'         => '',
            'expectedBranch' => $expected,
            'branchMatches'  => false,
            'detached'       => false,
            'commit'         => '',
            'remoteCommit'   => '',
            'remoteUrl'      => '',
            'behind'         => 0,
            'dirty'          => false,
            'latestSubject'  => '',
            'error'          => null,
        ];

        try {
            $status['commit']        = $this->git('rev-parse', '--short', 'HEAD');
            $status['branch']        = $this->currentBranch();
            $status['detached']      = $status['branch'] === '';
            $status['branchMatches'] = ! $status['detached'] && $status['branch'] === $expected;
            $status['dirty']         = $this->isDirty();
            $status['remoteUrl']     = $this->redact($this->gitOrEmpty('remote', 'get-url', $this->remote));
        } catch (RuntimeException $e) {
            $status['error'] = 'The local Git repository could not be read: ' . $e->getMessage();

            return $status;
        }

        if (! $fetch) {
            return $status;
        }

        try {
            $ref = $this->remote . '/' . $expected;
            $this->git('fetch', '--quiet', $this->remote, $expected);
            $status['remoteCommit']  = $this->git('rev-parse', '--short', $ref);
            $status['behind']        = (int) $this->git('rev-list', '--count', 'HEAD..' . $ref);
            $status['latestSubject'] = $this->git('log', '-1', '--format=%s', $ref);
            $status['available']     = $status['behind'] > 0;
        } catch (RuntimeException $e) {
            $status['error'] = 'The remote could not be reached: ' . $e->getMessage() . $this->remedy($e->getMessage());
        }

        return $status;
    }

    /** @return list<string> branch names published by the remote */
    public function remoteBranches(): array
    {
        try {
            $out = $this->git('ls-remote', '--heads', $this->remote);
        } catch (RuntimeException $e) {
            throw new RuntimeException($e->getMessage() . $this->remedy($e->getMessage()));
        }

        $branches = [];

        foreach (preg_split('/\R/', $out) as $line) {
            if (preg_match('#^[0-9a-f]+\s+refs/heads/(.+)$#', trim($line), $m)) {
                $branches[] = $m[1];
            }
        }

        sort($branches, SORT_NATURAL | SORT_FLAG_CASE);

        return $branches;
    }

    public function apply(): array
    {
        $lockPath = WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'self-update.lock';
        $lock     = @fopen($lockPath, 'c');

        if (! $lock) {
            return ['success' => false, 'message' => 'The update lock file could not be created. Check that writable/cache is writable.'];
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return ['success' => false, 'message' => 'Another update is already running. Wait for it to finish.'];
        }

        try {
            return $this->doApply();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function doApply(): array
    {
        $status = $this->status(true); // re-check while locked; never trust the page

        if ($status['error'] !== null) {
            return ['success' => false, 'message' => 'Update refused: ' . $status['error']];
        }

        if ($status['detached']) {
            return ['success' => false, 'message' => "Update refused: this install is not on a branch (detached HEAD). Check out {$status['expectedBranch']} first."];
        }

        if (! $status['branchMatches']) {
            return ['success' => false, 'message' => "Update refused: this install is on branch {$status['branch']}, not {$status['expectedBranch']}."];
        }

        if ($status['dirty']) {
            return ['success' => false, 'message' => 'Update refused: tracked files have local changes on the server. Commit or discard them first, then try again.'];
        }

        if (! $status['available']) {
            return ['success' => true, 'message' => 'Already up to date.', 'from' => $status['commit'], 'to' => $status['commit']];
        }

        $from = $status['commit'];

        try {
            $backup = (new DbBackupService())->backup();
        } catch (Throwable $e) {
            return ['success' => false, 'message' => 'Could not create a database backup, so nothing was changed: ' . $e->getMessage()];
        }

        $snapshot = $this->snapshotPreserved();

        try {
            $this->git('pull', '--ff-only', $this->remote, $status['expectedBranch']);
        } catch (RuntimeException $e) {
            $this->restorePreserved($snapshot);

            return [
                'success' => false,
                'message' => 'The pull failed and the code was not changed: ' . $e->getMessage() . " Backup: {$backup['file']}.",
                'from'    => $from,
                'backup'  => $backup['file'],
            ];
        }

        $this->restorePreserved($snapshot);

        $to         = $this->gitOrEmpty('rev-parse', '--short', 'HEAD') ?: '?';
        $migrations = (new MigrationRunner())->migrate();
        $result     = ['from' => $from, 'to' => $to, 'backup' => $backup['file'], 'migrations' => $migrations];

        if (! $migrations['success']) {
            return $result + [
                'success' => false,
                'message' => "Code updated to {$to}, but migrations failed: {$migrations['message']} Backup: {$backup['file']}.",
            ];
        }

        return $result + [
            'success' => true,
            'message' => "Updated from {$from} to {$to} ({$status['behind']} commit(s)). {$migrations['message']} Backup: {$backup['file']}.",
        ];
    }

    /** Full argument list for a Git command, without any shell. */
    public function commandFor(array $args): array
    {
        $prefix = ['-c', 'safe.directory=' . $this->root]; // the web server user may not own the checkout

        if ($this->credentials->exists()) {
            // The empty helper clears inherited helpers so the saved credential is the one used.
            $file   = str_replace('\\', '/', $this->credentials->path());
            $prefix = [...$prefix, '-c', 'credential.helper=', '-c', 'credential.helper=store --file=' . $file];
        }

        return [$this->git, ...$prefix, ...$args];
    }

    private function git(string ...$args): string
    {
        $result = ($this->runner)($this->commandFor($args));

        if ($result['code'] !== 0) {
            $error = $result['stderr'] !== '' ? $result['stderr'] : $result['stdout'];

            throw new RuntimeException(mb_substr($error !== '' ? $error : "git {$args[0]} exited with code {$result['code']}.", 0, 500));
        }

        return $result['stdout'];
    }

    private function gitOrEmpty(string ...$args): string
    {
        try {
            return $this->git(...$args);
        } catch (RuntimeException) {
            return '';
        }
    }

    private function currentBranch(): string
    {
        $branch = $this->gitOrEmpty('branch', '--show-current');

        if ($branch === '') {
            $branch = $this->gitOrEmpty('symbolic-ref', '--short', '-q', 'HEAD');
        }

        if ($branch === '') {
            $branch = $this->gitOrEmpty('rev-parse', '--abbrev-ref', 'HEAD');
        }

        return $branch === 'HEAD' ? '' : $branch;
    }

    private function isDirty(): bool
    {
        foreach (preg_split('/\R/', $this->git('status', '--porcelain', '--untracked-files=no')) as $line) {
            if (trim($line) === '') {
                continue;
            }

            foreach (explode(' -> ', substr($line, 3)) as $path) {
                $path = trim($path, '" ');

                if (! $this->isPreserved($path)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isPreserved(string $path): bool
    {
        foreach (self::PRESERVED_FILES as $file) {
            if ($path === $file || str_ends_with($path, '/' . $file)) {
                return true;
            }
        }

        return false;
    }

    /** Copies preserved files aside and resets tracked copies so they cannot block the fast-forward. */
    private function snapshotPreserved(): array
    {
        $dir      = WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'self-update' . DIRECTORY_SEPARATOR;
        $snapshot = [];

        foreach (self::PRESERVED_FILES as $file) {
            $path = $this->root . '/' . $file;

            if (! is_file($path)) {
                continue;
            }

            $contents = (string) file_get_contents($path);

            if ((is_dir($dir) || @mkdir($dir, 0700, true)) && @file_put_contents($dir . $file, $contents) === false) {
                log_message('warning', 'Self-update: could not write the {file} snapshot to disk; keeping it in memory.', ['file' => $file]);
            }

            $snapshot[$file] = $contents;

            if ($this->gitOrEmpty('ls-files', '--', $file) !== '') {
                $this->gitOrEmpty('checkout', '--', $file);
            }
        }

        return $snapshot;
    }

    private function restorePreserved(array $snapshot): void
    {
        $dir = WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'self-update' . DIRECTORY_SEPARATOR;

        foreach ($snapshot as $file => $contents) {
            $path = $this->root . '/' . $file;

            if (! is_file($path) || file_get_contents($path) !== $contents) {
                if (@file_put_contents($path, $contents) === false) {
                    log_message('critical', 'Self-update: could not restore {file}. A copy is in writable/cache/self-update/.', ['file' => $file]);

                    continue;
                }
            }

            @unlink($dir . $file);
        }
    }

    private function environment(): array
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C'];

        if (getenv('GIT_SSH_COMMAND') === false) {
            $env['GIT_SSH_COMMAND'] = 'ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new';
        }

        if (getenv('HOME') === false && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $env['HOME'] = posix_getpwuid(posix_geteuid())['dir'] ?? '';
        }

        return $env;
    }

    private function redact(string $url): string
    {
        return preg_replace('#//[^/@\s]+@#', '//***@', $url);
    }

    private function remedy(string $error): string
    {
        $e = strtolower($error);

        return match (true) {
            str_contains($e, 'permission denied (publickey)')            => ' Add the server\'s public key as a read-only deploy key, and check which user runs the web server.',
            str_contains($e, 'host key verification failed')             => ' Add the Git host\'s key to the web server user\'s known_hosts.',
            str_contains($e, 'terminal prompts disabled')                => ' Save a GitHub credential below or configure an SSH deploy key, so Git can sign in without a prompt.',
            str_contains($e, 'authentication') || str_contains($e, 'username') || str_contains($e, 'password')
                                                                         => ' Check the saved GitHub credential, or add an SSH deploy key.',
            str_contains($e, "couldn't find remote ref")                 => ' Check that the followed branch exists on the remote.',
            default                                                      => '',
        };
    }
}
