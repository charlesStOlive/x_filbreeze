<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use CharlesStOlive\FilamentPermissionManager\FilamentPermissionManagerPlugin;
use CharlesStOlive\FilamentTma\FilamentTmaPlugin;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\Widgets\AccountWidget;
use Guava\FilamentKnowledgeBase\Plugins\KnowledgeBaseCompanionPlugin;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * L'espace EXT (/ext) : les clients sans application y suivent leurs tickets et leurs projets, comme dans une application
 * cliente (docs/ESPACE-EXT.md de filament-tma). Rien d'autre ne s'y enregistre : ni découverte des écrans de
 * `app/Filament`, ni autre plugin que l'aide. Droits : `isolated_panels.ext` (config/filament-permission-manager.php).
 */
class ExtPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('ext')
            // Un domaine à lui (EXT_DOMAIN=ext.notilac.fr) : le panel est alors à sa racine.
            ->domain(config('app.ext_domain'))
            ->path(filled(config('app.ext_domain')) ? '' : 'ext')
            ->login()
            ->passwordReset()
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->recoverable(),
                EmailAuthentication::make(),
            ], isRequired: true)
            ->brandLogo(asset('images/logo.png'))
            ->darkModeBrandLogo(asset('images/logo white.png'))
            ->brandLogoHeight('4rem')
            ->databaseNotifications()
            ->plugins([
                // Le profil et la langue du compte, sans les écrans d'administration.
                FilamentPermissionManagerPlugin::make()
                    ->userResource(false)
                    ->roleResource(false)
                    ->permissionResource(false),
                FilamentTmaPlugin::make(),
                // Le « ? » des écrans, sans le centre d'aide : seules les pages d'un client s'ouvrent (`Help::CLIENT_PAGES`).
                KnowledgeBaseCompanionPlugin::make()
                    ->knowledgeBasePanelId('knowledge-base')
                    ->modalPreviews()
                    ->slideOverPreviews()
                    ->disableOpenDocumentationButton()
                    ->disableKnowledgeBasePanelButton(),
            ])
            ->maxContentWidth(Width::Full)
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->viteTheme('resources/css/filament/admin/filament.css');
    }
}
