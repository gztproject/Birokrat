<?php
namespace App\Form\Rental;

use App\Entity\Rental\CreateRentalLineCommand;
use App\Entity\Rental\RentalProduct;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class RentalLineType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
        	->add('product', EntityType::class, [
        		'class' => RentalProduct::class,
        		'choices' => $options['products'],
        		'choice_label' => static fn (RentalProduct $product) => $product->isCrossRent()
        			? $product->getName().' ('.($product->getSupplier()->getShortName() ?: $product->getSupplier()->getName()).')'
        			: $product->getName(),
        		// What the script copies into the line when the item is picked (rental-form_controller.js).
        		'choice_attr' => static fn (RentalProduct $product) => [
        			'data-name' => $product->getName(),
        			'data-unit' => $product->getUnit(),
        			'data-per-day' => $product->isPerDay() ? '1' : '0',
        			'data-first' => number_format($product->getPriceFirstDay(), 2, '.', ''),
        			'data-extra' => $product->getPriceExtraDay() === null ? '' : number_format($product->getPriceExtraDay(), 2, '.', ''),
        			'data-stock' => $product->getQuantity() === null ? '' : (string) $product->getQuantity(),
        			'data-organization' => $product->getOrganization()->getId()->toString(),
        		],
        		'required' => false,
        		'placeholder' => 'label.freeLine',
        		'label' => false,
        	])
        	->add('name', TextType::class, [
        		'label' => false,
        		'required' => false,
        		'constraints' => [new Length(max: 255)],
        	])
        	->add('quantity', NumberType::class, [
        		'label' => false,
        		'scale' => 2,
        		'constraints' => [new NotBlank(), new GreaterThan(0)],
        	])
        	->add('unit', TextType::class, [
        		'label' => false,
        		'required' => false,
        		'constraints' => [new Length(max: 5)],
        	])
        	->add('priceFirstDay', NumberType::class, [
        		'label' => false,
        		'required' => false,
        		'scale' => 2,
        		'constraints' => [new GreaterThanOrEqual(0)],
        	])
        	->add('priceExtraDay', NumberType::class, [
        		'label' => false,
        		'required' => false,
        		'scale' => 2,
        		'constraints' => [new GreaterThanOrEqual(0)],
        	])
        	->add('discount', NumberType::class, [
        		'label' => false,
        		'required' => false,
        		'scale' => 2,
        		'constraints' => [new Range(min: 0, max: 100)],
        	])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
        	'data_class' => CreateRentalLineCommand::class,
        	'products' => [],
        ]);
        $resolver->setAllowedTypes('products', RentalProduct::class.'[]');
    }
}
