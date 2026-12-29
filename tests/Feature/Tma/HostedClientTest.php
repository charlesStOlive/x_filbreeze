<?php

namespace Tests\Feature\Tma;

use App\Livewire\KnowledgeBaseModals;
use App\Models\User;
use CharlesStOlive\FilamentPermissionManager\Support\IsolatedPanels;
use CharlesStOlive\FilamentPermissionManager\Support\SuperAdmin;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Filament\Resources\Instances\InstanceResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Instances\Pages\CreateInstance;
use CharlesStOlive\FilamentTma\Filament\Resources\Instances\Pages\EditInstance;
use CharlesStOlive\FilamentTma\Filament\Resources\Instances\RelationManagers\AgentsRelationManager;
use CharlesStOlive\FilamentTma\Filament\Resources\Instances\RelationManagers\HostedUsersRelationManager;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\ProjectResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tasks\TaskResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ListTickets;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\HostedUser;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Project;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Notifications\HostedInvitation;
use CharlesStOlive\FilamentTma\Support\Addressables;
use CharlesStOlive\FilamentTma\Support\Help;
use CharlesStOlive\FilamentTma\Support\HostedAccounts;
use CharlesStOlive\FilamentTma\Support\HostedPanel;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use CharlesStOlive\FilamentTma\Sync\RemoteUsers;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\Recipients;
use CharlesStOlive\FilamentTma\Workflow\TaskWorkflow;
use CharlesStOlive\FilamentTma\Workflow\Timeline;
use CharlesStOlive\FilamentTma\Workflow\TimeLog;
use Filament\Facades\Filament;
use Guava\FilamentKnowledgeBase\Facades\KnowledgeBase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Les clients hébergés dans le maître et leur espace /ext (docs/ESPACE-EXT.md de filament-tma) : le client y fait ce qu'il
 * ferait dans une application à lui, n'atteint rien d'un autre, et n'en sort pas.
 */
class HostedClientTest extends TmaTestCase
{
    private Instance $abc;

