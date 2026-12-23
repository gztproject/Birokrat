<?php 
namespace App\Form\TravelExpense;

use App\Form\Geography\PostChoiceType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use App\Entity\Geography\Post;
use App\Entity\TravelExpense\CreateTravelStopCommand;
use Symfony\Component\Form\Extension\Core\Type\NumberType;

class TravelStopType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
    	$builder  
        	->add('stopOrder', NumberType::class, array(
      			'label' => false,
        		'attr' => ['class' => 'form-control StopOrder'],
        	))
            ->add('post', PostChoiceType::class, array(
                // The distance lookup geocodes a stop by its bare place name.
                'choice_attr' => static fn (Post $post): array => ['data-name' => (string) $post->getName()],
           		'label' => false,    
            	'attr' => ['class' => 'form-control'],
            ))
            ->add('distanceFromPrevious', NumberType::class, array(
            		'label' => false,
            		'attr' => ['class' => 'form-control'],
            ))
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(array(
        	'data_class' => CreateTravelStopCommand::class,
        ));
    }
}
