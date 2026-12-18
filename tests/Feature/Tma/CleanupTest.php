<?php

namespace Tests\Feature\Tma;

use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Events\CleanupFinished;
use CharlesStOlive\FilamentTma\Models\Entry;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Models\TimeEntry;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\Timeline;
use CharlesStOlive\FilamentTma\Workflow\TimeLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** Le nettoyage (CDC §18), lot 3. */
class CleanupTest extends TmaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->asMaster();
        Http::fake();
    }

    public function test_cleanup_removes_what_is_old_and_keeps_what_is_invoiced(): void
    {
        Event::fake([CleanupFinished::class]);
        Storage::fake('local');
        $agent = $this->agent();

        // Un ticket supprimé il y a longtemps, avec une entrée et un fichier.
        $old = $this->serviceDeskTicket('in_progress', 'DES-0001');
        $entry = app(Timeline::class)->add($old, EntryType::Note, '<p>Journal</p>', Context::ui($agent));
        $entry->addMedia(UploadedFile::fake()->createWithContent('log.txt', "Erreur 500 à 10h02\n"))->toMediaCollection('attachments');
        app(TimeLog::class)->add($old, 30, null, Context::ui($agent));
        $old->delete();

        // Un autre, supprimé aussi, mais dont le temps a été facturé : on le garde.
        $invoiced = $this->serviceDeskTicket('in_progress', 'DES-0002');
        $time = app(TimeLog::class)->add($invoiced, 60, null, Context::ui($agent));
        $time->forceFill(['invoice_type' => 'invoice', 'invoice_id' => 3])->save();
        $invoiced->delete();

        // Un fichier envoyé par un formulaire et jamais rattaché.
        Storage::disk('local')->put('tma-uploads/abandon.png', 'x');

        $this->travel(100)->days();
        Storage::disk('local')->put('tma-uploads/recent.png', 'x');
        // L'horloge des tests avance, pas celle du disque : on date les fichiers à la main.
        touch(Storage::disk('local')->path('tma-uploads/recent.png'), now()->getTimestamp());
        touch(Storage::disk('local')->path('tma-uploads/abandon.png'), now()->subDays(3)->getTimestamp());

        $this->artisan('tma:cleanup', ['--dry-run' => true])->expectsOutputToContain('Simulation')->assertSuccessful();
        $this->assertSame(2, Ticket::withTrashed()->count());

        $this->artisan('tma:cleanup')->assertSuccessful();

        $this->assertSame(['DES-0002'], Ticket::withTrashed()->pluck('number')->all());
        $this->assertSame(0, Entry::withTrashed()->count());
        $this->assertSame(1, TimeEntry::withTrashed()->count());
        Storage::disk('local')->assertMissing('tma-uploads/abandon.png');
        Storage::disk('local')->assertExists('tma-uploads/recent.png');
        Event::assertDispatched(CleanupFinished::class, fn ($e) => ! $e->dryRun && $e->report['tickets'] === 1 && $e->report['protected'] === 1);
    }
}
