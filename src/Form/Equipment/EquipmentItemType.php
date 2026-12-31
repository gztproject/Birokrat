<?php
namespace App\Form\Equipment;

use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Rental\RentalProduct;
use App\Form\Organization\MemberOrganizationType;
use App\Form\Type\DateTimePickerType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class EquipmentItemType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
        	->add('organization', MemberOrganizationType::class, [
        		'label' => 'label.organization',
        		// Equipment stays with the organization it was entered for.
        		'disabled' => $options['organization_locked'],
        	])
        	->add('inventoryNumber', TextType::class, [
        		'label' => 'label.inventoryNumber',
        		'required' => false,
        		'constraints' => [new Length(max: 30)],
        	])
        	->add('manufacturer', TextType::class, [
        		'label' => 'label.manufacturer',
        		'required' => false,
        		'constraints' => [new Length(max: 100)],
        	])
        	->add('model', TextType::class, [
        		'label' => 'label.model',
        		'constraints' => [new NotBlank(), new Length(max: 255)],
        	])
        	->add('serialNumber', TextType::class, [
        		'label' => 'label.serialNumber',
        		'required' => false,
        		'constraints' => [new Length(max: 100)],
        	])
        	->add('category', TextType::class, [
        		'label' => 'label.category',
        		'required' => false,
        		'constraints' => [new Length(max: 100)],
        		// "list" names the categories already in use (dashboard/equipment/_form.html.twig).
        		'attr' => ['list' => 'equipment-categories', 'autocomplete' => 'off'],
        	])
        	->add('quantity', IntegerType::class, [
        		'label' => 'label.quantity',
        		'constraints' => [new NotBlank(), new GreaterThanOrEqual(1)],
        		'attr' => ['min' => 1],
        	])
        	->add('purchaseDate', DateTimePickerType::class, [
        		'label' => 'label.purchaseDate',
        		'required' => false,
        	])
        	->add('purchasePrice', NumberType::class, [
        		'label' => 'label.purchasePrice',
        		'required' => false,
        		'scale' => 2,
        		'constraints' => [new GreaterThanOrEqual(0)],
        	])
        	->add('depreciationRate', NumberType::class, [
        		'label' => 'label.depreciationRate',
        		'required' => false,
        		'scale' => 2,
        		'help' => 'help.depreciationRate',
        		'constraints' => [new Range(min: 0, max: 100)],
        	])
        	->add('rentalProduct', EntityType::class, [
        		'class' => RentalProduct::class,
        		'choices' => $options['products'],
        		'choice_label' => 'name',
        		'required' => false,
        		'placeholder' => 'label.notRented',
        		'label' => 'label.rentedAs',
        	])
        	->add('note', TextareaType::class, [
        		'label' => 'label.note',
        		'required' => false,
        		'constraints' => [new Length(max: 512)],
        		'attr' => ['rows' => 2],
        	])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
        	'data_class' => CreateEquipmentItemCommand::class,
        	'organization_locked' => false,
        	'products' => [],
        ]);
        $resolver->setAllowedTypes('organization_locked', 'bool');
        $resolver->setAllowedTypes('products', RentalProduct::class.'[]');
    }
}
