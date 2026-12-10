<?php

namespace Tests\Feature\Tma;

use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ListTickets;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\Pages\ViewTicket;
use CharlesStOlive\FilamentTma\Filament\Resources\Tickets\TicketResource;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Support\ClientLinks;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Le lien d'un ticket chez le client : le Support le copie (ou l'ouvre) depuis sa fiche ou sa liste, pour le donner au
 * client ; l'application cliente ouvre la fiche par l'ulid du ticket, qu'elle ne connaît pas sous le même id.
 */
class ClientLinksTest extends TmaTestCase
{
    public function test_the_support_copies_the_link_of_a_ticket_at_the_client(): void
    {
        $this->asMaster();
        $desapp = Instance::create(['uid' => self::CLIENT_UID, 'name' => 'Desapp', 'short_name' => 'EDM', 'url' => 'http://desapp.test/', 'token' => 'jeton']);
        $ticket = $this->serviceDeskTicket();
        $this->actingAs($this->supportMember());

        // Sans adresse du panneau : l'adresse de l'application suivie de /admin ; avec, celle-là.
        $this->assertSame('http://desapp.test/admin/tma/tickets/'.$ticket->ulid, ClientLinks::ticket($ticket));
        $desapp->update(['panel_url' => 'http://localhost:8090/admin/']);
        $url = 'http://localhost:8090/admin/tma/tickets/'.$ticket->ulid;
        $this->assertSame($url, ClientLinks::ticket($ticket->fresh()));

        // Sur la fiche : le bouton copie le lien sans appel au serveur (il est dans la page) ; le menu l'ouvre chez EDM.
        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->assertActionVisible('copyClientLink')
            ->assertSee('Copier le lien chez EDM')
            ->assertActionHasUrl('openAtClient', $url)
            ->assertActionShouldOpenUrlInNewTab('openAtClient');
        $copy = TicketResource::copyClientLinkAction()->record($ticket->fresh());
        $this->assertStringContainsString(str_replace('/', '\/', $url), (string) $copy->getAlpineClickHandler());
        $this->assertStringContainsString('Lien chez EDM copi', (string) $copy->getAlpineClickHandler());

        // Dans la liste aussi.
        Livewire::test(ListTickets::class)->assertActionVisible(TestAction::make('copyClientLink')->table($ticket));

        // Un brouillon n'est pas encore chez le client : pas de lien.
        $draft = Ticket::create([
            'title' => 'Mentions légales', 'source_instance_uid' => self::CLIENT_UID, 'requester_actor_id' => $this->clientActor()->getKey(),
            'created_by_actor_id' => $this->clientActor()->getKey(), 'state' => 'draft',
        ]);
        $this->assertNull(ClientLinks::ticket($draft));
        Livewire::test(ViewTicket::class, ['record' => $draft->getKey()])
            ->assertActionHidden('copyClientLink')
            ->assertActionHidden('openAtClient');
    }

    public function test_the_client_opens_a_ticket_by_its_ulid(): void
    {
        $this->asClient();
        $correspondent = $this->correspondent();
        $ticket = $this->draft($correspondent);
        $this->actingAs($correspondent);

        // Par l'ulid (le lien du Support), en minuscules ou en majuscules, et toujours par l'id d'ici.
        $this->get(TicketResource::getUrl('view', ['record' => $ticket->ulid]))->assertOk()->assertSee($ticket->number);
        $this->get(TicketResource::getUrl('view', ['record' => strtoupper($ticket->ulid)]))->assertOk();
        $this->get(TicketResource::getUrl('view', ['record' => $ticket->getKey()]))->assertOk();
        $this->get(TicketResource::getUrl('view', ['record' => strtolower((string) Str::ulid())]))->assertNotFound();

        // Pas de lien vers soi-même chez le client.
        Livewire::test(ViewTicket::class, ['record' => $ticket->ulid])
            ->assertSee($ticket->number)
            ->assertActionHidden('copyClientLink');
    }
}
