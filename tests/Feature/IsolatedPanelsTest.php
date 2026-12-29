<?php

namespace Tests\Feature;

use App\Models\User;
use CharlesStOlive\FilamentPermissionManager\Filament\Clusters\Administration\RoleResource\Pages\CreateRole;
use CharlesStOlive\FilamentPermissionManager\Filament\Clusters\Administration\RoleResource\Pages\EditRole;
use CharlesStOlive\FilamentPermissionManager\Filament\Clusters\Administration\RoleResource\Pages\ListRoles;
use CharlesStOlive\FilamentPermissionManager\Filament\Clusters\Administration\UserResource\Pages\CreateUser;
use CharlesStOlive\FilamentPermissionManager\Filament\Clusters\Administration\UserResource\Pages\EditUser;
use CharlesStOlive\FilamentPermissionManager\Services\ApiTokenService;
use CharlesStOlive\FilamentPermissionManager\Services\PermissionService;
use CharlesStOlive\FilamentPermissionManager\Support\PermissionCatalog;
use CharlesStOlive\FilamentPermissionManager\Support\SuperAdmin;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Les panels étanches de filament-permission-manager (`isolated_panels`) et la fin du joker `panels.*`. Le panel de l'aide
 * tient ici le rôle du panel étanche.
 */
class IsolatedPanelsTest extends TestCase
{
    use RefreshDatabase;

    private const PANEL = 'knowledge-base';

    private const ENTRY = 'panels.knowledge-base.access';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filament-permission-manager.isolated_panels' => [self::PANEL => ['tma.ticket.viewany', 'tma.ticket.view']]]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        PermissionCatalog::flush();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function role(string $name, ?string $panel, string ...$permissions): Role
    {
        // forceFill : Role::create() ignore `panel` dans le processus qui vient de migrer (Eloquent garde en mémoire la
        // liste des colonnes d'avant).
        $role = Role::create(['name' => $name, 'guard_name' => 'web']);
        $role->forceFill(['panel' => $panel])->save();

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $role;
    }

    private function member(Role ...$roles): User
    {
        $user = User::factory()->create();
        $user->assignRole($roles);

        return $user->fresh();
    }

