<?php

namespace Tests\Feature;

use CharlesStOlive\MsGraphFilament\Models\MsgEmailDraft;
use CharlesStOlive\MsGraphFilament\Models\MsgUserDraft;
use CharlesStOlive\MsGraphFilament\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** L'adresse que Microsoft appelle pour les brouillons est publique : sans le secret de l'abonnement, elle n'écrit rien. */
class DraftNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['msgraph-email.tenantId' => 'locataire']);
        MsgUserDraft::query()->insert(['ms_id' => 'ms-1', 'email' => 'boite@example.test', 'abn_secret' => 'secret']);
    }

    /** @return array<string, array{mixed}> */
    public static function untrusted(): array
    {
        return [
            'sans secret' => [[['resourceData' => ['id' => 'm1']]]],
            'mauvais secret' => [[['clientState' => 'faux', 'tenantId' => 'locataire', 'resourceData' => ['id' => 'm1']]]],
            'autre locataire' => [[['clientState' => 'secret', 'tenantId' => 'autre', 'resourceData' => ['id' => 'm1']]]],
            'secret en tableau' => [[['clientState' => ['secret'], 'tenantId' => 'locataire', 'resourceData' => ['id' => 'm1']]]],
            'contenu quelconque' => ['texte'],
        ];
    }

    #[DataProvider('untrusted')]
    public function test_a_call_without_the_secret_writes_nothing(mixed $value): void
    {
        $this->service()->shouldNotReceive('processDraftNotification');

        $this->postJson('/api/msgraph/draft-notifications', ['value' => $value])->assertStatus(202);

        $this->assertSame(0, MsgEmailDraft::query()->count());
    }

    public function test_microsoft_is_still_heard(): void
    {
        $service = $this->service();
        $service->shouldReceive('processDraftNotification')->once();

        $this->postJson('/api/msgraph/draft-notifications', ['value' => [
            ['clientState' => 'faux', 'tenantId' => 'locataire', 'resourceData' => ['id' => 'intrus']],
            ['clientState' => 'secret', 'tenantId' => 'locataire', 'resourceData' => ['id' => 'm1']],
        ]])->assertOk();

        $this->assertSame(['m1'], MsgEmailDraft::query()->pluck('email_id')->all());
    }

    /** Le vrai service, dont seul le traitement du brouillon (qui appelle Microsoft) est remplacé. */
    private function service(): MockInterface
    {
        $service = \Mockery::mock(EmailNotificationService::class, array_map(app(...), array_map(
            fn (\ReflectionParameter $parameter): string => $parameter->getType()->getName(),
            (new \ReflectionMethod(EmailNotificationService::class, '__construct'))->getParameters(),
        )))->makePartial();
        $this->app->instance(EmailNotificationService::class, $service);

        return $service;
    }
}
