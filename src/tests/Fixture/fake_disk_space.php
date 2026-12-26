<?php

declare(strict_types=1);

// Shadows the two built-ins inside HealthController's namespace. Require it only in a test that runs
// in its own process: the shadow cannot be undone.

namespace App\Infrastructure\Http\Controller;

function disk_total_space(string $directory): float|false
{
    return is_numeric($GLOBALS['fakeUsedPercent'] ?? null) ? 100.0 : false;
}

function disk_free_space(string $directory): float|false
{
    $used = $GLOBALS['fakeUsedPercent'] ?? null;

    return is_numeric($used) ? 100.0 - (float) $used : false;
}
