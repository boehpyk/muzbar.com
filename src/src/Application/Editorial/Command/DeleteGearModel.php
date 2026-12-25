<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** Values travel raw, as typed; {@see \App\Application\Editorial\Handler\DeleteGearModelHandler}. */
final readonly class DeleteGearModel
{
    public function __construct(
        public string $brandId,
        public string $modelId,
    ) {
    }
}
