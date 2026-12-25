<?php

declare(strict_types=1);

// Shadows the two built-ins inside HealthController's namespace. Require it only in a test that runs
// in its own process: the shadow cannot be undone.

namespace App\Infrastructure\Http\Controller;

function disk_total_space(string $directory): float
{
    return 100.0;
}

function disk_free_space(string $directory): float
{
    $used = $GLOBALS['fakeUsedPercent'] ?? null;

    return 100.0 - (is_numeric($used) ? (float) $used : 0.0);
}
