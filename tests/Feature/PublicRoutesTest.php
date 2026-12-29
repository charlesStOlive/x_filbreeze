<?php

namespace Tests\Feature;

use App\Http\Middleware\ClosedByDefault;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Les routes sont fermées par défaut : celles qui s'ouvrent sans connexion sont dans config/public-routes.php. */
class PublicRoutesTest extends TestCase
{
    use RefreshDatabase;

    /** Vaut aussi pour les routes des paquets, qui n'ont pas toutes les groupes web ou api. */
    public function test_every_route_is_checked_or_declared_public(): void
    {
        $open = collect(Router::getRoutes()->getRoutes())
            ->reject(fn (Route $route): bool => ClosedByDefault::hasOwnCheck($route)
                || ClosedByDefault::isPublic($route)
                || in_array(ClosedByDefault::class, app('router')->gatherRouteMiddleware($route), true))
            ->map(fn (Route $route): string => $route->uri())
            ->unique()->values()->all();

        $this->assertSame([], $open, 'Routes ouvertes sans être déclarées dans config/public-routes.php.');
    }

    public function test_a_new_route_is_closed_without_doing_anything(): void
    {
        Router::middleware('web')->get('/essai-web', fn (): string => 'secret');
        Router::middleware('api')->get('/api/essai', fn (): string => 'secret');

        $this->get('/essai-web')->assertRedirect(route('filament.admin.auth.login'));
        $this->getJson('/api/essai')->assertUnauthorized();
    }

    /** @return array<string, array{string}> */
    public static function closed(): array
    {
        return [
            'courriel' => ['/tt/email/invoice/1'],
            'pdf' => ['/tt/pdf/invoice/x/1'],
            'états' => ['/api/states'],
            'schéma' => ['/api/states/Invoice/mermaid-json'],
            'aperçu' => ['/filament-peek/preview?token=x'],
        ];
    }

    #[DataProvider('closed')]
    public function test_internal_pages_refuse_visitors_and_ext_accounts(string $url): void
    {
        $response = $this->get($url);
        $this->assertContains($response->status(), [302, 401], $url);

        $client = User::factory()->create();
        $client->assignRole(Role::findByName((string) config('filament-tma.hosted.role')));
        $this->actingAs($client)->get($url)->assertForbidden();
    }

    public function test_an_admin_account_passes(): void
    {
        Router::middleware('web')->get('/essai-web', fn (): string => 'ouvert');
        $admin = User::factory()->create();
        $admin->assignRole(Role::findByName('Super Admin'));

        $this->actingAs($admin)->get('/essai-web')->assertOk()->assertSee('ouvert');
    }

    public function test_public_addresses_stay_open(): void
    {
        $this->get('/')->assertRedirect('/admin');
        $this->get('/up')->assertOk();
        $this->post('/api/msgraph/email-notifications?validationToken=abc')->assertOk()->assertSee('abc');
    }

    /** Un panel par test : dans un même processus, le premier ouvert déteint sur le suivant. */
    #[DataProvider('logins')]
    public function test_login_pages_stay_open(string $url): void
    {
        $this->get($url)->assertOk();
    }

    /** @return array<string, array{string}> */
    public static function logins(): array
    {
        return ['admin' => ['/admin/login'], 'ext' => ['/ext/login'], 'mot de passe' => ['/ext/password-reset/request']];
    }
}
