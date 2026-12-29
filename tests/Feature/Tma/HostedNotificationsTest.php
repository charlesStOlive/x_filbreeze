<?php

namespace Tests\Feature\Tma;

use App\Models\User;
use CharlesStOlive\FilamentTma\Enums\EntryType;
use CharlesStOlive\FilamentTma\Enums\NoticeEvent;
use CharlesStOlive\FilamentTma\Events\TaskUpdated;
use CharlesStOlive\FilamentTma\Models\Actor;
use CharlesStOlive\FilamentTma\Models\HostedUser;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Models\Notice;
use CharlesStOlive\FilamentTma\Models\ProjectTask;
use CharlesStOlive\FilamentTma\Models\Ticket;
use CharlesStOlive\FilamentTma\Notifications\DailyDigest;
use CharlesStOlive\FilamentTma\Notifications\NoticeNotification;
use CharlesStOlive\FilamentTma\Notifications\WeeklyDigest;
use CharlesStOlive\FilamentTma\Support\Addressables;
use CharlesStOlive\FilamentTma\Support\DigestSender;
use CharlesStOlive\FilamentTma\Support\HostedAccounts;
use CharlesStOlive\FilamentTma\Support\HostedClients;
use CharlesStOlive\FilamentTma\Support\Notifier;
use CharlesStOlive\FilamentTma\Support\StaleReminders;
use CharlesStOlive\FilamentTma\Support\Viewpoint;
use CharlesStOlive\FilamentTma\Workflow\Context;
use CharlesStOlive\FilamentTma\Workflow\Questions;
use CharlesStOlive\FilamentTma\Workflow\Recipients;
use CharlesStOlive\FilamentTma\Workflow\TaskWorkflow;
use CharlesStOlive\FilamentTma\Workflow\Timeline;
use CharlesStOlive\FilamentTma\Workflow\TimeLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/**
 * Les notifications d'un client hébergé (docs/ESPACE-EXT.md de filament-tma) : ses personnes et le Support ont leur compte
 * dans la même application ; chacun est prévenu comme il le serait dans la sienne, avec ses mots.
 */
class HostedNotificationsTest extends TmaTestCase
{
    private Instance $abc;

    private User $ada;

