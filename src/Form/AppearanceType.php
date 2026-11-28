<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Theme;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Language and theme of the interface, apart from the account form: no password needed to change them.
 *
 * @extends AbstractType<array<string, mixed>>
 */
class AppearanceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('theme', EnumType::class, [
                'class' => Theme::class,
                'label' => 'appearance.theme',
                'expanded' => true,
                'choice_label' => static fn (Theme $theme): string => 'appearance.theme_'.$theme->value,
            ])
            ->add('locale', ChoiceType::class, [
                'label' => 'appearance.language',
                'help' => 'appearance.language_help',
                'required' => false,
                'placeholder' => false,
                // the languages in their own names, so anyone finds theirs
                'choices' => ['appearance.language_auto' => '', 'English' => 'en', 'Deutsch' => 'de'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }
}
