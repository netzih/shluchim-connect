<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Tenancy\EditOrganization;
use App\Models\Organization;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->passwordReset()
            ->profile()
            ->brandName('Shluchim Connect')
            ->brandLogo(fn () => view('filament.admin.logo'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('app-icons/favicon-64.png'))
            ->font('Rubik')
            ->tenant(Organization::class, slugAttribute: 'slug')
            ->tenantProfile(EditOrganization::class)
            ->colors([
                'primary' => Color::hex('#2c44b8'),
                'gray' => Color::Slate,
                'success' => Color::hex('#17845a'),
                'warning' => Color::hex('#d9a441'),
            ])
            ->navigationGroups([
                NavigationGroup::make('Activity'),
                NavigationGroup::make('Set up'),
            ])
            ->navigationItems([
                NavigationItem::make('Open the inbox')
                    ->url('/app')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->sort(0),
                NavigationItem::make('Settings')
                    ->url(fn (): string => EditOrganization::getUrl())
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->group('Set up')
                    ->sort(9)
                    ->isActiveWhen(fn (): bool => request()->routeIs(EditOrganization::getRouteName()))
                    ->visible(fn (): bool => Filament::getTenant() !== null && (auth()->user()?->canManage(Filament::getTenant()) ?? false)),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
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
            ]);
    }
}