    private User $support;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asMaster();
        Http::preventStrayRequests();
        Notification::fake();
        $this->abc = Instance::query()->create(['uid' => '01JHOSTEDABC00000000000000', 'name' => 'Client ABC', 'short_name' => 'ABC', 'is_hosted' => true, 'ticket_prefix' => 'ABC']);
        $this->ada = $this->person('Ada');
        $this->support = $this->supportMember('tma.ticket.time', 'tma.task.*', 'tma.project.*');
        $this->support->forceFill(['name' => 'Charles'])->save();
        config(['filament-tma.recipients.support_defaults' => [$this->support->email]]);
    }

    private function person(string $name): User
    {
        return HostedAccounts::create($this->abc, $name, strtolower($name).'@client.test')->user->fresh();
    }

    /** Une demande transmise par Ada. */
    private function transmitted(): Ticket
    {
        $this->actingAs($this->ada);
        $ticket = $this->draft($this->ada);
        $this->workflow()->run($ticket, 'transmit', [], Context::ui($this->ada));

        return $ticket->refresh();
    }

    /** Une tâche publiée chez ABC, suivie par ces personnes. */
    private function task(User ...$people): ProjectTask
    {
        $this->actingAs($this->support);
        $context = Context::ui($this->support);
        $task = app(TaskWorkflow::class)->create(['title' => 'Nouvel export', 'target_instance_uid' => $this->abc->uid], $context);

        foreach ($people as $user) {
            app(Recipients::class)->add($task, Viewpoint::as($user, fn (): Actor => Actor::forUser($user)));
        }

        app(TaskWorkflow::class)->run($task, 'publish', [], $context);

        return $task->refresh();
    }

    /** @return array<int, string> ce qu'une personne a appris, du plus ancien au plus récent */
    private function lines(User $user): array
    {
        return Notice::query()->for($user)->orderBy('id')->get()->map(fn (Notice $notice): string => $notice->data['line'])->all();
    }

    private function last(User $user): Notice
    {
        return Notice::query()->for($user)->latest('id')->firstOrFail();
    }

    public function test_each_side_hears_the_other_in_its_own_words(): void
    {
        $ticket = $this->transmitted();

        $this->assertSame([], $this->lines($this->ada), 'On n’apprend pas ce qu’on fait soi-même.');
        $this->assertStringContainsString('Ada (ABC)', $this->last($this->support)->data['line']);
        $this->assertSame('action', $this->last($this->support)->data['tone']);

        $this->actingAs($this->support);
        $this->workflow()->run($ticket, 'request-answer', ['question' => '<p>Quel navigateur ?</p>'], Context::ui($this->support));

        $notice = $this->last($this->ada);
        $this->assertSame(NoticeEvent::Turn, $notice->event);
        $this->assertSame('action', $notice->data['tone']);
        $this->assertStringContainsString('Charles (Support)', $notice->data['line']);
        $this->assertSame('Quel navigateur ?', $notice->data['excerpt']);
        $this->assertArrayNotHasKey('priority', $notice->data);
        $this->assertStringContainsString('/ext/', (string) $notice->url());
        Notification::assertSentTo($this->ada, NoticeNotification::class);
        $mail = (string) (new NoticeNotification($notice))->toMail($this->ada)->render();
        $this->assertStringContainsString('/ext/', $mail);
        $this->assertStringNotContainsString('/admin/', $mail, 'Le lien des réglages mène à son profil.');

        $this->actingAs($this->ada);
        $this->workflow()->run($ticket->refresh(), 'answer', ['answer' => '<p>Firefox</p>'], Context::ui($this->ada));

        $this->assertSame('Firefox', $this->last($this->support)->data['excerpt']);
        $this->assertStringContainsString('/admin/', (string) $this->last($this->support)->url());
    }

    public function test_a_draft_is_told_to_nobody_on_the_other_side(): void
    {
        $eve = $this->person('Eve');
        $this->actingAs($this->ada);
        $draft = $this->draft($this->ada);
        app(Recipients::class)->update($draft, [Addressables::keyFor(Viewpoint::as($eve, fn (): Actor => Actor::forUser($eve)))], [], Context::ui($this->ada));

        $this->assertCount(1, $this->lines($eve), 'Sa collègue l’apprend.');
        $this->assertSame([], $this->lines($this->support));
    }

    public function test_a_closed_account_hears_nothing_more(): void
    {
        $ticket = $this->transmitted();
        Notice::query()->create(['user_id' => $this->ada->getKey(), 'key' => 'avant', 'event' => NoticeEvent::Progress, 'subject_type' => $ticket->getMorphClass(),
            'subject_id' => $ticket->getKey(), 'mode' => 'grouped', 'data' => ['line' => 'Avant', 'ref' => $ticket->number, 'title' => 'x', 'digest' => 'digest']]);
        HostedUser::query()->where('user_id', $this->ada->getKey())->update(['disabled_at' => now()]);
        HostedClients::flush();
        $this->actingAs($this->support);
        Notification::fake();

        $this->workflow()->run($ticket, 'request-answer', ['question' => '<p>Quel navigateur ?</p>'], Context::ui($this->support));
        auth()->logout();
        DigestSender::send();

        Notification::assertNotSentTo($this->ada, NoticeNotification::class);
        Notification::assertNotSentTo($this->ada, DailyDigest::class);
        $this->assertSame(['Avant'], $this->lines($this->ada));
    }

    public function test_a_reminder_from_the_client_reaches_the_support(): void
    {
        $ticket = $this->transmitted();

        $this->assertSame([(string) $this->support->getKey()], Notifier::holders($ticket)->keys()->map(fn ($id): string => (string) $id)->all());
    }

    public function test_the_morning_digest_and_the_stale_reminder_reach_the_client(): void
    {
        $ticket = $this->transmitted();
        $this->actingAs($this->support);
        $this->workflow()->run($ticket, 'request-answer', ['question' => '<p>Quel navigateur ?</p>'], Context::ui($this->support));
        auth()->logout();

        $this->travel(8)->days();
        StaleReminders::run();
        $this->assertSame(NoticeEvent::Stale, $this->last($this->ada)->event);

        DigestSender::send();
        Notification::assertSentTo($this->ada, DailyDigest::class, function (DailyDigest $mail): bool {
            $this->assertSame([$this->abc->ticket_prefix.'-0001'], $mail->sections['answer']->pluck('ref')->all());
            $this->assertStringContainsString('/ext/', $mail->sections['answer']->first()['url']);
            $this->assertStringContainsString('ABC-0001', (string) $mail->toMail($this->ada)->render());

            return true;
        });
    }

    public function test_a_task_informs_the_client_and_never_the_support_of_its_own_work(): void
    {
        $task = $this->task($this->ada);
        $this->assertCount(1, $this->lines($this->ada), 'La publication.');

        app(Timeline::class)->add($task, EntryType::Comment, '<p>C’est en ligne.</p>', Context::ui($this->support));
        $this->assertStringContainsString('Charles (Support)', $this->last($this->ada)->data['line']);

        event(new TaskUpdated($task, Context::ui($this->support), ['due_on']));
        event(new TaskUpdated($task, Context::ui($this->support), ['title']));
        $this->assertCount(4, $this->lines($this->ada), 'Chaque modification se dit, sans numéro de synchronisation.');

        event(new TaskUpdated($task, Context::ui($this->support)));
        $this->assertCount(4, $this->lines($this->ada), 'Rien de changé, rien à dire.');

        app(TimeLog::class)->add($task, 90, null, Context::ui($this->support));
        $this->assertSame(NoticeEvent::Task, $this->last($this->ada)->event);
        $this->assertCount(5, $this->lines($this->ada));

        app(TimeLog::class)->addWithMessage($task, 30, null, '<p>Tests</p>', Context::ui($this->support));
        $this->assertCount(6, $this->lines($this->ada), 'Du temps saisi avec un message : une seule annonce.');
        $this->assertSame([], $this->lines($this->support));

        $this->actingAs($this->ada);
        app(Timeline::class)->add($task->refresh(), EntryType::Comment, '<p>Merci !</p>', Context::ui($this->ada));
        app(Recipients::class)->ensureSupport($task);
        app(Timeline::class)->add($task->refresh(), EntryType::Comment, '<p>Et l’autre export ?</p>', Context::ui($this->ada));
        $this->assertSame('action', $this->last($this->support)->data['tone']);
        $this->assertStringContainsString('Ada (ABC)', $this->last($this->support)->data['line']);

        auth()->logout();
        DigestSender::send(weekly: true);
        Notification::assertSentTo($this->ada, WeeklyDigest::class, function (WeeklyDigest $mail): bool {
            $this->assertStringContainsString('2h', str_replace(' ', '', (string) $mail->toMail($this->ada)->render()));

            return true;
        });
    }

    public function test_a_question_waits_for_whom_it_is_asked_until_it_is_withdrawn(): void
    {
        $eve = $this->person('Eve');
        $task = $this->task($this->ada, $eve);
        $question = app(Questions::class)->ask($task, '<p>Quel format ?</p>', [(string) $this->ada->getKey()], Context::ui($this->support));

        $this->assertSame(NoticeEvent::Question, $this->last($this->ada)->event);
        $this->assertSame('action', $this->last($this->ada)->data['tone']);
        $this->assertSame('info', $this->last($eve)->data['tone']);
        $this->assertCount(1, Questions::openFor($this->ada));

        app(Questions::class)->withdraw($question, Context::ui($this->support));

        $this->assertSame('info', $this->last($this->ada)->data['tone']);
        $this->assertSame(__('filament-tma::notifications.question.withdrawn'), $this->last($this->ada)->data['line']);
        $this->assertNotSame($this->last($this->ada)->data['line'], $this->last($eve)->data['line']);
    }

    public function test_the_point_of_view_is_given_back(): void
    {
        $this->actingAs($this->support);

        $this->assertTrue(Viewpoint::isSupport());
        $this->assertTrue(Viewpoint::as($this->ada, fn (): bool => Viewpoint::isClient()));

        try {
            Viewpoint::as($this->ada, fn () => throw new \RuntimeException);
        } catch (\RuntimeException) {
        }

        $this->assertTrue(Viewpoint::isSupport());
        $this->transmitted();
        $this->assertTrue(Viewpoint::isClient(), 'Ada est connectée : prévenir le Support ne l’a pas changé.');
    }
}