    private function superAdmin(): User
    {
        $role = Role::findOrCreate(SuperAdmin::role(), 'web');

        foreach (['panels.admin.access', self::ENTRY, 'administration.*', 'tma.*', 'crm.*'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        return $this->member($role);
    }

    private function admits(User $user, string $panel): bool
    {
        return $user->canAccessPanel(Filament::getPanel($panel));
    }

    public function test_each_account_enters_only_its_side_and_the_super_admin_everywhere(): void
    {
        $external = $this->member($this->role('Client', self::PANEL, self::ENTRY, 'tma.ticket.view'));
        $internal = $this->member($this->role('Équipe', null, 'panels.admin.access', self::ENTRY));
        $superAdmin = $this->superAdmin();

        $this->assertTrue($this->admits($external, self::PANEL));
        $this->assertFalse($this->admits($external, 'admin'));
        $this->assertTrue($this->admits($internal, 'admin'));
        $this->assertFalse($this->admits($internal, self::PANEL));
        $this->assertTrue($this->admits($superAdmin, 'admin'));
        $this->assertTrue($this->admits($superAdmin, self::PANEL));

        $this->actingAs($external)->get('/admin')->assertForbidden();
    }

    public function test_a_mix_written_in_the_database_gives_nothing_more(): void
    {
        $user = $this->member(
            $this->role('Client', self::PANEL, self::ENTRY, 'tma.ticket.view', 'tma.*', 'crm.company.edit'),
            $this->role('Équipe', null, 'panels.admin.access', 'administration.*'),
        );
        $user->givePermissionTo(Permission::findOrCreate('crm.quote.edit', 'web'));
        $user = $user->fresh();

        $this->assertTrue(PermissionService::userCan($user, 'tma.ticket.view'));
        $this->assertTrue($user->can('tma.ticket.view'));
        $this->assertFalse($this->admits($user, 'admin'));

        foreach (['tma.ticket.handle', 'tma.*', 'crm.company.edit', 'crm.quote.edit', 'administration.user.edit', 'panels.admin.access'] as $name) {
            $this->assertFalse(PermissionService::userCan($user, $name), $name);
            $this->assertFalse($user->can($name), $name);
            $this->assertFalse($user->checkPermissionTo($name, 'web'), $name);
        }

        $this->assertFalse($user->hasPermissionTo(Permission::findByName('crm.quote.edit', 'web')));
    }

    public function test_an_isolated_account_has_no_api_token(): void
    {
        config(['filament-permission-manager.passport.enabled' => true]);
        $this->expectException(RuntimeException::class);

        app(ApiTokenService::class)->createToken($this->member($this->role('Client', self::PANEL, self::ENTRY)));
    }

    public function test_the_type_of_a_role_decides_what_it_can_receive(): void
    {
        $this->actingAs($this->superAdmin());
        $everything = [self::ENTRY, 'panels.admin.access', 'tma.ticket.view', 'tma.ticket.*', 'tma.ticket.edit', 'crm.*'];

        foreach (['Client' => self::PANEL, 'Équipe' => null] as $name => $panel) {
            Livewire::test(CreateRole::class)
                ->fillForm(['name' => $name, 'panel' => $panel])
                ->fillForm(['permissions' => $everything])
                ->call('create')
                ->assertHasNoFormErrors();
        }

        $this->assertSame(self::PANEL, Role::findByName('Client')->panel);
        $this->assertEqualsCanonicalizing([self::ENTRY, 'tma.ticket.view'], Role::findByName('Client')->permissions->pluck('name')->all());
        $this->assertNull(Role::findByName('Équipe')->panel);
        $this->assertEqualsCanonicalizing(['panels.admin.access', 'tma.ticket.view', 'tma.ticket.*', 'tma.ticket.edit', 'crm.*'], Role::findByName('Équipe')->permissions->pluck('name')->all());
    }

    public function test_the_type_of_a_role_never_changes(): void
    {
        $role = $this->role('Équipe', null, 'crm.*');
        $this->actingAs($this->superAdmin());

        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->set('data.panel', self::PANEL)
            ->call('save');

        $this->assertNull($role->fresh()->panel);
    }

    public function test_the_role_screens_show_only_what_fits(): void
    {
        $role = $this->role('Client', self::PANEL, self::ENTRY);
        $this->role('Équipe', null);
        $this->actingAs($this->superAdmin());

        Livewire::test(ListRoles::class)->assertOk()->assertSee('KNOWLEDGE-BASE');
        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->assertOk()
            ->assertSee('tma.ticket.view')
            ->assertDontSee('tma.ticket.*')
            ->assertDontSee('crm.company');

        $this->assertNotContains(self::ENTRY, PermissionCatalog::names());
        $this->assertNotContains('panels.*', PermissionCatalog::names());
        $this->assertEqualsCanonicalizing([self::ENTRY, 'tma.ticket.viewany', 'tma.ticket.view'], PermissionCatalog::names(self::PANEL));
    }

    public function test_a_person_cannot_receive_both_types_of_roles(): void
    {
        $client = $this->role('Client', self::PANEL, self::ENTRY);
        $team = $this->role('Équipe', null, 'crm.*');
        $superAdmin = $this->superAdmin();
        $user = $this->member($team);
        $this->actingAs($superAdmin);

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->fillForm(['roles' => [$team->getKey(), $client->getKey()]])
            ->call('save')
            ->assertHasFormErrors(['roles']);
        $this->assertSame(['Équipe'], $user->fresh()->roles->pluck('name')->all());

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Mixte', 'email' => 'mixte@example.test', 'password' => 'motdepasse1', 'password_confirmation' => 'motdepasse1', 'roles' => [$team->getKey(), $client->getKey()]])
            ->call('create')
            ->assertHasFormErrors(['roles']);
        $this->assertFalse(User::query()->where('email', 'mixte@example.test')->exists());

        Livewire::test(EditUser::class, ['record' => $user->getKey()])
            ->fillForm(['roles' => [$client->getKey()]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['Client'], $user->fresh()->roles->pluck('name')->all());
    }

    public function test_the_audit_reports_a_mix(): void
    {
        $this->member($this->role('Client', self::PANEL, 'crm.*'), $this->role('Équipe', null, self::ENTRY));

        $this->artisan('permissions:audit', ['--panel' => ['aucun']])
            ->expectsOutputToContain('mélanges à corriger')
            ->expectsOutputToContain('rôles internes et étanches mélangés')
            ->assertSuccessful();
    }

    public function test_without_isolated_panels_nothing_is_limited(): void
    {
        config(['filament-permission-manager.isolated_panels' => []]);
        $user = $this->member($this->role('Équipe', null, 'panels.admin.access', self::ENTRY, 'crm.*'));

        $this->assertTrue($this->admits($user, 'admin'));
        $this->assertTrue($this->admits($user, self::PANEL));
        $this->assertTrue(PermissionService::userCan($user, 'crm.company.edit'));
    }

    public function test_the_panels_wildcard_opens_nothing_and_is_replaced_panel_by_panel(): void
    {
        config(['filament-permission-manager.isolated_panels' => []]);
        $role = $this->role('Équipe', null, 'panels.*', 'crm.*');
        $user = $this->member($role);
        $direct = User::factory()->withPermissions('panels.*', 'panels.admin.access')->create();

        $this->assertFalse($this->admits($user, 'admin'));

        config(['filament-permission-manager.isolated_panels' => [self::PANEL => [], 'ext' => []]]);
        $migration = require base_path('vendor/charlesstolive/filament-permission-manager/database/migrations/2026_12_29_000001_replace_panels_wildcard.php');
        $migration->up();

        $this->assertFalse(Permission::query()->where('name', 'panels.*')->exists());
        $this->assertEqualsCanonicalizing(['panels.admin.access', 'crm.*'], $role->fresh()->permissions->pluck('name')->all());
        $this->assertSame(['panels.admin.access'], $direct->fresh()->permissions->pluck('name')->all());
        $this->assertTrue($this->admits($user->fresh(), 'admin'));
    }
}
