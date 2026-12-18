<?php

namespace Tests\Feature\Tma;

use App\Models\User;
use CharlesStOlive\FilamentTma\Events\TaskUpdated;
use CharlesStOlive\FilamentTma\Events\TicketUpdated;
use CharlesStOlive\FilamentTma\Filament\Livewire\AgentTimeEntries;
use CharlesStOlive\FilamentTma\Filament\Pages\MyDay;
use CharlesStOlive\FilamentTma\Filament\Resources\Tasks\Pages\EditTask;
use CharlesStOlive\FilamentTma\Filament\Resources\Tasks\Pages\ViewTask;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ViewTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\RelationManagers\TimeEntriesRelationManager;
use CharlesStOlive\FilamentTma\Filament\Widgets\TimeReportWidget;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Sync\Mirror;
use CharlesStOlive\FilamentTma\Sync\Payload;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\TimeLog;
use Filament\Actions\Testing\TestAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;

/**
 * L'option « Non facturable » d'un ticket ou d'une tâche : posée par le Support, quel que soit l'état de la fiche, elle
 * vaut pour tout son temps, déjà saisi compris. Elle se voit en saisissant du temps (la fiche, « Ma journée »), dans les
 * sommes du jour et du mois, dans le suivi des temps, et chez le client.
 */
class NonBillableTest extends TmaTestCase
{
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-14 15:00:00'));
        $this->asMaster();
        Instance::create(['uid' => self::CLIENT_UID, 'name' => 'Desapp', 'short_name' => 'EDM', 'url' => 'http://desapp.test/', 'token' => 'jeton']);
        $this->project = Project::create(['title' => 'Refonte', 'target_instance_uid' => self::CLIENT_UID]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function me(): User
    {
        return $this->agent('tma.task.*');
    }

    private function task(string $number, string $title, array $attributes = []): ProjectTask
    {
        return ProjectTask::query()->create([
            'number' => $number, 'target_instance_uid' => self::CLIENT_UID, 'project_id' => $this->project->getKey(), 'title' => $title,
            'state' => 'in_progress', 'published_at' => now()->subWeek(), ...$attributes,
        ]);
    }

    private function time(Model $subject, int $minutes, string $on = '2026-12-14'): TimeEntry
    {
        return TimeEntry::query()->create([
            'ulid' => strtolower((string) Str::ulid()), 'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(),
            'actor_id' => Actor::forUser(auth()->user())->getKey(), 'worked_on' => $on, 'minutes' => $minutes,
        ]);
    }

    public function test_the_option_is_set_from_the_record_whatever_its_state_and_goes_to_the_client(): void
    {
        $this->actingAs($this->me());
        $ticket = $this->serviceDeskTicket('closed');
        $this->time($ticket, 120, '2026-12-01');
        Event::fake([TicketUpdated::class, TaskUpdated::class]);

        // Rien au départ, même sur un ticket clos : l'état ne dit rien de la facturation.
        $this->assertFalse($ticket->refresh()->isNonBillable());
        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])->assertDontSee('acturable)');

