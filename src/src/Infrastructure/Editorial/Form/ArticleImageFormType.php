<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * An article's picture: `article_image_form[file|alt|_token]`, with its own route (plan D3). A Symfony
 * form, not a hand-written token check, because it answers a POST over `post_max_size` — which PHP
 * delivers empty — with "too large" instead of a CSRF error.
 *
 * - `file` is optional: without one, only the alt text of the current picture changes. `accept` is a
 *   hint to the browser; the store judges the bytes.
 * - `alt`: `trim: false` and no constraints, for `ArticleFormType`'s reasons.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ArticleImageFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Picture',
                'required' => false,
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp'],
                'help' => 'JPEG, PNG or WebP, at most 10 MB and 25 megapixels. Leave empty to change only the description.',
            ])
            ->add('alt', TextType::class, [
                'label' => 'Description',
                'required' => false,
                'empty_data' => '',
                'trim' => false,
                'help' => 'What the picture shows, for someone who cannot see it.',
            ])
            ->add('save', SubmitType::class, ['label' => 'Save picture']);
    }
}
