<?php

namespace Tests\Feature\Tma;

use App\Models\User;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\Pages\ViewProject;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\ProjectResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\RelationManagers\TicketsRelationManager;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\Tables\TicketCandidatesTable;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\CreateTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ViewTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Filament\Widgets\TimeReportWidget;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Sync\Mirror;
use CharlesStOlive\FilamentTma\Sync\Payload;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TableSelect;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\ExtendBlade\ExtendBlade;

/**
 * Les tickets de TMA d'un projet : créés dans le projet ou depuis l'une de ses tâches, associés ensuite par le Support
 * (l'onglet « Tickets » de la fiche du projet), synchronisés. Dans le suivi des temps, ils restent dans la TMA par mois
 * (le projet dit « hors tickets de TMA ») ; par projet, ils viennent sous lui, sans mois, et comptent dans son total.
 */
class ProjectTicketsTest extends TmaTestCase
{
    private const OTHER_UID = '01JTESTOTHER00000000000000';

    private function project(string $title = 'Portail parrain', array $attributes = []): Project
    {
        return Project::create(['title' => $title, 'target_instance_uid' => self::CLIENT_UID, ...$attributes]);
    }

    private function desapp(): Instance
    {
        Http::fake([
            'desapp.test/api/tma/v1/users*' => Http::response(['data' => [['id' => '7', 'name' => 'Ada Lovelace', 'email' => 'ada@client.test', 'service_desk' => true]]]),
            'desapp.test/*' => Http::response(['missing_media' => []]),
        ]);

        return Instance::create(['uid' => self::CLIENT_UID, 'name' => 'Desapp', 'short_name' => 'EDM', 'url' => 'https://desapp.test', 'token' => 'jeton-desapp']);
    }

    /** @return array<int, array{0: string, 1: ?string}> les tickets envoyés à Desapp : leur numéro et leur projet */
    private function sentTickets(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sync') && data_get($request->data(), 'kind') === 'ticket')
            ->map(fn (array $pair): array => [data_get($pair[0]->data(), 'ticket.number'), data_get($pair[0]->data(), 'ticket.project_ulid')])
            ->values()->all();
    }

    /**
     * La fenêtre de l'action montée : Filament la rend à part (`wire:partial`), hors du HTML du composant de test ;
     * on la rend comme Livewire, le composant en `$this`.
     *
     * @param  list<string>  $texts
     */
    private function assertModalShows(Testable $component, array $texts): void
    {
        // Hors d'une requête Livewire : sinon Filament (5.12) cherche le panel d'origine du tableau de la fenêtre, et répond 404.
        request()->setRouteResolver(fn (): ?Route => null);
        $blade = app(ExtendBlade::class);
        $blade->startLivewireRendering($component->instance());

        try {
            $html = $component->instance()->getMountedAction()->toModalHtmlable()->toHtml();
        } finally {
            $blade->endLivewireRendering();
        }

        foreach ($texts as $text) {
            $this->assertStringContainsString(e($text), $html);
        }
    }

    /** Un ticket transmis au Support (vu du maître), son titre et sa dernière activité. */
    private function ticket(string $number, string $state = 'in_progress', ?Project $project = null): Ticket
    {
        $ticket = $this->serviceDeskTicket($state, $number);
        $ticket->forceFill(['title' => "Ticket {$number}", 'project_id' => $project?->getKey(), 'last_activity_at' => now()->subMinutes((int) substr($number, -2))])->save();

        return $ticket->refresh();
    }

    private function task(string $number, Project $project, array $attributes = []): ProjectTask
    {
        return ProjectTask::query()->create([
            'number' => $number, 'target_instance_uid' => self::CLIENT_UID, 'project_id' => $project->getKey(),
            'title' => "Tâche {$number}", 'state' => 'in_progress', 'published_at' => now()->subMonths(3), 'last_activity_at' => now(), ...$attributes,
        ]);
    }

    /** Maître : du temps saisi sur un ticket ou une tâche. */
    private function time(Model $subject, int $minutes, Carbon $on): void
    {
        TimeEntry::query()->create([
            'ulid' => strtolower((string) Str::ulid()), 'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(),
            'actor_id' => Actor::forUser($this->supportMember())->getKey(), 'worked_on' => $on->toDateString(), 'minutes' => $minutes,
        ]);
    }

