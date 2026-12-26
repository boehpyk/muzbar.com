<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A picture for an article's text: `article_body_picture_form[file|alt|_token]`, posted to its own route
 * (`ArticleImageFormType`'s reasons). Both fields are `required` in the browser; on the server a missing
 * file is the controller's refusal, and `AltText` is the only bound of the description, hence
 * `trim: false` and no constraints.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ArticleBodyPictureFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Picture',
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp'],
                'help' => 'JPEG, PNG or WebP, at most 10 MB and 25 megapixels.',
            ])
            ->add('alt', TextType::class, [
                'label' => 'Description',
                'empty_data' => '',
                'trim' => false,
                'help' => 'What the picture shows, for someone who cannot see it.',
            ])
            ->add('add', SubmitType::class, ['label' => 'Add picture to the text']);
    }
}
