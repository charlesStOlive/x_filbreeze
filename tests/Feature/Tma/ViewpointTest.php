<?php

namespace Tests\Feature\Tma;

use App\Models\User;
use CharlesStOlive\FilamentTma\Filament\Pages\MyDay;
use CharlesStOlive\FilamentTma\Filament\Resources\Instances\InstanceResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Projects\ProjectResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tasks\TaskResource;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Support\Terms;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use CharlesStOlive\FilamentTma\Workflow\Context;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Symfony\Component\Finder\Finder;

/**
 * Le point de vue (`Support\Viewpoint`) : qui regarde, le Support ou un client, sans le confondre avec l'endroit où sont
 * les données. Ici, un client hébergé dans le maître (docs/ESPACE-EXT.md) a le même workflow et les mêmes écrans que dans
 * son application.
 */
class ViewpointTest extends TmaTestCase
{
    protected function tearDown(): void
    {
        Viewpoint::resolveHostedUsing(null);

        parent::tearDown();
    }

    /** Un utilisateur du maître, qui y regarde en client. */
    private function hosted(User $user): User
    {
        Instance::query()->firstOrCreate(['uid' => self::CLIENT_UID], ['name' => 'Client hébergé', 'short_name' => 'CLI', 'url' => 'https://client.test']);
        Viewpoint::resolveHostedUsing(fn (Authenticatable $someone): ?string => $someone->getAuthIdentifier() === $user->getKey() ? self::CLIENT_UID : null);

        return $user;
    }

    public function test_each_installation_keeps_its_own_viewpoint(): void
    {
        $user = $this->supportMember();

        $this->asMaster();
        $this->assertTrue(Viewpoint::isSupport($user));
        $this->assertTrue(Viewpoint::isSupport());
        $this->assertSame(self::MASTER_UID, Viewpoint::instanceUid($user));

        $this->asClient();
        $this->assertTrue(Viewpoint::isClient($user));
        $this->assertTrue(Viewpoint::isClient());
        $this->assertSame(self::CLIENT_UID, Viewpoint::instanceUid($user));
    }

    public function test_a_hosted_user_looks_and_acts_as_their_client_in_the_master(): void
    {
        $this->asMaster();
        $support = $this->supportMember();
        $user = $this->hosted($this->correspondent());

        $this->assertTrue(Viewpoint::isClient($user));
        $this->assertTrue(Viewpoint::serviceDeskAvailable($user));
        $this->assertTrue(Viewpoint::isSupport($support));
        $this->assertSame(self::CLIENT_UID, Actor::forUser($user)->instance_uid);
        $this->assertTrue(Actor::forUser($user)->isUser($user));
        $this->assertFalse(Context::ui($user)->fromMaster);
        $this->assertTrue(Context::ui($support)->fromMaster);

        $this->actingAs($user);
        $this->assertSame('CLI', Terms::client());
        $this->assertNull(Actor::forUser($user)->team());
        $this->assertSame(Terms::support(), Actor::forUser($support)->team());

        // Le planificateur agit pour l'installation, qui que soit connecté.
        $this->assertTrue(Context::scheduler()->fromMaster);
        $this->assertSame(self::MASTER_UID, Context::scheduler()->instanceUid);
    }

    public function test_a_hosted_user_makes_a_request_like_in_their_application(): void
    {
        $this->asMaster();
        $user = $this->hosted($this->correspondent());
        $this->actingAs($user);

        $ticket = $this->draft($user);

        $this->assertSame([self::CLIENT_UID, self::CLIENT_UID], [$ticket->source_instance_uid, $ticket->created_on_instance_uid]);
        $this->assertTrue($ticket->requester->isUser($user));
        $this->assertTrue($this->workflow()->mayEditDemand($ticket, Context::current()));
        $this->assertTrue($this->workflow()->allows($ticket, 'transmit', Context::current()));
        $this->assertFalse($this->workflow()->allows($ticket, 'publish', Context::current()));
    }

    /** Même avec tous les droits du module, le point de vue du client n'ouvre rien de ce qui est au Support. */
    public function test_a_hosted_user_never_gets_what_belongs_to_the_support(): void
    {
        $this->asMaster();
        $user = $this->hosted(User::factory()->withPermissions('panels.admin.access', 'tma.*')->create());
        $ticket = $this->serviceDeskTicket('submitted');
        $this->actingAs($user);

        foreach (['take-over', 'request-answer', 'submit-for-validation', 'publish'] as $move) {
            if (array_key_exists($move, $this->workflow()->available($ticket, Context::current()))) {
                $this->fail("Passage du Support ouvert à un client : {$move}");
            }
        }

        $this->assertFalse(InstanceResource::canAccess());
        $this->assertFalse(MyDay::canAccess());
        $this->assertFalse(TaskResource::canCreate());
        $this->assertFalse(ProjectResource::canCreate());
        $this->assertTrue(TicketResource::showsOwnRequestsFirst());

        $this->expectException(AuthorizationException::class);
        $this->workflow()->createForClient(Instance::forUid(self::CLIENT_UID), ['id' => '7', 'name' => 'Ada'], ['title' => 'Non'], Context::current());
    }

    /**
     * Un écran demande qui regarde (`Viewpoint`), pas où sont les données (`Tma`). Les seules exceptions lisent des données
     * rangées autrement dans le maître, ou les lui envoient : en ajouter une se décide, ici.
     */
    public function test_the_screens_ask_who_is_looking(): void
    {
        $package = base_path('vendor/charlesstolive/filament-tma');
        $found = [];

        foreach (Finder::create()->files()->in([$package.'/src/Filament', $package.'/resources/views'])->name('*.php') as $file) {
            if (($count = preg_match_all('/Tma::is(Master|Client)\(/', $file->getContents())) > 0) {
                $found[$file->getFilename()] = $count;
            }
        }

        ksort($found);
        $this->assertSame([
            'EditTicket.php' => 1,
            'NotificationActions.php' => 1,
            'TicketCandidatesTable.php' => 1,
            'TicketResource.php' => 1,
            'TimeReportWidget.php' => 3,
        ], $found);
    }
}