        $time = Livewire::test(TimeEntriesRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class])
            ->assertSee(['Ce ticket : 2 h', 'Rendre non facturable'])
            ->callAction(TestAction::make('nonBillable')->table())
            ->assertDispatched(TimeEntriesRelationManager::TIMELINE_CHANGED)
            ->assertSee(['Ce ticket : 2 h (non facturable)', 'Rendre facturable']);
        $this->assertTrue($ticket->refresh()->isNonBillable());
        $this->assertSame('closed', $ticket->state::getMorphClass());
        Event::assertDispatchedTimes(TicketUpdated::class, 1);

        $time->callAction(TestAction::make('nonBillable')->table())->assertSee('Rendre non facturable');
        $this->assertFalse($ticket->refresh()->isNonBillable());

        $task = $this->task('T-0001', 'Maquettes');
        app(TimeLog::class)->setNonBillable($task, true, Context::current());
        app(TimeLog::class)->setNonBillable($task, true, Context::current());
        $this->assertTrue($task->refresh()->isNonBillable());
        Event::assertDispatchedTimes(TaskUpdated::class, 1);
    }

    public function test_only_who_logs_time_at_the_support_sets_it_and_not_once_invoiced(): void
    {
        $this->actingAs($me = $this->me());
        $ticket = $this->serviceDeskTicket();

        try {
            app(TimeLog::class)->setNonBillable($ticket, true, Context::ui($this->supportMember()));
            $this->fail('Sans le droit de saisir du temps, pas d’option.');
        } catch (AuthorizationException) {
        }

        $this->time($ticket, 60)->forceFill(['invoice_type' => 'invoice', 'invoice_id' => 1])->saveQuietly();

        try {
            app(TimeLog::class)->setNonBillable($ticket, true, Context::ui($me));
            $this->fail('Du temps est facturé : l’option ne change plus.');
        } catch (ValidationException) {
        }

        // Le verrou est dans le modèle : il vaut pour tous les chemins.
        try {
            $ticket->forceFill(['non_billable' => true])->save();
            $this->fail('Le modèle refuse aussi.');
        } catch (LogicException) {
        }

        $this->assertFalse($ticket->refresh()->isNonBillable());
        Livewire::test(TimeEntriesRelationManager::class, ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class])
            ->assertActionHidden(TestAction::make('nonBillable')->table());

        $this->asClient();
        $this->assertFalse(app(TimeLog::class)->canSetNonBillable($ticket, Context::ui($me)));
    }

    public function test_the_task_form_has_the_option(): void
    {
        $this->actingAs($this->me());
        $task = $this->task('T-0001', 'Maquettes', ['state' => 'done', 'done_at' => now()]);
        Event::fake([TaskUpdated::class]);

        Livewire::test(EditTask::class, ['record' => $task->getKey()])
            ->assertSee(['Non facturable', 'quel que soit son état'])
            ->fillForm(['non_billable' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($task->refresh()->isNonBillable());
        Event::assertDispatched(TaskUpdated::class);

        // Une fois du temps facturé, le champ est figé ; le reste de la tâche se modifie encore.
        $this->time($task, 60)->forceFill(['invoice_type' => 'invoice', 'invoice_id' => 1])->saveQuietly();
        Livewire::test(EditTask::class, ['record' => $task->getKey()])
            ->assertFormFieldDisabled('non_billable')
            ->fillForm(['title' => 'Maquettes v2'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['Maquettes v2', true], [$task->refresh()->title, $task->isNonBillable()]);
    }

    public function test_logging_time_recalls_it_and_no_longer_asks(): void
    {
        $this->actingAs($this->me());
        $billable = $this->task('T-0001', 'Maquettes');
        $free = $this->task('T-0002', 'Reprise', ['non_billable' => true]);
        $recall = 'Cette fiche est non facturable : ce temps ne sera pas facturé.';

        foreach ([[$billable, false], [$free, true]] as [$task, $recalled]) {
            $day = Livewire::test(MyDay::class)->mountAction(TestAction::make('logTime')->table('task-'.$task->getKey()))->assertFormFieldDoesNotExist('billable');
            $record = Livewire::test(TimeEntriesRelationManager::class, ['ownerRecord' => $task, 'pageClass' => ViewTask::class])->mountAction(TestAction::make('logTime')->table());

            foreach ([$day, $record] as $page) {
                $recalled ? $page->assertMountedActionModalSee($recall) : $page->assertMountedActionModalDontSee($recall);
            }
        }
    }

    public function test_my_day_marks_the_rows_and_tells_the_share_of_the_day_and_the_month(): void
    {
        $this->actingAs($this->me());
        $maquettes = $this->task('T-0001', 'Maquettes');
        $reprise = $this->task('T-0002', 'Reprise', ['non_billable' => true]);
        $this->time($maquettes, 60);
        $this->time($maquettes, 360, '2026-12-03');

        // Sans temps non facturable, les sommes n'en disent rien ; la ligne, elle, porte la mention.
        $page = Livewire::test(MyDay::class);
        $this->assertSame('Total du jour : 1 h · Décembre 2026 : 1 j', $page->instance()->totals()['line']);
        $page->assertSeeInOrder(['Maquettes', 'Reprise', 'Non facturable'])->assertDontSee('non facturable');

        $this->time($reprise, 30);
        $this->time($reprise, 180, '2026-12-03');
        $page = Livewire::test(MyDay::class)->assertSee(['1,5 h (dont 0,5 h non facturable)', '1,5 j (dont 0,5 j non facturable)']);
        $this->assertSame('Total du jour : 1,5 h (dont 0,5 h non facturable) · Décembre 2026 : 1,5 j (dont 0,5 j non facturable)', $page->instance()->totals()['line']);

        // Le filtre par application vaut aussi pour la part ; un jour tout entier non facturable le dit d'un mot.
        Livewire::test(MyDay::class)->filterTable('instance', [self::CLIENT_UID])->assertSee('1,5 h (dont 0,5 h non facturable)');
        $this->time($reprise, 45, '2026-12-10');
        Livewire::withQueryParams(['day' => '2026-12-10'])->test(MyDay::class)->assertSee('0,75 h (non facturable)');
    }

    public function test_the_time_report_tells_which_items_and_how_much(): void
    {
        $this->actingAs($this->me());
        $ticket = $this->serviceDeskTicket('closed');
        $ticket->forceFill(['title' => 'Panne', 'project_id' => $this->project->getKey(), 'non_billable' => true])->save();
        $this->time($ticket, 60);
        $this->time($maquettes = $this->task('T-0001', 'Maquettes'), 210);
        $this->time($this->task('T-0002', 'Reprise', ['non_billable' => true]), 210);
        $this->time($maquettes, 60, '2026-11-20');

        $widget = Livewire::test(TimeReportWidget::class)
            ->assertSee(['1,14 j (dont 0,64 j non facturable) au total', 'dont 0,5 j non facturable', 'DES-0001 Panne', 'T-0002 Reprise']);
        $this->assertSame(implode("\n", [
            '| **TMA · EDM** | **0,14 j (non facturable)** |  |',
            '| DES-0001 Panne – non facturable | 1 h |  |',
            '| **Refonte (hors tickets de TMA) · Desapp** | **1 j (dont 0,5 j non facturable)** | **1,14 j** |',
            '| T-0001 Maquettes | 3,5 h |  |',
            '| T-0002 Reprise – non facturable | 3,5 h |  |',
        ]), $this->rowsOf($widget->instance()->copyableTable()->markdown()));
        $this->assertStringContainsString('T-0002 Reprise – non facturable</td>', $widget->instance()->copyableTable()->html());

        // Le mois d'avant, sans temps non facturable : pas un mot.
        $widget->call('showMonth', '2026-11')->assertSee('0,14 j au total')->assertDontSee('non facturable');

        $widget->set('mode', TimeReportWidget::BY_PROJECT)
            ->assertSee(['1,29 j (dont 0,64 j non facturable) au total', 'dont 0,64 j non facturable', 'dont 3,5 h non facturable']);
        $this->assertSame(implode("\n", [
            '| **Refonte · Desapp** | **1,29 j (dont 0,64 j non facturable)** |  |',
            '| TMA (DES-0001 Panne – non facturable) | 1 h (non facturable) |  |',
            '| Novembre 2026 (T-0001 Maquettes) | 1 h |  |',
            '| Décembre 2026 (T-0001 Maquettes, T-0002 Reprise – non facturable) | 1 j (dont 3,5 h non facturable) |  |',
        ]), $this->rowsOf($widget->instance()->copyableTable()->markdown()));
    }

    /** Les lignes d'un tableau Markdown, sans son titre ni ses en-têtes. */
    private function rowsOf(string $markdown): string
    {
        return implode("\n", array_slice(explode("\n", $markdown), 6));
    }

    public function test_the_client_receives_it_silently_and_the_master_never_takes_it_back(): void
    {
        $this->actingAs($this->me());
        $ticket = $this->serviceDeskTicket();
        $task = $this->task('T-0001', 'Maquettes');
        $sent = fn (Ticket|ProjectTask $subject, array $more): array => [
            ...($subject instanceof Ticket ? Payload::ticket($subject) : Payload::task($subject)), 'version' => $subject->sync_version + 1,
            'time' => ['total_minutes' => 90, 'by_month' => ['2026-12' => 90]], ...$more,
        ];
        $this->assertFalse(Payload::ticket($ticket)['non_billable']);

        // Le maître décide : ce que dit un client ne change rien.
        Mirror::ticket($sent($ticket, ['non_billable' => true]));
        $this->assertFalse($ticket->refresh()->isNonBillable());

        $this->asClient();
        Notification::fake();
        Mirror::ticket($sent($ticket, ['non_billable' => true]));
        Mirror::snapshot(['kind' => 'task', 'task' => $sent($task, ['non_billable' => true]), 'entries' => [], 'transitions' => []]);
        $this->assertTrue($ticket->refresh()->isNonBillable());
        $this->assertTrue($task->refresh()->isNonBillable());
        Notification::assertNothingSent();

        // Un maître d'avant l'option ne l'envoie pas : rien ne change ici.
        Mirror::ticket(collect($sent($ticket, []))->except('non_billable')->all());
        $this->assertTrue($ticket->refresh()->isNonBillable());

        // Le client le lit sur la fiche et dans le suivi des temps ; il ne peut pas le changer.
        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->assertSee('Ce ticket : 1,5 h (non facturable)')
            ->assertDontSee('Rendre facturable');
        Livewire::test(AgentTimeEntries::class, ['record' => $ticket])->assertDontSee('Rendre facturable');
        Livewire::test(TimeReportWidget::class)->assertSee(['T-0001 Maquettes', 'non facturable']);
    }
}
