<?php

use App\Libraries\DbBackupService;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal Works in a temporary folder, never in writable/backups. */
final class DbBackupServiceTest extends CIUnitTestCase
{
    private string $root;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'puntino-test-' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
        $this->dir  = $this->root . 'backups' . DIRECTORY_SEPARATOR;
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...glob($this->dir . '*'), ...array_filter(glob($this->root . '*'), 'is_file')]);
        rmdir($this->dir);
        rmdir($this->root);
        parent::tearDown();
    }

    public function testListsNewestFirstAndDeletesOnlyBackups(): void
    {
        $old = 'db-backup-2026-12-01_101010.sql';
        $new = 'db-backup-2026-12-02_101010.sql';
        foreach ([$old, $new, 'notes.sql', 'index.html', '../' . $old] as $f) {
            file_put_contents($this->dir . $f, '12345');
        }
        $service = new DbBackupService($this->dir);

        $this->assertSame([[$new, 5], [$old, 5]], array_map(static fn ($b) => [$b['file'], $b['size']], $service->list()));

        foreach (['../' . $old, '..\\' . $old, 'notes.sql', 'index.html', '', 'db-backup-2026-12-09_101010.sql'] as $bad) {
            $this->assertFalse($service->delete($bad), $bad);
        }
        $this->assertFileExists($this->root . $old);
        $this->assertFileExists($this->dir . 'notes.sql');

        $this->assertTrue($service->delete($old));
        $this->assertFalse($service->delete($old)); // already gone
        $this->assertSame([$new], array_column($service->list(), 'file'));
    }
}
