<?php

namespace Tests\Feature\Tma;

use CharlesStOlive\FilamentTma\FilamentTmaPlugin;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** La case « Facturable » de chaque saisie devient l'option « Non facturable » de sa fiche. */
class NonBillableMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.tma_migration_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('tma_migration_test');

        Schema::create('tma_tickets', fn (Blueprint $table) => $table->id());
        Schema::create('tma_tasks', fn (Blueprint $table) => $table->id());
        Schema::create('tma_time_entries', function (Blueprint $table): void {
            $table->id();
            $table->morphs('subject');
            $table->unsignedInteger('minutes')->default(60);
            $table->boolean('billable')->default(true);
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        DB::purge('tma_migration_test');

        parent::tearDown();
    }

    private function migration(): Migration
    {
        return require dirname((new \ReflectionClass(FilamentTmaPlugin::class))->getFileName(), 2)
            .'/database/migrations/add_non_billable_to_tma_tickets_and_tasks.php.stub';
    }

    private function time(string $model, int $id, bool $billable, bool $deleted = false): void
    {
        DB::table('tma_time_entries')->insert(['subject_type' => (new $model)->getMorphClass(), 'subject_id' => $id, 'billable' => $billable, 'deleted_at' => $deleted ? now() : null]);
    }

    /** @return array<int, bool> */
    private function optionsOf(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('non_billable', 'id')->map(fn (mixed $value): bool => (bool) $value)->all();
    }

    public function test_a_record_takes_the_option_when_all_its_time_was_not_billable(): void
    {
        DB::table('tma_tickets')->insert([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]]);
        DB::table('tma_tasks')->insert([['id' => 1], ['id' => 2]]);
        $this->time(Ticket::class, 1, false);
        $this->time(Ticket::class, 1, false);
        // Une saisie facturable supprimée ne compte pas ; une partie seulement non facturable ne suffit pas.
        $this->time(Ticket::class, 1, true, deleted: true);
        $this->time(Ticket::class, 2, false);
        $this->time(Ticket::class, 2, true);
        $this->time(Ticket::class, 3, true);
        // Le même identifiant qu'un ticket ne s'y mêle pas.
        $this->time(ProjectTask::class, 1, true);
        $this->time(ProjectTask::class, 2, false);

        $this->migration()->up();

        $this->assertSame([1 => true, 2 => false, 3 => false, 4 => false], $this->optionsOf('tma_tickets'));
        $this->assertSame([1 => false, 2 => true], $this->optionsOf('tma_tasks'));
        $this->assertFalse(Schema::hasColumn('tma_time_entries', 'billable'));
        $this->assertSame(8, DB::table('tma_time_entries')->count());

        // En arrière, chaque saisie reprend ce que dit sa fiche.
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('tma_tickets', 'non_billable'));
        $this->assertFalse(Schema::hasColumn('tma_tasks', 'non_billable'));
        $this->assertSame(0, DB::table('tma_time_entries')->where('subject_type', (new Ticket)->getMorphClass())->where('subject_id', 1)->where('billable', true)->count());
        $this->assertSame(1, DB::table('tma_time_entries')->where('subject_type', (new ProjectTask)->getMorphClass())->where('billable', false)->count());
    }
}
