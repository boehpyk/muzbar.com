<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Form;

use App\Domain\Editorial\Exception\ArticleSlugFrozen;
use App\Domain\Editorial\ValueObject\ArticleKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The new/edit article form; the payload is `article_form[kind|title|slug|lede|text|about|_token]` plus a
 * `save` or `publish` button. Array data (`ServiceProviderFormType`'s shape).
 *
 * - **`trim: false` on every text field** — Symfony's form trim strips control characters, so
 *   `"Title\0"` would reach the VO as `Title` and be accepted (AC-13). The VOs trim, with their own lists.
 * - **No length or format constraints** — the value objects are the only bound; a second copy here
 *   would answer first in other words.
 * - `kind` exists only with `with_kind` (create): kind is fixed at birth (E-1), so the edit form has
 *   no such field and `allow_extra_fields` ignores a posted one (AC-18).
 * - `slug_frozen` renders the slug **disabled** once the article was ever published (E-10): a
 *   disabled field keeps its model value whatever is posted. The Domain's own refusal is behind it.
 * - `publish` ("Save and publish") only on edit and only when not already published (Q1: create
 *   saves a draft — the preview is on the edit page).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ArticleFormType extends AbstractType
{
    public const string KIND_INVALID = 'Choose news, article, brand or model.';
    public const string SLUG_FROZEN = ArticleSlugFrozen::MESSAGE;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = ['required' => false, 'empty_data' => '', 'trim' => false];

        if ($options['with_kind']) {
            $kinds = [];
            foreach (ArticleKind::cases() as $kind) {
                $kinds[$kind->label()] = $kind->value;
            }

            $builder->add('kind', ChoiceType::class, ['label' => 'Kind', 'choices' => $kinds, 'expanded' => true, 'invalid_message' => self::KIND_INVALID]);
        }

        $builder
            ->add('title', TextType::class, ['label' => 'Title'] + $text)
            ->add('slug', TextType::class, [
                'label' => 'Slug',
                'disabled' => $options['slug_frozen'],
                'help' => $options['slug_frozen']
                    ? self::SLUG_FROZEN
                    : 'Lower-case letters, digits and single hyphens. Leave blank to derive it from the title.',
            ] + $text)
            ->add('lede', TextareaType::class, ['label' => 'Lede', 'attr' => ['rows' => 3], 'help' => 'One paragraph, no line breaks. It is also the page description search engines show.'] + $text)
            ->add('text', TextareaType::class, ['label' => 'Text', 'attr' => ['rows' => 25, 'data-article-picture-target' => 'text'], 'help' => 'Markdown. Start headings at ## — the title is the page’s only top-level heading.'] + $text)
            ->add('about', TextareaType::class, ['label' => 'About', 'attr' => ['rows' => 5], 'help' => 'Optional. Brands and models from the gear list, one per line: “Roland” or “Roland > SH-200”. A model alone does not include its brand.'] + $text)
            ->add('save', SubmitType::class, ['label' => $options['save_label']]);

        if ($options['with_publish']) {
            $builder->add('publish', SubmitType::class, ['label' => 'Save and publish']);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'allow_extra_fields' => true,
            'with_kind' => false,
            'slug_frozen' => false,
            'with_publish' => false,
            'save_label' => 'Save',
        ]);
        $resolver->setAllowedTypes('with_kind', 'bool');
        $resolver->setAllowedTypes('slug_frozen', 'bool');
        $resolver->setAllowedTypes('with_publish', 'bool');
        $resolver->setAllowedTypes('save_label', 'string');
    }
}
