<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Form;

use App\Domain\Directory\Exception\InvalidPrice;
use App\Domain\Directory\ValueObject\Currency;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One room of a place, for add and edit (ADR-0037 D8). The place form's rules, unchanged: plain array
 * data, every value a raw string, **no constraints** (the value objects are the only bound) and
 * **`trim: false`** on every text field (Symfony's trim strips control characters, laundering
 * `"Live room\0"` into a valid name).
 *
 * - **Size, capacity and amount are `TextType`**, never `IntegerType`/`NumberType`: a transformer
 *   would be a second parser in front of `RoomArea`/`RoomCapacity`/`Price` (AC-19: `12.5` and `1e3`
 *   must reach the VO and get its message).
 * - **`currency` is a `ChoiceType` over Directory's own `Currency`**: a tampered value is refused
 *   here, with the failure contract's wording, before the handler's `InvalidPrice` says the same.
 * - **`allow_extra_fields`**: a posted `id`/`room_id` is ignored — the room comes only from the route.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class RoomFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = ['required' => false, 'empty_data' => '', 'trim' => false];
        $currencies = [];
        foreach (Currency::cases() as $currency) {
            $currencies[$currency->value] = $currency->value;
        }

        $builder
            ->add('name', TextType::class, ['label' => 'Name'] + $text)
            ->add('area', TextType::class, ['label' => 'Size (m²)', 'attr' => ['inputmode' => 'numeric']] + $text)
            ->add('capacity', TextType::class, ['label' => 'Capacity (people)', 'attr' => ['inputmode' => 'numeric']] + $text)
            ->add('rate', TextType::class, ['label' => 'Hourly rate', 'attr' => ['inputmode' => 'decimal']] + $text)
            ->add('currency', ChoiceType::class, [
                'label' => 'Currency',
                'choices' => $currencies,
                // One wording: the handler's refusal for the same tampering (failure contract).
                'invalid_message' => InvalidPrice::unsupportedCurrency()->getMessage(),
            ])
            ->add('equipment', TextareaType::class, ['label' => 'Equipment (one item per line)'] + $text)
            ->add('save', SubmitType::class, ['label' => 'Save']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['allow_extra_fields' => true]);
    }
}
