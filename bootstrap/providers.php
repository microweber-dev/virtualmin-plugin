<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\MicroweberSettingsServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    MicroweberSettingsServiceProvider::class,
];
