<?php
namespace App\Form\Rental;

use App\Entity\Organization\Partner;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Form\Organization\MemberOrganizationType;
use App\Repository\Organization\PartnerRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

class RentalProductType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $price = static fn (string $label, bool $required = false, ?string $help = null) => [
        	'label' => $label,
        	'required' => $required,
        	'scale' => 2,
        	'help' => $help,
        	'constraints' => $required ? [new NotBlank(), new GreaterThanOrEqual(0)] : [new GreaterThanOrEqual(0)],
        ];

        $builder
        	->add('organization', MemberOrganizationType::class, [
        		'label' => 'label.organization',
        		// A price-list item stays with the organization it was entered for.
        		'disabled' => $options['organization_locked'],
        	])
        	->add('name', TextType::class, [
        		'label' => 'label.name',
        		'constraints' => [new NotBlank(), new Length(max: 255)],
        	])
        	->add('supplier', EntityType::class, [
        		'class' => Partner::class,
        		'query_builder' => function (PartnerRepository $repository) {
        			return $repository->suppliersRecentFirstQueryBuilder();
        		},
        		'choice_label' => 'name',
        		'required' => false,
        		'placeholder' => 'label.ownEquipment',
        		'label' => 'label.hiredFrom',
        		'help' => 'help.hiredFrom',
        	])
        	->add('unit', TextType::class, [
        		'label' => 'label.unit',
        		'constraints' => [new NotBlank(), new Length(max: 5)],
        	])
        	->add('perDay', CheckboxType::class, [
        		'label' => 'label.chargedPerDay',
        		'required' => false,
        		'help' => 'help.chargedPerDay',
        	])
        	->add('quantity', IntegerType::class, [
        		'label' => 'label.rentableQuantity',
        		'required' => false,
        		'help' => 'help.rentableQuantity',
        		'constraints' => [new GreaterThanOrEqual(0)],
        		'attr' => ['min' => 0],
        	])
        	->add('replacementValue', NumberType::class, $price('label.replacementValue'))
        	->add('priceFirstDay', NumberType::class, $price('label.priceFirstDay', true))
        	->add('priceExtraDay', NumberType::class, $price('label.priceExtraDay', false, 'help.priceExtraDay'))
        	->add('supplierPriceFirstDay', NumberType::class, $price('label.supplierPriceFirstDay'))
        	->add('supplierPriceExtraDay', NumberType::class, $price('label.supplierPriceExtraDay'))
        	->add('note', TextareaType::class, [
        		'label' => 'label.note',
        		'required' => false,
        		'constraints' => [new Length(max: 512)],
        		'attr' => ['rows' => 2],
        	])
        	->add('active', CheckboxType::class, [
        		'label' => 'label.onPriceList',
        		'required' => false,
        	])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
        	'data_class' => CreateRentalProductCommand::class,
        	'organization_locked' => false,
        ]);
        $resolver->setAllowedTypes('organization_locked', 'bool');
    }
}
