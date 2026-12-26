<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * One new photo of a place: `place_photo_form[file|_token]`, with its own route. A Symfony form, so that
 * a POST over `post_max_size`, which PHP delivers empty, is "too large" and not a CSRF error.
 *
 * `accept` is a hint to the browser; the store judges the bytes. Nothing re-renders this form after a
 * refusal: the controller shows its first error as a flash (plan D6). **Copied, not shared** — its twin
 * is Listing's `ListingPhotoFormType`.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class PlacePhotoFormType extends AbstractType
{
    public const string NO_FILE = 'Choose a photo.';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Add a photo',
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp'],
                'help' => 'JPEG, PNG or WebP, at most 10 MB and 25 megapixels.',
                'constraints' => [new NotNull(message: self::NO_FILE)],
            ])
            ->add('add', SubmitType::class, ['label' => 'Add photo']);
    }
}