    private Instance $xyz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asMaster();
        Http::preventStrayRequests();
        Notification::fake();
        $this->abc = $this->client('ABC');
        $this->xyz = $this->client('XYZ');
    }

    private function client(string $prefix): Instance
    {
        return Instance::query()->create(['uid' => str_pad('01JHOSTED'.$prefix, 26, '0'), 'name' => "Client {$prefix}", 'short_name' => $prefix, 'is_hosted' => true, 'ticket_prefix' => $prefix]);
    }

    private function person(Instance $client, string $name = 'Ada'): User
    {
        return HostedAccounts::create($client, $name, strtolower($name.'.'.$client->ticket_prefix).'@client.test')->user->fresh();
    }

    /** Un membre du Support, seul destinataire par défaut. */
    private function support(string ...$more): User
    {
        $user = $this->supportMember('tma.ticket.time', 'tma.instance.*', 'tma.project.*', 'tma.task.*', ...$more);
        config(['filament-tma.recipients.support_defaults' => [$user->email]]);

        return $user;
    }

    private function superAdmin(): User
    {
        $role = Role::findOrCreate(SuperAdmin::role(), 'web');
        $role->syncPermissions(collect([...IsolatedPanels::permissions('ext'), 'panels.admin.access', 'tma.instance.viewany', 'tma.instance.edit', 'tma.ticket.handle', 'tma.ticket.force-close'])
            ->map(fn (string $name) => Permission::findOrCreate($name, 'web')));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return tap(User::factory()->create(['has_email_authentication' => true]))->assignRole($role)->fresh();
    }

    private function inExt(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('ext'));
    }

    private function inAdmin(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function transmitted(User $user, string $title = 'Une demande'): Ticket
    {
        $this->inExt($user);
        $ticket = $this->draft($user, ['title' => $title]);
        $this->workflow()->run($ticket, 'transmit', [], Context::ui($user));

        return $ticket->refresh();
    }

    /** Une demande du début à la fin : les mêmes passages et les mêmes états que dans une application cliente. */
    public function test_a_request_goes_from_draft_to_closed_without_leaving_the_master(): void
    {
        $support = $this->support();
        $ada = $this->person($this->abc);

        $ticket = $this->transmitted($ada);
        $this->assertSame('ABC-0001', $ticket->number);
        $this->assertSame('submitted', $ticket->state::getMorphClass());
        $this->assertTrue($ticket->assignee->isUser($support), 'Le seul membre du Support par défaut est le contact.');
        $this->assertEqualsCanonicalizing([$ada->id, $support->id], $ticket->recipients()->with('actor')->get()->pluck('actor.user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('local', $ticket->sync_status->value);

        $this->inAdmin($support);
        $this->workflow()->run($ticket, 'request-answer', ['question' => 'Quel navigateur ?'], Context::ui($support));
        $this->assertSame('awaiting_requester', $ticket->refresh()->state::getMorphClass());

        $this->inExt($ada);
        $this->assertSame([$ticket->id], Ticket::query()->awaiting($ada)->pluck('id')->all());
        $this->workflow()->run($ticket, 'answer', ['answer' => 'Firefox'], Context::ui($ada));
        $this->assertSame('in_progress', $ticket->refresh()->state::getMorphClass());

        $this->inAdmin($support);
        $this->workflow()->run($ticket, 'submit-for-validation', ['message' => 'Corrigé'], Context::ui($support));

        $this->inExt($ada);
        $this->workflow()->run($ticket->refresh(), 'validate', [], Context::ui($ada));
        $this->assertSame('closed', $ticket->refresh()->state::getMorphClass());
        $this->assertSame(['abc', 'maître'], $ticket->transitions()->pluck('origin_instance_uid')->unique()
            ->map(fn (string $uid): string => $uid === self::MASTER_UID ? 'maître' : 'abc')->sort()->values()->all());
        Http::assertNothingSent();
    }

    /** Parité : à chaque état, le demandeur a les mêmes passages dans son application et ici. */
    public function test_the_requester_has_the_same_moves_as_in_a_client_application(): void
    {
        $ada = $this->person($this->abc);
        $moves = function (User $user, string $uid): array {
            $actor = Actor::forUser($user);
            $found = [];

            foreach (['draft', 'submitted', 'in_progress', 'awaiting_requester', 'pending_validation', 'paused', 'closed'] as $state) {
                $ticket = Ticket::query()->create(['title' => $state, 'number' => "{$uid}-{$state}", 'source_instance_uid' => $uid, 'created_on_instance_uid' => $uid,
                    'requester_actor_id' => $actor->getKey(), 'created_by_actor_id' => $actor->getKey(), 'state' => $state]);
                $found[$state] = [
                    'moves' => array_keys($this->workflow()->available($ticket, Context::ui($user))),
                    'demand' => $this->workflow()->mayEditDemand($ticket, Context::ui($user)),
                    'qualify' => $this->workflow()->mayQualify($ticket, Context::ui($user)),
                    'note' => app(Timeline::class)->canAdd($ticket, EntryType::Note, Context::ui($user)),
                    'remind' => app(Timeline::class)->canAdd($ticket, EntryType::Comment, Context::ui($user), reminder: true),
                    'time' => app(TimeLog::class)->canLog($ticket, Context::ui($user)),
                ];
            }

            return $found;
        };

        $this->inExt($ada);
        $hosted = $moves($ada, $this->abc->uid);

        $this->asClient();
        config(['filament-tma.master.url' => 'https://maitre.test']);
        $user = $this->correspondent();
        $this->inAdmin($user);

        $this->assertSame($moves($user, self::CLIENT_UID), $hosted);
        $this->assertContains('transmit', $hosted['draft']['moves']);
    }

    /** Listes, adresses directes, fichiers, écritures : rien d'un autre client, ni du Support. */
    public function test_a_client_reaches_nothing_of_another_one(): void
    {
        $support = $this->support();
        $ada = $this->person($this->abc);
        $bob = $this->person($this->xyz, 'Bob');
        $theirs = $this->transmitted($bob, 'Secret XYZ');
        $media = $theirs->addMedia(UploadedFile::fake()->image('plan.png'))->toMediaCollection(Ticket::ATTACHMENTS_COLLECTION);

        $this->inAdmin($support);
        $project = Project::query()->create(['title' => 'Projet XYZ', 'target_instance_uid' => $this->xyz->uid]);
        $task = app(TaskWorkflow::class)->create(['title' => 'Tâche XYZ', 'project_id' => $project->id], Context::ui($support));
        app(TaskWorkflow::class)->run($task, 'publish', [], Context::ui($support));
        app(TimeLog::class)->add($theirs, 60, null, Context::ui($support));
        app(Timeline::class)->add($theirs, EntryType::Note, 'Note XYZ', Context::ui($support));
        $mine = $this->transmitted($ada, 'À moi');

        $this->inExt($ada);
        $this->assertSame([$mine->id], Ticket::query()->pluck('id')->all());
        $this->assertSame([0, 0, 0, 0], [Project::query()->count(), ProjectTask::query()->count(), TimeEntry::query()->count(), Entry::query()->count()]);
        $this->assertSame(['ABC'], Instance::query()->pluck('short_name')->all());
        $this->assertNull(Ticket::query()->find($theirs->id));

        Livewire::test(ListTickets::class)->set('activeTab', 'all')->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);

        $this->withSession([]);
        $this->get(TicketResource::getUrl('view', ['record' => $mine], panel: 'ext'))->assertOk();
        $this->get(TicketResource::getUrl('view', ['record' => $theirs->id], panel: 'ext'))->assertNotFound();
        $this->get(TicketResource::getUrl('view', ['record' => $theirs->ulid], panel: 'ext'))->assertNotFound();
        $this->get(ProjectResource::getUrl('view', ['record' => $project->id], panel: 'ext'))->assertNotFound();
        $this->get(TaskResource::getUrl('view', ['record' => $task->id], panel: 'ext'))->assertNotFound();
        $this->get(route('filament-tma.media', $media))->assertNotFound();

        // Un ticket gardé d'avant (une requête fabriquée) ne s'écrit pas davantage.
        $this->expectException(AuthorizationException::class);
        $theirs->update(['title' => 'Pris']);
    }

    public function test_drafts_stay_on_the_side_that_writes_them(): void
    {
        $support = $this->support();
        $ada = $this->person($this->abc);

        $this->inExt($ada);
        $draft = $this->draft($ada);
        $this->assertTrue($draft->authorityIsHere());

        $this->inAdmin($support);
        $this->assertNull(Ticket::query()->find($draft->id), 'Le Support ne voit pas la demande avant sa transmission.');
        $prepared = $this->workflow()->createForClient($this->abc, RemoteUsers::for($this->abc)[0], ['title' => 'Préparé'], Context::ui($support));
        $task = app(TaskWorkflow::class)->create(['title' => 'Plus tard', 'target_instance_uid' => $this->abc->uid], Context::ui($support));
        $this->assertSame('FIL-0001', $prepared->number);
        $this->assertTrue($prepared->requester->isUser($ada));

        $this->inExt($ada);
        $this->assertSame([$draft->id], Ticket::query()->pluck('id')->all());
        $this->assertSame(0, ProjectTask::query()->count());

        $this->inAdmin($support);
        $this->workflow()->run($prepared, 'publish', [], Context::ui($support));
        app(TaskWorkflow::class)->run($task, 'publish', [], Context::ui($support));

        $this->inExt($ada);
        $this->assertEqualsCanonicalizing([$draft->id, $prepared->id], Ticket::query()->pluck('id')->all());
        $this->assertSame([$task->id], ProjectTask::query()->pluck('id')->all());
    }

    /** Un compteur par client, que les brouillons cachés ne font pas mentir. */
    public function test_each_client_has_its_own_numbers(): void
    {
        $support = $this->support();
        [$ada, $bob] = [$this->person($this->abc), $this->person($this->xyz, 'Bob')];

        $this->inExt($ada);
        $this->assertSame('ABC-0001', $this->draft($ada)->number);
        $this->inExt($bob);
        $this->assertSame('XYZ-0001', $this->draft($bob)->number);
        $this->inExt($ada);
        $this->assertSame('ABC-0002', $this->draft($ada)->number);

        $this->inAdmin($support);
        $this->assertSame('FIL-0001', $this->workflow()->createForClient($this->abc, RemoteUsers::for($this->abc)[0], ['title' => 'Un'], Context::ui($support))->number);
    }

    public function test_a_client_names_only_their_people_and_never_removes_the_support(): void
    {
        $support = $this->support();
        $ada = $this->person($this->abc);
        $eve = $this->person($this->abc, 'Eve');
        $bob = $this->person($this->xyz, 'Bob');
        $ticket = $this->transmitted($ada);

        $keys = array_keys(array_merge(...array_values(Addressables::options($this->abc->uid, $ticket))));
        $this->assertEqualsCanonicalizing(['m:'.$support->id, 'u:'.$ada->id, 'u:'.$eve->id], $keys);

        // Des clés fabriquées : une personne d'un autre client, un compte interne.
        app(Recipients::class)->update($ticket, ['u:'.$eve->id, 'u:'.$bob->id, 'u:'.$support->id, 'm:'.$bob->id], [], Context::ui($ada));

        $this->assertEqualsCanonicalizing([$ada->id, $eve->id, $support->id],
            $ticket->recipients()->with('actor')->get()->pluck('actor.user_id')->map(fn ($id) => (int) $id)->all());
    }

    /** Le total du temps se voit, comme dans une application cliente ; une note privée du Support, et son fichier, non. */
    public function test_a_client_sees_totals_and_no_private_note(): void
    {
        $support = $this->support();
        $ada = $this->person($this->abc);
        $ticket = $this->transmitted($ada);

        $this->inAdmin($support);
        app(TimeLog::class)->add($ticket, 90, null, Context::ui($support));
        $note = app(Timeline::class)->add($ticket, EntryType::Note, 'Entre nous', Context::ui($support), private: true);
        $media = $note->addMedia(UploadedFile::fake()->image('devis.png'))->toMediaCollection(Entry::ATTACHMENTS_COLLECTION);

        $this->inExt($ada);
        $row = TicketResource::withTimeSpent(Ticket::query())->first();
        $this->assertSame(90, (int) $row->getAttribute(TicketResource::TIME_SPENT));
        $this->get(TicketResource::getUrl('view', ['record' => $ticket], panel: 'ext'))->assertOk()->assertDontSee('Entre nous');
        $this->get(route('filament-tma.media', $media))->assertForbidden();
    }

    public function test_accounts_stay_apart_from_the_administration(): void
    {
        $support = $this->support();
        $ada = $this->person($this->abc);
        [$admin, $ext, $help] = array_map(Filament::getPanel(...), ['admin', 'ext', 'knowledge-base']);

        $this->assertSame([false, true, false], [$ada->canAccessPanel($admin), $ada->canAccessPanel($ext), $ada->canAccessPanel($help)]);
        $this->assertFalse($support->canAccessPanel($ext));
        $this->assertTrue($ada->hasEmailAuthentication());

        // Fermé, ou client inactif : plus d'entrée, et plus rien à lire même avec une session ouverte.
        HostedUser::query()->where('user_id', $ada->id)->first()->update(['disabled_at' => now()]);
        $this->assertFalse($ada->canAccessPanel($ext));
        $this->assertFalse(Viewpoint::isSupport($ada));
        $this->actingAs($ada);
        $this->assertSame(0, Instance::query()->count());

        // Le rôle des clients donné à la main, sans client : rien non plus, et surtout pas le point de vue du Support.
        $lost = tap(User::factory()->create())->assignRole('Client EXT')->fresh();
        $this->assertFalse($lost->canAccessPanel($ext));
        $this->actingAs($lost);
        $this->assertFalse(Viewpoint::isSupport());
        $this->assertSame(0, Instance::query()->count());
        $this->assertFalse(Actor::forUser($lost)->exists);
    }

    public function test_the_role_of_the_clients_has_exactly_the_rights_of_the_panel(): void
    {
        $role = Role::findByName('Client EXT', 'web');

        $this->assertSame('ext', $role->getAttribute('panel'));
        $this->assertEqualsCanonicalizing(IsolatedPanels::permissions('ext'), $role->permissions->pluck('name')->all());
    }

    public function test_accounts_are_created_on_the_record_of_the_client(): void
    {
        $support = $this->support();
        $this->inAdmin($support);
        $this->assertTrue(HostedUsersRelationManager::canViewForRecord($this->abc, EditInstance::class));
        $this->assertFalse(AgentsRelationManager::canViewForRecord($this->abc, EditInstance::class));

        $manager = Livewire::test(HostedUsersRelationManager::class, ['ownerRecord' => $this->abc, 'pageClass' => EditInstance::class]);
        $manager->callTableAction('addUser', data: ['name' => 'Ada', 'email' => 'ada@client.test'])->assertHasNoTableActionErrors();
        $ada = User::query()->where('email', 'ada@client.test')->sole();
        $this->assertSame($this->abc->uid, Viewpoint::hostedUid($ada));
        $this->assertSame(['Client EXT'], $ada->getRoleNames()->all());

        // Son invitation est partie avec le compte : en français, vers son panel, avec un lien qui sert vraiment.
        Notification::assertSentTo($ada, HostedInvitation::class, function (HostedInvitation $invitation) use ($ada): bool {
            $html = (string) $invitation->toMail($ada)->render();
            $this->assertStringContainsString('Bienvenue Ada', $html);
            $this->assertStringContainsString('ABC', $html);
            $this->assertStringContainsString('/ext/password-reset/reset', $html);
            $this->assertStringNotContainsString('/admin', $html);

            return true;
        });
        $manager->callTableAction('addUser', data: ['name' => 'Bob', 'email' => 'bob@client.test', 'invite' => false]);
        $bob = User::query()->where('email', 'bob@client.test')->sole();
        Notification::assertNotSentTo($bob, HostedInvitation::class);
        $this->assertTrue(HostedAccounts::invite($bob));
        $this->assertFalse(HostedAccounts::invite($bob), 'Pas deux invitations de suite.');

        // Une adresse déjà prise, celle d'un compte interne par exemple, n'est jamais rattachée.
        $manager->callTableAction('addUser', data: ['name' => 'Moi', 'email' => $support->email]);
        $this->assertNull(Viewpoint::hostedUid($support));
        $this->assertSame(2, HostedUser::query()->count());
    }

    public function test_a_hosted_client_is_created_with_a_prefix_and_no_service_account(): void
    {
        $this->inAdmin($this->support());

        Livewire::test(CreateInstance::class)
            ->fillForm(['is_hosted' => 1, 'name' => 'Nouveau', 'ticket_prefix' => 'abc'])->call('create')->assertHasFormErrors(['ticket_prefix'])
            ->fillForm(['ticket_prefix' => 'fil'])->call('create')->assertHasFormErrors(['ticket_prefix'])
            ->fillForm(['ticket_prefix' => 'nou'])->call('create')->assertHasNoFormErrors();

        $client = Instance::query()->where('name', 'Nouveau')->sole();
        $this->assertTrue($client->is_hosted);
        $this->assertSame(['NOU', null, null], [$client->ticket_prefix, $client->url, $client->api_user_id]);

        Livewire::test(CreateInstance::class)->fillForm(['is_hosted' => 0, 'name' => 'Appli'])->call('create')->assertHasFormErrors(['url']);
    }

    /** Un administrateur du Support regarde l'espace d'un client : ce que voit le client, sans rien pouvoir y écrire. */
    public function test_an_administrator_looks_at_a_client_without_writing(): void
    {
        $this->support();
        $ada = $this->person($this->abc);
        $ticket = $this->transmitted($ada);
        $theirs = $this->transmitted($this->person($this->xyz, 'Bob'));
        $admin = $this->superAdmin();

        $this->inExt($admin);
        $this->assertSame(0, Ticket::query()->count(), 'Sans client choisi, rien.');

        $this->post(route('filament-tma.hosted.observe'), ['client' => $this->abc->uid])->assertRedirect(HostedPanel::url());
        Filament::setCurrentPanel(Filament::getPanel('ext'));
        $this->assertSame([$ticket->id], Ticket::query()->pluck('id')->all());
        $this->assertFalse(TicketResource::canCreate());
        $this->assertSame([], $this->workflow()->available($ticket, Context::current()));
        $this->assertFalse(app(Timeline::class)->canAdd($ticket, EntryType::Note, Context::current()));
        $this->assertSame(0, Actor::query()->where('user_id', $admin->id)->count(), 'Il ne devient pas une personne du client.');
        $this->get(HostedPanel::url())->assertOk()->assertSee('Client ABC');
        $this->get(TicketResource::getUrl('view', ['record' => $ticket], panel: 'ext'))->assertOk();
        $this->get(TicketResource::getUrl('view', ['record' => $theirs], panel: 'ext'))->assertNotFound();

        try {
            Filament::setCurrentPanel(Filament::getPanel('ext'));
            $ticket->update(['title' => 'Changé']);
            $this->fail('Une écriture est passée.');
        } catch (AuthorizationException) {
            $this->assertSame('Une demande', $ticket->fresh()->title);
        }

        // Dans l'administration, il est de nouveau le Support.
        $this->inAdmin($admin);
        $this->assertSame(2, Ticket::query()->count());
        $this->assertTrue(Viewpoint::mayWrite());
    }

    public function test_a_client_cannot_choose_whose_area_to_look_at(): void
    {
        $this->inExt($this->person($this->abc));

        $this->post(route('filament-tma.hosted.observe'), ['client' => $this->xyz->uid])->assertForbidden();
        $this->assertFalse(InstanceResource::canAccess());
    }

    /** Hors du panel, la session d'un client n'ouvre rien ; et on n'entre pas en évitant la double authentification. */
    public function test_a_client_session_opens_nothing_outside_the_panel(): void
    {
        $ada = $this->person($this->abc);
        $ada->forceFill(['password' => 'secret-secret'])->save();

        $this->post('/login', ['email' => $ada->email, 'password' => 'secret-secret'])->assertNotFound();
        $this->assertGuest();
        $this->get('/tma/media/1')->assertRedirect(route('filament.admin.auth.login'));

        $this->actingAs($ada);
        $this->get('/tt/pdf/company/base/1')->assertForbidden();
        $this->get('/admin')->assertForbidden();
        $this->get('/aide')->assertForbidden();
    }

    /** Ce que le panel enregistre se décide ici : un écran de l'administration n'y arrive pas par accident. */
    public function test_the_help_of_a_client_stops_at_what_concerns_them(): void
    {
        foreach (Help::CLIENT_PAGES as $page) {
            $this->assertNotNull(KnowledgeBase::documentable($page, 'knowledge-base'), $page);
        }

        $ada = $this->person($this->abc);
        $this->inExt($ada);
        $this->assertNotContains('tma.taches.publication', TaskResource::getDocumentation());
        $this->assertTrue(Help::action('tma.demarrer.jetons', 'Jetons')->isHidden());
        $this->assertFalse(Help::action('tma.tickets.pause', 'Pause')->isHidden());

        // Une page demandée à la main, par un lien ou par un appel fabriqué.
        Livewire::test(KnowledgeBaseModals::class)
            ->call('showDocumentation', 'permissions.roles')->assertSet('documentable', null)->assertNotified(__('ext.help_unavailable'))
            ->call('showDocumentation', 'tma.demarrer')->assertSet('documentable', null)
            ->call('showDocumentation', 'tma.tickets')->assertSee('Les tickets');
        $this->actingAs($ada)->get('/aide')->assertForbidden();

        $this->inAdmin($this->support());
        $this->assertContains('tma.taches.publication', TaskResource::getDocumentation());
        $this->assertFalse(Help::action('tma.demarrer.jetons', 'Jetons')->isHidden());
    }

    public function test_the_page_of_a_client_shows_its_help_menu(): void
    {
        $ada = $this->person($this->abc);

        $this->actingAs($ada)->get(TicketResource::getUrl('index', panel: 'ext'))->assertOk()
            ->assertSee('Qui doit agir')->assertDontSee('/aide');
    }

    public function test_the_panel_only_has_the_screens_of_a_client(): void
    {
        $panel = Filament::getPanel('ext');

        $this->assertEqualsCanonicalizing([TicketResource::class, ProjectResource::class, TaskResource::class], array_values($panel->getResources()));
        $this->assertSame(['Dashboard'], array_values(array_unique(array_map(class_basename(...), $panel->getPages()))));
        $this->assertTrue($panel->isMultiFactorAuthenticationRequired());
    }
}
