<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Media;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\ValueObject\AltText;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\UnusableUpload;

/**
 * The pictures inside an article's text: the one place that knows their directory, the shape of their
 * URL and the Markdown that shows them. There is no port, because nothing inside the hexagon calls it.
 *
 * **M-6: the application never deletes a body picture, so this class is deliberately not a
 * `MediaReferences`.** Only the Markdown names a picture, and its key may wait in an unsaved text for
 * weeks, or come back from another article or an undo: nobody can prove that a file is unused.
 * Claiming the directory would let the sweep delete such pictures, and no original is kept. A
 * directory nobody claims is never swept.
 *
 * Changing the directory or the URL's shape turns every body picture already in a text into its alt text.
 */
final readonly class BodyPictures
{
    private const string DIRECTORY = 'article-body';

    public function __construct(
        private MediaStore $store,
    ) {
    }

    /**
     * Stores the picture and says its URL path.
     *
     * @throws InvalidHeaderImage
     */
    public function keep(string $uploadedFile): string
    {
        try {
            $stored = $this->store->keep(self::DIRECTORY, $uploadedFile);
        } catch (UnusableUpload $e) {
            throw ArticleImages::refusal($e);
        }

        return $this->store->path(self::DIRECTORY, $stored->key, 'large');
    }

    /** The snippet for the text. What Markdown would read as syntax in the description is escaped. */
    public static function markdown(string $path, AltText $alt): string
    {
        return \sprintf('![%s](%s)', addcslashes($alt->toString(), '\\[]*_`<&'), $path);
    }

    /**
     * The picture a URL in a text names, or null when it is not exactly one of ours (E-13). `src` is
     * built again from the key: nothing of the URL is handed back.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    public function find(string $url): ?array
    {
        if (1 !== preg_match('#^/media/'.self::DIRECTORY.'/([0-9a-f]{32})-large\.webp$#D', $url, $match)) {
            return null;
        }

        $size = $this->store->sizeOf(self::DIRECTORY, $match[1]);

        return null === $size ? null : [
            'src' => $this->store->path(self::DIRECTORY, $match[1], 'large'),
            'width' => $size[0],
            'height' => $size[1],
        ];
    }
}
