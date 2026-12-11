<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Form;

use App\Domain\Directory\ValueObject\ProviderKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The place form, for create and edit (ADR-0036). Plain array data, every value a raw string: the
 * value objects are the only bound, so there are **no `Length`/`Regex` constraints**, and every text
 * field has **`trim: false`** (Symfony's trim strips control characters, laundering `"Sound
 * Garage\0"` into a valid name — ADR-0029's footgun).
 *
 * - **Coordinates are `TextType`, rendered `type="number"`** — never `NumberType`, whose locale
 *   transformer would be a second parser in front of `GeoPoint::fromInput()` (AC-12: `57,7` and `1e1`
 *   must reach the VO and get its message).
 * - **`kind` is an expanded `ChoiceType`**: a tampered value is refused here, with the failure
 *   contract's wording, before the handler's `InvalidProviderKind` could say the same.
 * - **`allow_extra_fields`**: a posted `owner_id` is ignored, not a 422 — the owner comes only from
 *   the session.
 * - **The pin picker's targets live here, in the type's `attr`** (directory-pin-picker), so they
 *   travel with the field wherever it is rendered. (A `form_row(…, {attr: …})` would also work:
 *   `FormRenderer` merges `attr` with `array_replace`, it does not replace it.)
 * - Each contact channel has its own "show" tick, unticked by default (D-8).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class ServiceProviderFormType extends AbstractType
{
    public const string KIND_INVALID = 'Choose studio, rehearsal space or shop.';
    private const string SHOW = "Show on my place's page";

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = ['required' => false, 'empty_data' => '', 'trim' => false];
        $kinds = [];
        foreach (ProviderKind::cases() as $kind) {
            $kinds[$kind->label()] = $kind->value;
        }

        $builder
            ->add('kind', ChoiceType::class, ['label' => 'Kind', 'choices' => $kinds, 'expanded' => true, 'invalid_message' => self::KIND_INVALID])
            ->add('name', TextType::class, ['label' => 'Name'] + $text)
            ->add('description', TextareaType::class, ['label' => 'Description'] + $text)
            ->add('address', TextType::class, ['label' => 'Address'] + $text)
            ->add('latitude', TextType::class, ['label' => 'Latitude', 'attr' => ['step' => 'any', 'min' => '-90', 'max' => '90', 'inputmode' => 'decimal', 'data-pin-picker-target' => 'latitude', 'data-action' => 'change->pin-picker#sync']] + $text)
            ->add('longitude', TextType::class, ['label' => 'Longitude', 'attr' => ['step' => 'any', 'min' => '-180', 'max' => '180', 'inputmode' => 'decimal', 'data-pin-picker-target' => 'longitude', 'data-action' => 'change->pin-picker#sync']] + $text)
            ->add('phone', TextType::class, ['label' => 'Phone'] + $text)
            ->add('show_phone', CheckboxType::class, ['label' => self::SHOW, 'required' => false])
            ->add('telegram', TextType::class, ['label' => 'Telegram username'] + $text)
            ->add('show_telegram', CheckboxType::class, ['label' => self::SHOW, 'required' => false])
            ->add('website', TextType::class, ['label' => 'Website'] + $text)
            ->add('show_website', CheckboxType::class, ['label' => self::SHOW, 'required' => false])
            ->add('save', SubmitType::class, ['label' => $options['save_label']]);

        // "Save and publish" only where it would do something: a published place is already public.
        if (!$options['published']) {
            $builder->add('publish', SubmitType::class, ['label' => 'Save and publish']);
        }
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        // `type` is a widget variable, not an attribute: setting it in `attr` would print it twice.
        $view['latitude']->vars['type'] = 'number';
        $view['longitude']->vars['type'] = 'number';
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'allow_extra_fields' => true,
            'save_label' => 'Save draft',
            'published' => false,
        ]);
        $resolver->setAllowedTypes('save_label', 'string');
        $resolver->setAllowedTypes('published', 'bool');
    }
}
