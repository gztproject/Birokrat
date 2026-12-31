<?php
namespace App\Form\Equipment;

use App\Form\Organization\MemberOrganizationType;
use App\Service\Equipment\SpreadsheetTable;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * A spreadsheet to import and the organization it is imported for.
 */
class SpreadsheetImportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $extensions = array_keys(SpreadsheetTable::EXTENSIONS);
        $builder
        	->add('organization', MemberOrganizationType::class, [
        		'label' => 'label.organization',
        	])
        	->add('file', FileType::class, [
        		'label' => 'label.spreadsheet',
        		'help' => 'help.spreadsheetFile',
        		'constraints' => [
        			new NotBlank(),
        			// The kind of file is checked when it is read: a spreadsheet is not always recognised by its content.
        			new File(maxSize: '5M'),
        		],
        		'attr' => ['accept' => '.'.implode(',.', $extensions)],
        	])
        ;
    }
}
