{{-- Filament owns the stat markup, so these two wraps cannot be utility classes on our blades. --}}
<style>
    .fi-wi-stats-overview-stat {
        min-width: 0;
    }

    .fi-wi-stats-overview-stat-value,
    .fi-wi-stats-overview-stat-description {
        overflow-wrap: anywhere;
        white-space: normal;
    }
</style>
