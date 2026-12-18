<?php

namespace Tests\Feature\Tma;

use App\Models\User;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Filament\Pages\MyDay;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\Timeline;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * « Ma journée » (maître) : un jour, ses tickets et ses tâches ouverts (clos le jour même compris, ou avec du temps
 * saisi ce jour-là), le temps du jour de chaque ligne, la saisie au jour montré, les lignes masquées pour la session,
 * le filtre par application, les sommes du jour et du mois.
 */
class MyDayTest extends TmaTestCase
{
    private const OTHER_UID = '01JTESTOTHER00000000000000';

    private ?Project $project = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Lundi 14 décembre 2026, 15 h (UTC) : le jour montré par défaut.
        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00'));
        $this->asMaster();
        Instance::create(['uid' => self::CLIENT_UID, 'name' => 'Desapp', 'short_name' => 'EDM', 'url' => 'http://desapp.test/', 'token' => 'jeton']);
        Instance::create(['uid' => self::OTHER_UID, 'name' => 'Macobois', 'short_name' => 'MCB', 'url' => 'http://macobois.test/', 'token' => 'jeton']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function me(): User
    {
        return $this->supportMember('tma.ticket.time', 'tma.task.viewany', 'tma.task.view', 'tma.task.time');
    }

    /** Un ticket arrivé au Support le `$createdOn`, dans l'état `$state` (fini le `$endedOn`). */
    private function ticket(string $number, string $state = 'in_progress', string $createdOn = '2026-12-01', ?string $endedOn = null, string $instance = self::CLIENT_UID): Ticket
    {
        $ticket = $this->serviceDeskTicket($state, $number);
        $ticket->forceFill([
            'title' => "Ticket {$number}", 'source_instance_uid' => $instance, 'created_at' => Carbon::parse($createdOn.' 09:00'),
            ...($endedOn !== null ? [$state === 'cancelled' ? 'cancelled_at' : 'closed_at' => Carbon::parse($endedOn.' 10:00')] : []),
        ])->save();

        return $ticket;
    }

    private function task(string $title, string $state = 'in_progress', string $createdOn = '2026-12-01', ?string $doneOn = null): ProjectTask
    {
        $this->project ??= Project::create(['title' => 'Refonte', 'target_instance_uid' => self::CLIENT_UID]);
        $task = ProjectTask::query()->create([
            'number' => 'T-'.str_pad((string) (ProjectTask::query()->withTrashed()->count() + 1), 4, '0', STR_PAD_LEFT),
            'target_instance_uid' => self::CLIENT_UID, 'project_id' => $this->project->getKey(), 'title' => $title, 'state' => $state,
            'published_at' => Carbon::parse($createdOn), 'done_at' => $doneOn !== null ? Carbon::parse($doneOn.' 11:00') : null,
        ]);
        $task->forceFill(['created_at' => Carbon::parse($createdOn.' 09:00')])->save();

        return $task;
    }

    private function time(Model $subject, int $minutes, string $on, ?User $user = null): void
    {
        TimeEntry::query()->create([
            'ulid' => strtolower((string) Str::ulid()), 'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(),
            'actor_id' => Actor::forUser($user ?? auth()->user())->getKey(), 'worked_on' => $on, 'minutes' => $minutes,
        ]);
    }

    public function test_only_the_support_with_the_time_right_sees_the_page(): void
    {
        $this->actingAs($this->supportMember());
        $this->assertFalse(MyDay::canAccess());

        $this->actingAs($this->me());
        $this->assertTrue(MyDay::canAccess());
        $this->get(MyDay::getUrl())->assertOk()->assertSee('Ma journée');

        // Dans une application cliente, jamais : le temps ne s'y saisit pas.
        $this->asClient();
        $this->assertFalse(MyDay::canAccess());
    }

    public function test_a_day_lists_what_was_open_closed_that_day_or_worked_on(): void
    {
        $this->actingAs($me = $this->me());

        $open = $this->ticket('DES-0001');
        $awaiting = $this->ticket('DES-0002', 'awaiting_requester');
        $closedToday = $this->ticket('DES-0003', 'closed', endedOn: '2026-12-14');
        $closedBefore = $this->ticket('DES-0004', 'closed', endedOn: '2026-12-10');
        $later = $this->ticket('DES-0005', createdOn: '2026-12-15');
        $workedOn = $this->ticket('DES-0006', 'closed', endedOn: '2026-12-02');
        $this->time($workedOn, 30, '2026-12-14');
        $task = $this->task('Maquettes');
        $doneToday = $this->task('Export', 'done', doneOn: '2026-12-14');
        $doneBefore = $this->task('Import', 'done', doneOn: '2026-12-03');
        $this->time($task, 90, '2026-12-14');
        $this->time($task, 60, '2026-12-11');
        // Le temps d'un collègue compte dans le total de la ligne, pas dans le jour.
        $this->time($open, 45, '2026-12-14', $this->me());

        Livewire::test(MyDay::class)
            ->assertSet('day', '2026-12-14')
            ->assertSee('Lundi 14 décembre 2026')
            ->assertSee(['DES-0001', 'DES-0002', 'DES-0003', 'DES-0006', 'T-0001', 'T-0002'])
            ->assertDontSee(['DES-0004', 'DES-0005', 'T-0003'])
            // Ce jour : 1,5 h sur T-0001, 30 min sur DES-0006 ; total de T-0001, 2,5 h ; de DES-0001, 0,75 h (le collègue).
            ->assertSee(['1,5 h', '2,5 h', '30 min', '0,75 h'])
            // En bas : le jour (2 h) et décembre (3 h).
            ->assertSee(['Total du jour', '2 h', 'Décembre 2026', '0,43 j']);

        // La veille : DES-0003 et T-0002 étaient encore ouverts, DES-0004 aussi (clos le 10).
        Livewire::test(MyDay::class)
            ->callAction(TestAction::make('previousDay')->table())
            ->assertSet('day', '2026-12-13')
            ->assertSee(['DES-0003', 'T-0002', 'DES-0001'])
            ->assertDontSee(['DES-0004', 'DES-0006']);

        // Pas de jour à venir : l'adresse le ramène à aujourd'hui.
        Livewire::withQueryParams(['day' => '2026-12-20'])->test(MyDay::class)->assertSet('day', '2026-12-14');
        Livewire::withQueryParams(['day' => '2026-12-10'])->test(MyDay::class)
            ->assertSet('day', '2026-12-10')
            ->assertSee('DES-0004');
    }

    public function test_a_task_created_late_counts_from_its_start(): void
    {
        $this->actingAs($this->me());

        // Créées aujourd'hui (le 14) : l'une commencée le 9, l'autre sans début saisi, la dernière prévue pour le 20.
        $late = $this->task('Commencée le 9', createdOn: '2026-12-14');
        $late->update(['starts_on' => '2026-12-09']);
        $this->task('Sans début', createdOn: '2026-12-14');
        $this->task('Prévue le 20', createdOn: '2026-12-14')->update(['starts_on' => '2026-12-20']);
        // Créée et terminée aujourd'hui, pour un travail du 10.
        $this->task('Finie après coup', 'done', createdOn: '2026-12-14', doneOn: '2026-12-14')->update(['starts_on' => '2026-12-10']);

        Livewire::withQueryParams(['day' => '2026-12-08'])->test(MyDay::class)
            ->assertDontSee(['T-0001', 'T-0002', 'T-0003', 'T-0004']);
        Livewire::withQueryParams(['day' => '2026-12-09'])->test(MyDay::class)
            ->assertSee('T-0001')
            ->assertDontSee(['T-0002', 'T-0003', 'T-0004'])
            // Le temps s'y saisit au jour montré.
            ->mountAction(TestAction::make('logTime')->table('task-'.$late->getKey()))
            ->assertActionDataSet(['worked_on' => '2026-12-09']);
        Livewire::withQueryParams(['day' => '2026-12-10'])->test(MyDay::class)
            ->assertSee(['T-0001', 'T-0004'])
            ->assertDontSee(['T-0002', 'T-0003']);
        // Le jour de la création, toutes y sont, même celle dont le début est à venir.
        Livewire::withQueryParams(['day' => '2026-12-14'])->test(MyDay::class)
            ->assertSee(['T-0001', 'T-0002', 'T-0003', 'T-0004']);
    }

    public function test_time_is_logged_on_the_day_shown(): void
    {
        $this->actingAs($this->me());
        $ticket = $this->ticket('DES-0001');
        $note = app(Timeline::class)->add($ticket, EntryType::Note, '<p>Analyse</p>', Context::current());

        Livewire::withQueryParams(['day' => '2026-12-11'])->test(MyDay::class)
            ->mountAction(TestAction::make('logTime')->table('ticket-'.$ticket->getKey()))
            ->assertActionDataSet(['worked_on' => '2026-12-11'])
            ->setActionData(['duration_hours' => 3, 'duration_minutes' => 30, 'entry_id' => $note->getKey()])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee('3,5 h');

        $time = TimeEntry::query()->sole();
        $this->assertSame('2026-12-11', $time->worked_on->toDateString());
        $this->assertSame(210, $time->minutes);
        $this->assertSame($note->getKey(), $time->entry_id);
    }

    public function test_a_row_is_hidden_for_the_session_unless_worked_on_that_day(): void
    {
        $this->actingAs($this->me());
        $ticket = $this->ticket('DES-0001');
        $task = $this->task('Maquettes');

        $page = Livewire::test(MyDay::class)
            ->callAction(TestAction::make('hide')->table('ticket-'.$ticket->getKey()))
            ->assertDontSee('DES-0001')
            ->assertSee(['T-0001', '1 masquée']);
        $this->assertSame(['ticket-'.$ticket->getKey()], session('filament-tma.my-day.hidden'));

        // On peut les montrer pour les réafficher.
        $page->callAction(TestAction::make('toggleHidden')->table())
            ->assertSee(['DES-0001', 'Masquée pour la session'])
            ->callAction(TestAction::make('hide')->table('ticket-'.$ticket->getKey()))
            ->assertSee('DES-0001')
            ->callAction(TestAction::make('toggleHidden')->table())
            ->assertSee('DES-0001');
        $this->assertSame([], session('filament-tma.my-day.hidden'));
        $this->assertFalse(session('filament-tma.my-day.show-hidden'));

        // Masquée, une ligne revient le jour où l'on y a saisi du temps.
        session(['filament-tma.my-day.hidden' => ['task-'.$task->getKey()]]);
        $this->time($task, 20, '2026-12-14');
        Livewire::test(MyDay::class)->assertSee(['T-0001', 'Masquée pour la session']);
        Livewire::withQueryParams(['day' => '2026-12-12'])->test(MyDay::class)->assertDontSee('T-0001');
    }

    public function test_filter_by_application(): void
    {
        $this->actingAs($this->me());
        $edm = $this->ticket('DES-0001');
        $mcb = $this->ticket('MCB-0001', instance: self::OTHER_UID);
        $this->time($edm, 60, '2026-12-14');
        $this->time($mcb, 120, '2026-12-14');

        Livewire::test(MyDay::class)
            ->assertSee(['DES-0001', 'MCB-0001', '3 h'])
            ->filterTable('instance', [self::CLIENT_UID])
            ->assertSee(['DES-0001', 'EDM · TMA'])
            ->assertDontSee('MCB-0001')
            ->assertDontSee('3 h');
    }
}
