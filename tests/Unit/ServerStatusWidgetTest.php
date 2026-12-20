<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filament\Widgets\ServerStatusWidget;
use ReflectionClass;
use Tests\TestCase;

class ServerStatusWidgetTest extends TestCase
{
    public function test_stat_grid_stays_two_up_until_the_widget_is_very_wide(): void
    {
        $defaults = (new ReflectionClass(ServerStatusWidget::class))
            ->getProperty('columns')
            ->getDefaultValue();

        $this->assertSame(1, $defaults['default']);
        $this->assertSame(2, $defaults['@md']);
        $this->assertSame(4, $defaults['@7xl']);
        $this->assertArrayNotHasKey('@xl', $defaults);
        $this->assertArrayNotHasKey('!@lg', $defaults);
    }
}
