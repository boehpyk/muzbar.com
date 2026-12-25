<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/**
 * The intent "start an article". Values travel raw, as typed; the slug is the submitted one or the
 * one Infrastructure derived from the title — never blank by the time it gets here. No `publish`:
 * create only saves a draft, so nothing goes public before its preview has been seen (Q1). No
 * defaults.
 */
final readonly class DraftArticle
{
    /**
     * @param list<string> $brandIds the gear brands it is about
     * @param list<string> $modelIds the gear models it is about
     */
    public function __construct(
        public string $kind,
        public string $title,
        public string $slug,
        public string $lede,
        public string $text,
        public array $brandIds,
        public array $modelIds,
    ) {
    }
}
