<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The admin's "create account" form: one `TextType`, never `EmailType`/`Assert\Email` — the `Email`
 * value object decides, so its message is what the admin sees (AC-6).
 *
 * @extends AbstractType<CreateUserFormData>
 */
final class CreateUserFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', TextType::class, ['label' => 'Email', 'empty_data' => '']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CreateUserFormData::class,
            // A posted `roles[]` is refused, not ignored (the `RegistrationFormType` rule).
            'allow_extra_fields' => false,
            'csrf_protection' => true,
        ]);
    }
}
