<?php

namespace Tests\Feature\Tma;

use App\Models\User;
use Carbon\CarbonImmutable;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Filament\Pages\MyDay;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Support\DayFilters;
use CharlesStOlive\FilamentTma\Support\DaySheet;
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

    /** Sur une tâche, la fenêtre a en plus l'éditeur du nouveau message : une ligne de la page (un tableau) doit lui aller. */
    public function test_time_is_logged_on_a_task_with_or_without_a_message(): void
    {
        $this->actingAs($this->supportMember('tma.task.viewany', 'tma.task.view', 'tma.task.time', 'tma.task.comment'));
        $task = $this->task('Maquettes');
        $log = TestAction::make('logTime')->table('task-'.$task->getKey());

        // Une durée seule : le temps porte sur la tâche entière.
        Livewire::test(MyDay::class)
            ->mountAction($log)
            ->assertSchemaComponentVisible('message', 'mountedActionSchema0')
            ->setActionData(['duration_days' => 1])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $time = TimeEntry::query()->sole();
        $this->assertSame([$task->getKey(), 420, null], [$time->subject_id, $time->minutes, $time->entry_id]);

        // Avec ce qui a été fait : un nouveau message de la tâche.
        Livewire::test(MyDay::class)
            ->callAction($log, ['duration_hours' => 2, 'message' => '<p>Page d’accueil</p>'])
            ->assertHasNoActionErrors();
        $time = TimeEntry::query()->latest('id')->first();
        $this->assertSame(120, $time->minutes);
        $this->assertStringContainsString('Page d’accueil', $time->entry->body);

        // Sur un message déjà là.
        Livewire::test(MyDay::class)
            ->callAction($log, ['duration_minutes' => 10, 'entry_id' => $time->entry_id])
            ->assertHasNoActionErrors();
        $this->assertSame($time->entry_id, TimeEntry::query()->latest('id')->first()->entry_id);
        $this->assertSame(1, $task->entries()->count());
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

    public function test_state_filters_only_touch_their_own_kind_and_the_totals_follow(): void
    {
        $this->actingAs($this->me());
        $this->time($this->ticket('DES-0001'), 60, '2026-12-14');
        $this->time($this->ticket('DES-0002', 'awaiting_requester'), 120, '2026-12-14');
        $this->time($this->task('Maquettes'), 180, '2026-12-14');
        $this->time($done = $this->task('Export', 'done', doneOn: '2026-12-14'), 240, '2026-12-14');

        $page = Livewire::test(MyDay::class)
            ->assertSee(['État des tickets', 'État des tâches'])
            ->filterTable('ticket_state', ['awaiting_requester'])
            ->assertSee(['DES-0002', 'T-0001', 'T-0002'])
            ->assertDontSee('DES-0001');
        $this->assertSame('9 h', $page->instance()->totals()['day']);

        $page->filterTable('task_state', ['done'])
            ->assertSee(['DES-0002', $done->number])
            ->assertDontSee(['DES-0001', 'T-0001']);
        $this->assertSame('6 h', $page->instance()->totals()['day']);

        // Gardés dans la session.
        Livewire::test(MyDay::class)->assertSee('DES-0002')->assertDontSee(['DES-0001', 'T-0001']);
        $page->resetTableFilters()->assertSee(['DES-0001', 'DES-0002', 'T-0001', 'T-0002']);
    }

    public function test_period_filters_on_the_creation_and_the_last_activity(): void
    {
        $this->actingAs($this->me());
        $active = fn (Model $subject, ?string $at) => $subject->forceFill(['last_activity_at' => $at])->saveQuietly();
        $active($this->ticket('DES-0001', createdOn: '2026-11-02'), '2026-12-10 23:30:00');
        $active($this->ticket('DES-0002', createdOn: '2026-12-01'), '2026-12-03 08:00:00');
        $active($this->task('Maquettes', createdOn: '2026-12-05'), '2026-12-11 08:00:00');
        // Sans activité notée : sa création en tient lieu.
        $active($this->task('Export', createdOn: '2026-12-12'), null);

        // Du premier jour au dernier compris ; une seule des deux dates suffit.
        Livewire::test(MyDay::class)
            ->filterTable('created', ['from' => '2026-12-01', 'until' => '2026-12-05'])
            ->assertSee(['DES-0002', 'T-0001', 'Créé à partir du 01/12/2026', 'Créé jusqu’au 05/12/2026'])
            ->assertDontSee(['DES-0001', 'T-0002'])
            ->filterTable('created', ['from' => '2026-12-05', 'until' => null])
            ->assertSee(['T-0001', 'T-0002'])
            ->assertDontSee(['DES-0001', 'DES-0002'])
            ->resetTableFilters()
            ->filterTable('activity', ['from' => '2026-12-11', 'until' => null])
            ->assertSee(['T-0001', 'T-0002'])
            ->assertDontSee(['DES-0001', 'DES-0002'])
            // Une date qui n'en est pas une ne filtre pas.
            ->filterTable('activity', ['from' => 'hier', 'until' => null])
            ->assertSee(['DES-0001', 'DES-0002', 'T-0001', 'T-0002']);

        // Les jours se lisent dans le fuseau de la personne : le 10 à 23 h 30 UTC, c'est le 11 à Paris.
        $shown = fn (string $timezone): array => (new DaySheet(CarbonImmutable::parse('2026-12-14'), [], new DayFilters(activeFrom: '2026-12-11'), $timezone))
            ->items()->map(fn (array $item): string => $item['subject']->number)->sort()->values()->all();
        $this->assertSame(['T-0001', 'T-0002'], $shown('UTC'));
        $this->assertSame(['DES-0001', 'T-0001', 'T-0002'], $shown('Europe/Paris'));
    }

    /** L'icône ouvre le calendrier du navigateur, sans fenêtre : le champ de date est dans la page. */
    public function test_the_calendar_shows_the_picked_day(): void
    {
        $this->actingAs($this->me());
        $this->ticket('DES-0001', createdOn: '2026-12-10');

        Livewire::test(MyDay::class)
            ->assertSeeHtml(['type="date"', 'max="2026-12-14"', 'showPicker()'])
            ->call('showDay', '2026-12-09')
            ->assertSet('day', '2026-12-09')
            ->assertSee('Mercredi 9 décembre 2026')
            ->assertDontSee('DES-0001')
            // Un jour à venir, ou faux : aujourd'hui.
            ->call('showDay', '2027-01-01')
            ->assertSet('day', '2026-12-14')
            ->assertSee('DES-0001');
    }
}