    public function test_the_support_files_tickets_under_a_project_from_its_page_and_the_client_learns_it(): void
    {
        $this->asMaster();
        $this->desapp();
        $portal = $this->project();
        $export = $this->project('Export comptable');
        $first = $this->ticket('DES-0001');
        $closed = $this->ticket('DES-0002', 'closed');
        $moving = $this->ticket('DES-0003', project: $export);
        $elsewhere = Ticket::create([
            'title' => 'Une autre application', 'number' => 'AUT-0001', 'source_instance_uid' => self::OTHER_UID,
            'created_on_instance_uid' => self::OTHER_UID, 'requester_actor_id' => $this->clientActor()->getKey(),
            'created_by_actor_id' => $this->clientActor()->getKey(), 'state' => 'in_progress',
        ]);
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.project.viewany', 'tma.project.view', 'tma.project.edit', 'tma.ticket.viewany', 'tma.ticket.view')->create());

        // Deux onglets sous la fiche : les tâches, puis les tickets.
        $this->assertSame(['Tâches', 'Tickets'], collect(ProjectResource::getRelations())
            ->map(fn (string $manager): string => $manager::getTitle($portal, ViewProject::class))->all());

        // La fenêtre : une table Filament des tickets à associer (`TicketCandidatesTable`), pour ce projet.
        $manager = Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $portal, 'pageClass' => ViewProject::class])
            ->assertSee('Aucun ticket dans ce projet')
            ->assertActionVisible(TestAction::make('associateTickets')->table())
            ->mountAction(TestAction::make('associateTickets')->table())
            ->assertFormFieldExists('tickets', fn (TableSelect $field): bool => $field->isMultiple()
                && $field->getTableConfiguration() === TicketCandidatesTable::class
                && $field->getTableArguments() === ['project' => $portal->getKey()]);
        $this->assertModalShows($manager, ['DES-0001', 'Ticket DES-0002', 'Sans projet', 'Associer']);
        // Rien de coché : la fenêtre le dit.
        $manager->callMountedAction()
            ->assertHasFormErrors(['tickets' => 'Cochez au moins un ticket.']);
        // La table ne fait que montrer : un ticket d'une autre application, envoyé quand même, n'est pas associé.
        $manager->fillForm(['tickets' => [(string) $first->getKey(), (string) $closed->getKey(), (string) $moving->getKey(), (string) $elsewhere->getKey()]])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('3 tickets associés au projet')
            ->assertCanSeeTableRecords([$first, $closed, $moving]);

        $this->assertTrue($first->refresh()->project->is($portal));
        $this->assertTrue($moving->refresh()->project->is($portal));
        $this->assertNull($elsewhere->refresh()->project_id);
        // Le client l'apprend : chaque ticket repart, avec son projet.
        $this->assertEqualsCanonicalizing([
            ['DES-0001', $portal->ulid], ['DES-0002', $portal->ulid], ['DES-0003', $portal->ulid],
        ], $this->sentTickets());

        // Le ticket cite son projet.
        Livewire::test(ViewTicket::class, ['record' => $first->getKey()])->assertSee(['Projet', 'Portail parrain']);

        // Retiré du projet, il reste un ticket de TMA.
        Http::fake(['desapp.test/*' => Http::response(['missing_media' => []])]);
        $manager->callAction(TestAction::make('removeFromProject')->table($first))
            ->assertNotified('1 ticket retiré du projet')
            ->assertCanNotSeeTableRecords([$first]);
        $this->assertNull($first->refresh()->project_id);
        $this->assertSame([['DES-0001', null]], $this->sentTickets());

        // Un projet qui a des tickets ne se supprime pas.
        $this->assertFalse(ProjectResource::canDelete($portal));

        // Plus rien à associer : la table le dit, sans bouton « Associer ».
        $other = $this->project('Archives');
        Ticket::query()->whereKeyNot($elsewhere->getKey())->update(['project_id' => $other->getKey()]);
        $empty = Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $other, 'pageClass' => ViewProject::class])
            ->mountAction(TestAction::make('associateTickets')->table());
        $this->assertModalShows($empty, ['Aucun ticket à associer']);
        $this->assertNull($empty->instance()->getMountedAction()->getModalSubmitAction());
    }

    public function test_the_tickets_to_file_are_a_table_to_search_and_filter(): void
    {
        $this->asMaster();
        $this->desapp();
        $portal = $this->project();
        $export = $this->project('Export comptable');
        $first = $this->ticket('DES-0001');
        $closed = $this->ticket('DES-0002', 'closed');
        $moving = $this->ticket('DES-0003', project: $export);
        $already = $this->ticket('DES-0004', project: $portal);
        $grace = $this->clientActor('8', 'Grace Hopper');
        Ticket::query()->whereKey($closed->getKey())->update(['requester_actor_id' => $grace->getKey()]);
        Ticket::query()->whereKey($first->getKey())->update(['created_at' => now()->subMonth()]);
        $this->time($closed, 90, now());
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.project.viewany', 'tma.project.view', 'tma.project.edit', 'tma.ticket.viewany', 'tma.ticket.view')->create());
        $table = fn (Project $project): Testable => Livewire::test(TableSelectLivewireComponent::class, [
            'tableConfiguration' => base64_encode(TicketCandidatesTable::class),
            'tableArguments' => ['project' => $project->getKey()],
            'state' => [],
        ]);

        // D'office, les tickets sans projet, le plus récemment actif d'abord, avec leur temps passé.
        $table($portal)
            ->assertCanSeeTableRecords([$first, $closed], inOrder: true)
            ->assertCanNotSeeTableRecords([$moving, $already])
            ->assertSee('1,5 h')
            // Ceux d'un autre projet le disent.
            ->filterTable('in_project', true)
            ->assertCanSeeTableRecords([$moving])
            ->assertCanNotSeeTableRecords([$first, $closed, $already])
            ->assertSee('Export comptable')
            ->filterTable('in_project', false)
            // Par état, par demandeur, avec du temps passé, par date de création, par recherche.
            ->filterTable('state', ['closed'])
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$first])
            ->resetTableFilters()
            ->filterTable('requester_actor_id', [$grace->getKey()])
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$first])
            ->resetTableFilters()
            ->filterTable('with_time')
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$first])
            ->resetTableFilters()
            ->filterTable('created_at', ['from' => now()->subWeek()->toDateString()])
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$first])
            ->resetTableFilters()
            ->searchTable('DES-0001')
            ->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$closed]);

        // Les demandeurs proposés sont ceux des tickets à associer.
        $this->assertSame([$this->clientActor()->getKey() => 'Ada Lovelace', $grace->getKey() => 'Grace Hopper'],
            $table($portal)->instance()->getTable()->getFilter('requester_actor_id')->getOptions());

        // Sans le droit de modifier le projet, la table est vide.
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.project.viewany', 'tma.project.view', 'tma.ticket.viewany', 'tma.ticket.view')->create());
        $table($portal)->assertCountTableRecords(0);
    }

    public function test_only_the_support_with_the_right_to_edit_projects_files_tickets(): void
    {
        $this->asMaster();
        $this->desapp();
        $portal = $this->project();
        $this->ticket('DES-0001', project: $portal);

        // Sans le droit de modifier les projets : la liste seule.
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.project.viewany', 'tma.project.view', 'tma.ticket.viewany', 'tma.ticket.view')->create());
        Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $portal, 'pageClass' => ViewProject::class])
            ->assertSee(['DES-0001', 'Total des tickets'])
            ->assertActionHidden(TestAction::make('associateTickets')->table())
            ->assertActionHidden(TestAction::make('removeFromProject')->table(Ticket::query()->sole()))
            ->assertActionHidden(TestAction::make('newTicket')->table());

        // Chez le client, en lecture, même avec le droit de modifier les projets ; un correspondant y crée un ticket.
        $this->asClient();
        $this->actingAs($this->correspondent('tma.project.viewany', 'tma.project.view', 'tma.project.edit'));
        Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $portal, 'pageClass' => ViewProject::class])
            ->assertActionHidden(TestAction::make('associateTickets')->table())
            ->assertActionHidden(TestAction::make('removeFromProject')->table(Ticket::query()->sole()))
            ->assertActionVisible(TestAction::make('newTicket')->table())
            ->assertActionHasUrl(TestAction::make('newTicket')->table(), TicketResource::getUrl('create', ['project' => $portal->getKey()]));
    }

    public function test_a_ticket_created_in_a_project_or_from_one_of_its_tasks_belongs_to_it(): void
    {
        $this->asClient();
        $portal = $this->project();
        $task = $this->task('T-0001', $this->project('Export comptable'));
        $correspondent = $this->correspondent('tma.project.viewany', 'tma.project.view', 'tma.task.viewany', 'tma.task.view');
        $this->actingAs($correspondent);

        // « Nouveau ticket » de l'onglet Tickets : la demande est rangée dans le projet.
        Livewire::withQueryParams(['project' => $portal->getKey()])->test(CreateTicket::class)
            ->assertSee('Dans le projet « Portail parrain »')
            ->fillForm(['title' => 'Le bouton de don ne répond plus', 'priority' => 'normal'])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertTrue(Ticket::query()->where('title', 'Le bouton de don ne répond plus')->sole()->project->is($portal));

        // Depuis une tâche : le projet de la tâche.
        $fromTask = $this->draft($correspondent, ['task_id' => $task->getKey()]);
        $this->assertTrue($fromTask->project->is($task->project));

        // Le projet d'une autre application n'est pas pris.
        $foreign = Project::create(['title' => 'Ailleurs', 'target_instance_uid' => self::OTHER_UID]);
        $this->assertNull($this->draft($correspondent, ['project_id' => $foreign->getKey()])->project_id);

        // Dans le maître, le projet choisit l'application du ticket.
        $this->asMaster();
        $this->desapp();
        $this->actingAs($this->supportMember('tma.project.viewany', 'tma.project.view'));
        Livewire::withQueryParams(['project' => $portal->ulid])->test(CreateTicket::class)
            ->assertSee('Dans le projet « Portail parrain »')
            ->assertSchemaStateSet(['instance_uid' => self::CLIENT_UID]);
    }

    public function test_the_project_travels_with_the_ticket_and_the_master_keeps_its_own(): void
    {
        $this->asMaster();
        $portal = $this->project();
        $export = $this->project('Export comptable');
        $ticket = $this->ticket('DES-0001', project: $portal);

        $payload = Payload::ticket($ticket);
        $this->assertSame($portal->ulid, $payload['project_ulid']);

        // Le client prend le projet que dit le maître, et le quitte avec lui.
        $this->asClient();
        $ticket->forceDelete();
        $mirrored = Mirror::ticket($payload);
        $this->assertTrue($mirrored->project->is($portal));
        $this->assertNull(Mirror::ticket([...$payload, 'project_ulid' => null, 'version' => 1])->project_id);
        // Une application d'avant les projets des tickets ne l'envoie pas : rien ne change.
        $mirrored->refresh()->forceFill(['project_id' => $portal->getKey()])->save();
        $this->assertSame($portal->getKey(), Mirror::ticket(collect($payload)->except('project_ulid')->put('version', 2)->all())->project_id);

        // Le maître le prend du client à la transmission seulement, puis garde le sien.
        $this->asMaster();
        $mirrored->forceDelete();
        $received = Mirror::ticket($payload);
        $this->assertTrue($received->project->is($portal));
        $this->assertTrue(Mirror::ticket([...$payload, 'project_ulid' => $export->ulid, 'version' => 3])->project->is($portal));
    }

    public function test_by_month_the_tickets_stay_in_the_tma_and_the_project_says_so(): void
    {
        $this->asMaster();
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Europe/Paris'));
        $this->desapp();
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.ticket.viewany', 'tma.task.viewany', 'tma.task.time-report')->create());

        $portal = $this->project('Portail parrain', ['estimate_min_days' => 1, 'estimate_max_days' => 2]);
        $export = $this->project('Export comptable');
        $ticket = $this->ticket('DES-0001', project: $portal);
        $this->time($ticket, 60, now());
        $this->time($this->task('T-0001', $portal), 120, now());
        $this->time($this->task('T-0002', $export), 30, now());

        $widget = Livewire::test(TimeReportWidget::class)
            ->assertSee('Portail parrain <span style="font-weight: 400; color: var(--gray-500);">(hors tickets de TMA)</span>', false)
            ->assertDontSee('Export comptable <span', false)
            // Le ticket est dans la TMA, pas dans le projet.
            ->assertTableColumnStateSet('minutes', 60, 'tma-'.self::CLIENT_UID)
            ->assertTableColumnStateSet('minutes', 120, 'project-'.$portal->getKey())
            ->assertTableColumnStateSet('total', '0,29 j / 1–2 j', 'project-'.$portal->getKey());

        $markdown = $widget->instance()->copyableTable()->markdown();
        $this->assertStringContainsString('**Portail parrain (hors tickets de TMA) · Desapp**', $markdown);
        $this->assertStringContainsString('**Export comptable · Desapp**', $markdown);
    }

    public function test_by_project_the_tma_tickets_come_first_without_months_and_count_in_the_total(): void
    {
        $this->asMaster();
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Europe/Paris'));
        $this->desapp();
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.ticket.viewany', 'tma.task.viewany', 'tma.task.time-report')->create());

        $portal = $this->project('Portail parrain', ['estimate_min_days' => 0.5, 'estimate_max_days' => 1]);
        $first = $this->ticket('DES-0001', project: $portal);
        $second = $this->ticket('DES-0002', project: $portal);
        $this->time($first, 60, Carbon::parse('2026-11-04'));
        $this->time($first, 30, now());
        $this->time($second, 120, now());
        $this->time($this->task('T-0008', $portal), 180, now());
        $this->time($this->task('T-0009', $portal), 60, now());
        // Un ticket hors projet reste à la TMA ; un projet travaillé seulement par ses tickets compte aussi.
        $this->time($this->ticket('DES-0003'), 45, now());
        $support = $this->project('Assistance');
        $this->time($this->ticket('DES-0004', project: $support), 15, now());

        $widget = Livewire::test(TimeReportWidget::class)
            ->set('mode', TimeReportWidget::BY_PROJECT)
            ->assertSee([
                'TMA (<span title="DES-0002 Ticket DES-0002 · 2 h">DES-0002 Ticket DES-0002</span>, <span title="DES-0001 Ticket DES-0001 · 1,5 h">DES-0001 Ticket DES-0001</span>) · <strong>3,5 h</strong><br>Décembre 2026 (<span title="T-0008 Tâche T-0008 · 3 h">T-0008 Tâche T-0008</span>, <span title="T-0009 Tâche T-0009 · 1 h">T-0009 Tâche T-0009</span>) · <strong>4 h</strong>',
                'TMA (<span title="DES-0004 Ticket DES-0004 · 15 min">DES-0004 Ticket DES-0004</span>) · <strong>15 min</strong>',
            ], false)
            ->assertDontSee(['DES-0003', 'hors tickets de TMA'])
            // Tâches et tickets : 7 h 30, au-delà de la fourchette (1 j = 7 h).
            ->assertTableColumnStateSet('minutes', 450, 'project-'.$portal->getKey())
            ->assertTableColumnStateSet('minutes', 15, 'project-'.$support->getKey());
        $this->assertTrue($widget->instance()->projectRows()['project-'.$portal->getKey()]['over']);

        $markdown = $widget->instance()->copyableTable()->markdown();
        $this->assertStringContainsString('TMA (DES-0002 Ticket DES-0002, DES-0001 Ticket DES-0001)', $markdown);
        $this->assertStringContainsString('Décembre 2026 (T-0008 Tâche T-0008, T-0009 Tâche T-0009)', $markdown);
    }

    public function test_by_project_in_the_client_reads_the_ticket_totals_received(): void
    {
        $this->asClient();
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Europe/Paris'));
        $this->actingAs(User::factory()->withPermissions('panels.admin.access', 'tma.task.viewany', 'tma.task.time-report')->create());

        $portal = $this->project();
        $this->task('T-0001', $portal, ['time_total_minutes' => 60, 'time_by_month' => ['2026-12' => 60]]);
        $ticket = $this->draft($this->correspondent(), ['project_id' => $portal->getKey()]);
        $ticket->forceFill(['time_total_minutes' => 90, 'time_by_month' => ['2026-11' => 30, '2026-12' => 60]])->save();

        Livewire::test(TimeReportWidget::class)
            ->set('mode', TimeReportWidget::BY_PROJECT)
            ->assertSee(['TMA (<span title="'.$ticket->number.' Le formulaire de contact ne part plus · 1,5 h">', '<strong>1,5 h</strong><br>Décembre 2026'], false)
            ->assertTableColumnStateSet('minutes', 150, 'project-'.$portal->getKey());
    }
}
