<?php
namespace App\Form\Rental;

use App\Entity\Organization\Partner;
use App\Entity\Rental\CreateRentalCommand;
use App\Entity\Rental\RentalProduct;
use App\Form\Organization\MemberOrganizationType;
use App\Form\Type\DateTimePickerType;
use App\Repository\Organization\PartnerRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class RentalType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
        	->add('organization', MemberOrganizationType::class, [
        		'label' => 'label.organization',
        		// A rental stays with the organization it was written for: its lines come from that price list.
        		'disabled' => $options['organization_locked'],
        	])
        	->add('client', EntityType::class, [
        		'class' => Partner::class,
        		'query_builder' => function (PartnerRepository $repository) {
        			return $repository->clientsRecentFirstQueryBuilder();
        		},
        		'choice_label' => 'name',
        		'label' => 'label.client',
        		'constraints' => [new NotBlank()],
        	])
        	->add('title', TextType::class, [
        		'label' => 'label.rentalTitle',
        		'required' => false,
        		'constraints' => [new Length(max: 255)],
        	])
        	->add('dateFrom', DateTimePickerType::class, [
        		'label' => 'label.rentalFrom',
        		'constraints' => [new NotBlank()],
        	])
        	->add('dateTo', DateTimePickerType::class, [
        		'label' => 'label.rentalTo',
        		'constraints' => [new NotBlank()],
        	])
        	->add('lineCommands', CollectionType::class, [
        		'entry_type' => RentalLineType::class,
        		'entry_options' => ['label' => false, 'products' => $options['products']],
        		'allow_add' => true,
        		'allow_delete' => true,
        		'label' => false,
        		'by_reference' => false,
        		'constraints' => [new Count(min: 1, minMessage: 'rental.needs_a_line')],
        	])
        	->add('discount', NumberType::class, [
        		'label' => 'label.discount',
        		'required' => false,
        		'scale' => 2,
        		'constraints' => [new Range(min: 0, max: 100)],
        	])
        	->add('note', TextareaType::class, [
        		'label' => 'label.note',
        		'required' => false,
        		'constraints' => [new Length(max: 1000)],
        		'attr' => ['rows' => 2],
        	])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
        	'data_class' => CreateRentalCommand::class,
        	'organization_locked' => false,
        	'products' => [],
        ]);
        $resolver->setAllowedTypes('organization_locked', 'bool');
        $resolver->setAllowedTypes('products', RentalProduct::class.'[]');
    }
}
