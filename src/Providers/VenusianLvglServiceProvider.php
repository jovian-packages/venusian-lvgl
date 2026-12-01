<?php

namespace Jovian\Rendering\LVGL\Providers;

use Surface\Engines\EngineManager;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Rendering\LVGL\Engine\LVGLEngine;

class VenusianLvglServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('engines', function (EngineManager $engines): void {
            $engines->extend('lvgl', fn () => new LVGLEngine());
        });
    }
}
