<?php

namespace App\Form\Geography;

use App\Entity\Geography\Post;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A post, picked by typing any part of its code or name.
 *
 * It renders the select of all posts, which the select-typeahead controller turns into a search field,
 * so without scripts the field is still the plain list.
 */
class PostChoiceType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class' => Post::class,
            'choice_label' => 'nameAndCode',
        ]);
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $attr = $view->vars['attr'];
        $attr['data-controller'] = trim(($attr['data-controller'] ?? '').' select-typeahead');
        $attr['data-select-typeahead-no-results-value'] = $this->translator->trans('label.no_matches');
        $view->vars['attr'] = $attr;
    }

    public function getParent(): string
    {
        return EntityType::class;
    }
}
