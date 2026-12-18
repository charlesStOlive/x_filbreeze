<?php

namespace Tests\Feature\Tma;

use CharlesStOlive\FilamentTma\FilamentTmaPlugin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Le retrait des forfaits et du journal d'audit : leurs tables et leurs droits partent, le reste ne bouge pas. */
class RemovedModulesMigrationTest extends TestCase
{
    private const TABLES = ['tma_allowance_alerts', 'tma_allowance_statuses', 'tma_allowances', 'tma_audits'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.tma_migration_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('tma_migration_test');
    }

    protected function tearDown(): void
    {
        DB::purge('tma_migration_test');

        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require dirname((new \ReflectionClass(FilamentTmaPlugin::class))->getFileName(), 2)
            .'/database/migrations/drop_tma_allowances_and_audits_tables.php.stub';
    }

    public function test_the_tables_and_their_permissions_go_and_the_others_stay(): void
    {
        foreach ([...self::TABLES, 'tma_time_entries'] as $table) {
            Schema::create($table, fn (Blueprint $table) => $table->id());
        }

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        DB::table('permissions')->insert(array_map(fn (string $name): array => ['name' => $name], [
            'tma.allowance.*', 'tma.allowance.reset', 'tma.audit.viewany', 'widgets.allowanceoverview.viewany',
            'tma.ticket.viewany', 'tma.task.time-report', 'widgets.mysupportwidget.viewany',
        ]));

        $this->migration()->up();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->assertTrue(Schema::hasTable('tma_time_entries'));
        $this->assertSame(['tma.ticket.viewany', 'tma.task.time-report', 'widgets.mysupportwidget.viewany'], DB::table('permissions')->orderBy('id')->pluck('name')->all());
    }

    public function test_an_application_without_these_tables_passes_it_too(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('tma_audits'));
    }
}
