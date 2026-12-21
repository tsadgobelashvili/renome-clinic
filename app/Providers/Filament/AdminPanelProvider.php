<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\LabCases\LabCaseResource;
use App\Filament\Resources\Purchases\PurchaseResource;
use App\Filament\Support\PersonnelNavigation;
use App\Http\Middleware\ApplyUserLocale;
use App\Http\Middleware\AuthorizePanelPage;
use App\Http\Middleware\RestrictLabTechnicianAccess;
use Filament\Enums\UserMenuPosition;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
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
        DatePicker::configureUsing(fn (DatePicker $component): DatePicker => $component->native(false));
        DateTimePicker::configureUsing(fn (DateTimePicker $component): DateTimePicker => $component->native(false));
        \Filament\Forms\Components\TextInput::configureUsing(function($field){
            if(in_array($field->getName(),['name','email'],true)){
                $locked=fn($livewire)=>auth()->user()?->isClinicalUser() && $livewire instanceof \Filament\Auth\Pages\EditProfile;
                $field->disabled($locked)->dehydrated(fn($livewire)=>!$locked($livewire));
            }
        });

        return $panel
            ->default()
            ->id('admin')
            ->strictAuthorization()
            ->path('')
            ->login(Login::class)
            ->brandName('')
            ->globalSearch(false)
            ->topbar(false)
            ->navigation(fn () => auth()->user()?->isClinicalUser()
                ? (new \Filament\Navigation\NavigationBuilder)->items([
                    \Filament\Navigation\NavigationItem::make(__('clinical.histories_tab'))
                        ->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->url(\App\Filament\Pages\ClinicalHistory::getUrl())
                        ->isActiveWhen(fn () => request()->routeIs('filament.admin.pages.clinical-history')),
                    \Filament\Navigation\NavigationItem::make(__('clinical.patients_tab'))
                        ->icon(Heroicon::OutlinedUsers)
                        ->url(\App\Filament\Resources\PartnerPatients\PartnerPatientResource::getUrl())
                        ->isActiveWhen(fn () => request()->routeIs('filament.admin.resources.partner-patients.*') || request()->routeIs('filament.admin.resources.patients.*')),
                ]) : true)
            ->favicon(asset('renome-favicon.svg'))
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->collapsedSidebarWidth('4rem')
            ->maxContentWidth(Width::Full)
            ->homeUrl(function(){if(auth()->user()?->isClinicalUser())return \App\Filament\Pages\ClinicalHistory::getUrl();
                return auth()->user()?->isAssistant() ? (\App\Support\ClinicalFeatureAccess::allows(auth()->user()) ? \App\Filament\Pages\ClinicalHistory::getUrl() : \App\Filament\Resources\Patients\PatientResource::getUrl()) : (auth()->user()?->isLabTechnician() ? LabCaseResource::getUrl() : Dashboard::getUrl());})
            ->profile()
            ->userMenu(position: UserMenuPosition::Sidebar)
            ->breadcrumbs(false)
            ->navigationGroups([
                NavigationGroup::make('კლინიკა')->icon(Heroicon::OutlinedBuildingOffice2)->collapsible(),
                NavigationGroup::make('ლაბორატორია')->icon(Heroicon::OutlinedBeaker)->collapsible(),
                NavigationGroup::make('HR / პერსონალი')->icon(Heroicon::OutlinedUserGroup)->collapsible(),
                NavigationGroup::make('ფინანსები')->icon(Heroicon::OutlinedBanknotes)->collapsible(),
                NavigationGroup::make('ანალიტიკა')->icon(Heroicon::OutlinedChartPie)->collapsible(),
                NavigationGroup::make('ადმინისტრირება')->icon(Heroicon::OutlinedCog6Tooth)->collapsible(),
            ])
            ->renderHook(PanelsRenderHook::PAGE_START,
                fn (array $scopes) => view('filament.navigation.personnel', compact('scopes')),
                scopes: PersonnelNavigation::RESOURCES)
            ->renderHook(PanelsRenderHook::PAGE_START,
                fn () => view('filament.resources.purchases.navigation'),
                scopes: [PurchaseResource::class])
            ->renderHook(PanelsRenderHook::SIDEBAR_START,
                fn () => view('filament.navigation.hover-sidebar'))
            ->renderHook(PanelsRenderHook::HEAD_END,
                fn () => view('filament.security-meta'))
            ->colors([
                'primary' => Color::hex('#0F9F8F'),
            ])
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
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
            ->middleware([ApplyUserLocale::class], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
                \App\Http\Middleware\ClinicalUserBoundary::class,
                RestrictLabTechnicianAccess::class,
                AuthorizePanelPage::class,
            ], isPersistent: true);
    }
}
