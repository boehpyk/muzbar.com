<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Media;

use App\Infrastructure\Http\Controller\HealthController;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** article-header-image AC-23: `low` is true from 90 % used. The disk is faked, hence the own process. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DiskLowThresholdTest extends TestCase
{
    #[TestWith([89.9, false, 89])]
    #[TestWith([90.0, true, 90])]
    #[TestWith([100.0, true, 100])]
    #[TestWith([null, true, null])] // unreadable disk
    public function testLowFromNinetyPercent(?float $used, bool $low, ?int $percent): void
    {
        require_once \dirname(__DIR__, 3).'/Fixture/fake_disk_space.php';
        $GLOBALS['fakeUsedPercent'] = $used;

        $status = (new \ReflectionMethod(HealthController::class, 'diskStatus'))->invoke(new HealthController(), '/anywhere');

        self::assertSame(['low' => $low, 'used_percent' => $percent], $status);
    }
}
