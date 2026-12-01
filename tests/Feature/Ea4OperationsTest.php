<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

/**
 * EA-4 (enterprise readiness audit, database and operations): P-01, O-05, C-02, C-03, O-07.
 */
class Ea4OperationsTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/hr-ea4-'.bin2hex(random_bytes(4)).'.sqlite';
        touch($this->file);
    }

    protected function tearDown(): void
    {
        foreach (['ea4_a', 'ea4_b'] as $name) {
            DB::purge($name);
        }
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file.$suffix);
        }
        parent::tearDown();
    }

    /** A connection to a real SQLite file with production's settings (config/database.php's sqlite entry). */
    private function fileConnection(string $name, array $overrides = []): Connection
    {
        config(["database.connections.{$name}" => array_merge(config('database.connections.sqlite'), ['database' => $this->file, 'url' => null], $overrides)]);

        return DB::connection($name);
    }

    public function test_production_sqlite_runs_wal_with_a_busy_timeout(): void
    {
        $db = $this->fileConnection('ea4_a');

        $this->assertSame('wal', strtolower((string) $db->selectOne('pragma journal_mode')->journal_mode));
        $this->assertSame(5000, (int) $db->selectOne('pragma busy_timeout')->timeout);
        $this->assertSame(1, (int) $db->selectOne('pragma synchronous')->synchronous, 'NORMAL');
        $this->assertSame('IMMEDIATE', config('database.connections.sqlite.transaction_mode'));
    }

    public function test_an_immediate_transaction_holds_the_write_lock_from_its_start(): void
    {
        $a = $this->fileConnection('ea4_a');
        $a->statement('create table t (n integer)');
        $b = $this->fileConnection('ea4_b', ['busy_timeout' => 50]);

        $a->beginTransaction();
        try {
            // A second writer cannot even begin: read-then-write sequences queue up instead of failing half way through.
            $this->expectException(PDOException::class);
            $b->beginTransaction();
        } finally {
            $a->rollBack();
        }
    }

    public function test_ready_fails_when_queued_work_stops_moving(): void
    {
        config(['queue.default' => 'database']); // production's queue (the suite runs jobs inline)
        $this->getJson('/ready')->assertOk()->assertJsonPath('checks.queue.ok', true);

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subHour()->getTimestamp(), 'created_at' => now()->subHour()->getTimestamp()]);

        $this->getJson('/ready')->assertStatus(503)->assertJsonPath('checks.queue.ok', false)->assertJsonPath('checks.queue.waiting', 1);
    }

    public function test_deploys_ship_only_the_tested_commit_from_main(): void
    {
        $deploy = (string) file_get_contents(base_path('.github/workflows/deploy.yml'));

        $this->assertStringContainsString('if [ "$RUN_REF" != "refs/heads/main" ]; then', $deploy);
        $this->assertStringContainsString('git reset --hard "$DEPLOY_SHA"', $deploy);
        $this->assertStringNotContainsString('git reset --hard origin/main', $deploy);
        $this->assertStringContainsString('VACUUM INTO', $deploy);
        $this->assertStringContainsString('--timeout=60', $deploy, 'worker timeout below retry_after (90)');
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), 60);

        $ci = (string) file_get_contents(base_path('.github/workflows/ci.yml'));
        $this->assertStringContainsString('group: ci-${{ github.workflow }}-${{ github.event_name }}-${{ github.ref }}', $ci);
    }
}
