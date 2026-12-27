<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Editorial;

use PHPUnit\Framework\TestCase;

/**
 * article-body-images AC-19 and AC-23: source scans of the `article-picture` controller and its build
 * guards. Comments are stripped first, and every scan asserts it read something.
 */
final class ArticlePictureScanTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    private function raw(): string
    {
        return (string) file_get_contents(self::root().'/assets/controllers/article_picture_controller.js');
    }

    /** The controller's code: block and line comments gone (a `//` right after a colon is a URL, not a comment). */
    private function code(): string
    {
        $code = preg_replace(['#/\*.*?\*/#s', '#(?<!:)//[^\n]*#'], '', $this->raw()) ?? '';
        self::assertStringContainsString('data-article-picture-snippet', $code, 'The scan did not read the controller.');

        return $code;
    }

    public function testTheControllerIsLazyAndTheMarkerIsTheFirstThingInTheFile(): void
    {
        self::assertSame(1, preg_match("#^/\\* stimulusFetch: 'lazy' \\*/#", $this->raw()), 'The loader reads the marker only at the very start.');
    }

    public function testTheControllerNeverWritesHtmlFromAString(): void
    {
        self::assertSame(0, preg_match('/innerHTML|insertAdjacentHTML|outerHTML/', $this->code()), 'The answer is read, never written as HTML.');
    }

    public function testTheImageListsTheControllerAndTheDeployFetchesIt(): void
    {
        $repo = \dirname(self::root());
        if (!is_file($repo.'/docker/php/Dockerfile') || !is_file($repo.'/.github/workflows/deploy.yml')) {
            self::markTestSkipped('The Dockerfile and deploy.yml are outside the dev container; CI (a repository checkout) reads them.');
        }

        self::assertStringContainsString('public/assets/controllers/article_picture_controller-*.js', (string) file_get_contents($repo.'/docker/php/Dockerfile'));
        self::assertStringContainsString("'/assets/controllers/article_picture_controller-[A-Za-z0-9_-]*\\.js:javascript'", (string) file_get_contents($repo.'/.github/workflows/deploy.yml'));
    }
}
