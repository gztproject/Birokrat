<?php

namespace App\Entity\User;

use App\Entity\Settings\CreateUserSettingsCommand;
use App\Entity\Settings\UpdateUserSettingsCommand;
use App\Entity\Settings\UserSettings;
use App\Entity\Transaction\CreateTransactionCommand;
use App\Entity\Transaction\Transaction;
use App\Entity\TravelExpense\CreateTravelExpenseBundleCommand;
use App\Entity\TravelExpense\CreateTravelExpenseCommand;
use App\Entity\TravelExpense\TravelExpenseBundle;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use App\Entity\Base\AggregateBase;
use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Equipment\EquipmentItem;
use App\Entity\Rental\CreateRentalCommand;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\Rental\Rental;
use App\Entity\Rental\RentalProduct;
use App\Entity\LunchExpense\CreateLunchExpenseBundleCommand;
use App\Entity\LunchExpense\CreateLunchExpenseCommand;
use App\Entity\LunchExpense\LunchExpense;
use App\Entity\LunchExpense\LunchExpenseBundle;
use App\Entity\Organization\Partner;
use App\Entity\Organization\CreatePartnerCommand;
use App\Entity\Organization\CreateOrganizationCommand;
use App\Entity\Organization\Organization;
use App\Entity\Invoice\CreateInvoiceCommand;
use App\Entity\Invoice\Invoice;
use App\Entity\IncomingInvoice\CreateIncomingInvoiceCommand;
use App\Entity\IncomingInvoice\IncomingInvoice;
use App\Entity\TravelExpense\TravelExpense;
use App\Entity\Geography\Country;
use App\Entity\Geography\CreateCountryCommand;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;


#[ORM\Table(name: "app_users")]
#[ORM\UniqueConstraint(name: "UNIQ_APP_USERS_USERNAME", columns: ["username"])]
#[ORM\Entity(repositoryClass: \App\Repository\UserRepository::class)]
class User extends AggregateBase implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const MIN_PASSWORD_LENGTH = 12;

    #[ORM\Column(type: "string", length: 255)]
    private $username;
    
    #[ORM\Column(type: "string", length: 255)]
    private $firstName;
    
    #[ORM\Column(type: "string", length: 255)]
    private $lastName;
    
    #[ORM\Column(type: "string", length: 255)]
    private $password;
    
    #[ORM\Column(type: "array")]
    private $roles;
    
    #[ORM\Column(type: "string", length: 255)]
    #[Assert\NotBlank]
    #[Assert\Email]
    private $email;
    
    #[ORM\Column(type: "string", length: 20, nullable: true)]
    #[ORM\JoinColumn(nullable: true)]
    private $mobile;
    
    #[ORM\Column(type: "string", length: 20, nullable: true)]
    #[ORM\JoinColumn(nullable: true)]
    private $phone;

    #[ORM\Column(type: "boolean")]
    private $isActive;
    
    #[ORM\ManyToMany(targetEntity: \App\Entity\Organization\Organization::class, mappedBy: "users")]
    private $organizations;

    #[ORM\OneToOne(targetEntity: \App\Entity\Settings\UserSettings::class, mappedBy: "user", cascade: ["persist", "remove"])]
    private $userSettings;
    
    #[ORM\Column(type: "string")]
    private $signatureFilename;

    #[ORM\Column(type: "string", length: 255, nullable: true)]
    private $position;

    #[ORM\Column(type: "string", length: 64, nullable: true)]
    private $totpSecret;

    #[ORM\Column(type: "boolean")]
    private $totpEnabled = false;

    #[ORM\Column(type: "integer", nullable: true)]
    private $totpLastUsedSlice;

    #[ORM\Column(type: "integer", options: ["default" => 0])]
    private $totpFailedAttempts = 0;

    #[ORM\Column(type: "datetime_immutable", nullable: true)]
    private $totpLastFailureAt;
    
    /**
     * 
     * @param CreateUserCommand $c
     * @param User $user
     * @param UserPasswordHasherInterface $passwordHasher
     * @return \App\Entity\User\User
     */
    public function __construct(CreateUserCommand $c, User $user, UserPasswordHasherInterface $passwordHasher)
    {
    	parent::__construct($user);
        $this->isActive = true;
        $this->organizations = new ArrayCollection();
        
        $this->username = $c->username;
        $this->email = $c->email;
        $this->firstName = $c->firstName;
        $this->lastName = $c->lastName;
        $this->mobile = $c->mobile;
        $this->phone = $c->phone;
        $this->signatureFilename = $c->signatureFilename;
        $this->position = $c->position ?? null;
        $this->totpEnabled = false;
        
        $this->checkPasswordRequirements($c->password);
        $this->password = $passwordHasher->hashPassword($this, $c->password);
        
        $this->roles = array($c->isRoleAdmin?'ROLE_ADMIN':'ROLE_USER');
                
        return $this;
    }  
    
    public function update(UpdateUserCommand $c, User $user, UserPasswordHasherInterface $passwordHasher)
    {
    	parent::updateBase($user);
    	if($c->username != null && $c->username != $this->username) $this->username = $c->username;
    	if($c->email != null && $c->email != $this->email) $this->email = $c->email;
    	if($c->firstName != null && $c->firstName != $this->firstName) $this->firstName = $c->firstName;
    	if($c->lastName != null && $c->lastName != $this->lastName) $this->lastName = $c->lastName;
    	if($c->mobile != null && $c->mobile != $this->mobile) $this->mobile = $c->mobile;
    	if($c->phone != null && $c->phone != $this->phone) $this->phone = $c->phone;
    	if($c->signatureFilename != null && $c->signatureFilename != $this->signatureFilename) $this->signatureFilename = $c->signatureFilename;
    	if(property_exists($c, 'position') && $c->position !== null && $c->position != $this->position) $this->position = $c->position;
    	
    	if(strlen($c->password) != 0) 
    	{
    		$this->checkPasswordRequirements($c->password);
    		if($passwordHasher->isPasswordValid($this, $c->oldPassword))
    		    $this->password = $passwordHasher->hashPassword($this, $c->password);
    		else throw new \Exception("Old password is incorrect.");
    	}

    	$this->roles = [$c->isRoleAdmin ? 'ROLE_ADMIN' : 'ROLE_USER'];
    }
    
    private function checkPasswordRequirements(string $password)
    {
    	//ToDo: Read this from application settings?
    	$minPasswordLength = self::MIN_PASSWORD_LENGTH;
    	$passwordMustHaveNumbers = true;
    	$passwordMustHaveSpecials = true;
    	
    	if(mb_strlen($password, 'UTF-8') < $minPasswordLength)
    		throw new \Exception(sprintf("The password is too short. It must be at least %d characters long.", $minPasswordLength));
    	
    	if($passwordMustHaveNumbers && preg_match('/\\d/', $password) === 0)
    		throw new \Exception("The password must contain at least one number.");
    	    	
    	if($passwordMustHaveSpecials && preg_match('/[\'\/~`\!@#\$%\^&\*\(\)_\-\+=\{\}\[\]\|;:"\<\>,\.\?\\\]/', $password) === 0)
    		throw new \Exception("The password must contain at least one special character.");
    }
    
    /**
     * 
     * @param CreateUserSettingsCommand $c
     * @param User $user
     * @return UserSettings
     */
    public function CreateUserSettings(CreateUserSettingsCommand $c, User $user): UserSettings
    {
    	parent::updateBase($user);
    	$this->userSettings = new UserSettings($c, $this, $user);
    	return $this->userSettings;
    }
    
    /**
     * 
     * @param UpdateUserSettingsCommand $c
     * @param UserSettings $settings
     * @param User $user
     * @throws \Exception
     * @return UserSettings
     */
    public function updateUserSettings(UpdateUserSettingsCommand $c, UserSettings $settings, User $user): UserSettings
    {
    	if($this->userSettings != $settings)
    		throw new \Exception("Can't update settings that are not mine.");
    		parent::updateBase($user);
    		$this->userSettings->update($c, $user);
    		return $this->userSettings;
    }
    
    /**
     * 
     * @param Organization $organization
     * @param User $user
     * @return self
     */
    public function addOrganization(Organization $organization, User $user): self
    {
    	parent::updateBase($user);
    	if (!$this->organizations->contains($organization)) {
    		$this->organizations[] = $organization;
    		$organization->addUser($this, $user);
    	}
    	
    	return $this;
    }
    
    /**
     * 
     * @param Organization $organization
     * @param User $user
     * @return self
     */
    public function removeOrganization(Organization $organization, User $user): self
    {
    	parent::updateBase($user);
    	if ($this->organizations->contains($organization)) {
    		$this->organizations->removeElement($organization);
    		$organization->removeUser($this, $user);
    	}
    	
    	return $this;
    }    
    
    /**
     *
     * @param object $to
     * @return object
     */
    public function mapTo(object $to): object
    {
    	if ($to instanceof UpdateUserCommand)
    	{
    		$reflect = new \ReflectionClass($this);
    		$props  = $reflect->getProperties();
    		foreach($props as $prop)
    		{
    			$name = $prop->getName();
    			if(property_exists($to, $name))
    			{
    				$to->$name = $this->$name;
    			}
    		}
    		$to->isRoleAdmin = $this->getIsRoleAdmin();
    		$to->password = "";
    	}
    	else
    	{
    		throw(new \Exception('cant map ' . get_class($this) . ' to ' . get_class($to)));    		
    	}
    	return $to;
    }
    
    /*
     * *****************************************************************
     * Entity creators (everything should be created by a user)
     * *****************************************************************
     */
    
    /**
     * Creates a new User.
     * @param CreateUserCommand $c
     * @param UserPasswordHasherInterface $passwordHasher
     * @return User New user
     */
    public function createUser(CreateUserCommand $c, UserPasswordHasherInterface $passwordHasher): User
    {
        return new User($c, $this, $passwordHasher);
    }
    
    /**
     * Creates a new invoice.
     * @param CreateInvoiceCommand $c
     * @return Invoice
     */
    public function createInvoice(CreateInvoiceCommand $c): Invoice
    {
    	return new Invoice($c, $this);
    }
    
    /**
     * Creates a new IncomingInvoice.
     * @param CreateIncomingInvoiceCommand $c
     * @return IncomingInvoice
     */
    public function createIncomingInvoice(CreateIncomingInvoiceCommand $c): IncomingInvoice
    {
    	return new IncomingInvoice($c, $this);
    }
    
    /**
     * Creates a new travelExpense.
     * @param CreateTravelExpenseCommand $c
     * @return TravelExpense
     */
    public function createTravelExpense(CreateTravelExpenseCommand $c): TravelExpense
    {
    	return new TravelExpense($c, $this);
    }
    
    /**
     * Creates a new travelExpenseBundle.
     * @param CreateTravelExpenseBundleCommand $c
     * @return TravelExpenseBundle
     */
    public function createTravelExpenseBundle(CreateTravelExpenseBundleCommand $c): TravelExpenseBundle
    {
    	return new TravelExpenseBundle($c, $this);
    }
    
    /**
     * 
     * @param CreateCountryCommand $c
     * @return Country
     */
    public function createCountry(CreateCountryCommand $c): Country
    {
    	return new Country($c, $this);
    }
    
    /**
     * 
     * @param CreateOrganizationCommand $c
     * @return Organization
     */
    public function createOrganization(CreateOrganizationCommand $c): Organization
    {
    	return new Organization($c, $this);
    }
    
    /**
     * 
     * @param CreatePartnerCommand $c
     * @return Partner
     */
    public function createPartner(CreatePartnerCommand $c): Partner
    {
    	return new Partner($c, $this);
    }
    
    /**
     * Creates a new lunchExpense.
     * @param CreateLunchExpenseCommand $c
     * @return LunchExpense
     */
    public function createLunchExpense(CreateLunchExpenseCommand $c): LunchExpense
    {
    	return new LunchExpense($c, $this);
    }
    
    /**
     * Creates a new lunchExpenseBundle.
     * @param CreateLunchExpenseBundleCommand $c
     * @return LunchExpenseBundle
     */
    public function createLunchExpenseBundle(CreateLunchExpenseBundleCommand $c): LunchExpenseBundle
    {
    	return new LunchExpenseBundle($c, $this);
    }
    
    /**
     * Enters a piece of equipment in the register.
     * @param CreateEquipmentItemCommand $c
     * @return EquipmentItem
     */
    public function createEquipmentItem(CreateEquipmentItemCommand $c): EquipmentItem
    {
    	return new EquipmentItem($c, $this);
    }
    
    /**
     * Adds an item to the rental price list.
     * @param CreateRentalProductCommand $c
     * @return RentalProduct
     */
    public function createRentalProduct(CreateRentalProductCommand $c): RentalProduct
    {
    	return new RentalProduct($c, $this);
    }
    
    /**
     * Creates a new rental, as a quote.
     * @param CreateRentalCommand $c
     * @return Rental
     */
    public function createRental(CreateRentalCommand $c): Rental
    {
    	return new Rental($c, $this);
    }
    
    /**
     * Creates a new transaction without a document (only description).
     * @param CreateTransactionCommand $c
     * @return Transaction
     */
    public function createTransactionWithDescription(CreateTransactionCommand $c): Transaction
    {
    	return new Transaction($c, $this, null);
    }
    
    
    /*
     * ***************************************************************
     * Getters (Needed by Symfony)
     * ***************************************************************
     */
    
    public function getUsername(): ?string
    {
        return $this->username;        
    }
        
    public function getFirstName(): ?string
    {
        return $this->firstName;
    }   
    
    public function getLastName(): ?string
    {
        return $this->lastName;
    }    
        
    public function getFullname(): ?string
    {
        return $this->firstName . " " . $this->lastName;
    }
    
    public function getPlainPassword(): ?string
    {
        return null;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }
    
    public function getEmail(): ?string
    {
        return $this->email;
    }
    
    public function getMobile(): ?string
    {
        return $this->mobile;
    }
    
    public function getPhone(): ?string
    {
        return $this->phone;
    }
    
    public function getPosition(): ?string
    {
    	return $this->position;
    }

    public function isTotpEnabled(): bool
    {
    	return (bool) $this->totpEnabled;
    }

    public function getTotpSecret(): ?string
    {
    	return $this->totpSecret;
    }

    public function enableTotp(string $secret, int $usedSlice): void
    {
    	$this->totpSecret = $secret;
    	$this->totpEnabled = true;
    	$this->totpLastUsedSlice = $usedSlice;
    	$this->totpFailedAttempts = 0;
    	$this->totpLastFailureAt = null;
    }

    public function disableTotp(): void
    {
    	$this->totpSecret = null;
    	$this->totpEnabled = false;
    	$this->totpLastUsedSlice = null;
    	$this->totpFailedAttempts = 0;
    	$this->totpLastFailureAt = null;
    }

    public function getTotpFailedAttempts(): int
    {
    	return (int) $this->totpFailedAttempts;
    }

    public function getTotpLastFailureAt(): ?\DateTimeImmutable
    {
    	return $this->totpLastFailureAt;
    }

    /**
     * Marks the time slice of an accepted code as used. Returns false when that
     * slice, or a later one, was already used.
     */
    public function consumeTotpSlice(int $slice): bool
    {
    	if ($this->totpLastUsedSlice !== null && $slice <= (int) $this->totpLastUsedSlice) {
    		return false;
    	}
    	$this->totpLastUsedSlice = $slice;
    	$this->totpFailedAttempts = 0;
    	$this->totpLastFailureAt = null;

    	return true;
    }

    public function recordTotpFailure(\DateTimeImmutable $at): void
    {
    	$this->totpFailedAttempts = $this->getTotpFailedAttempts() + 1;
    	$this->totpLastFailureAt = $at;
    }

    public function getIsActive(): ?bool
    {
        return $this->isActive;
    }
    
    public function getRoles(): array
    {
        if($this->roles == null)            
            return array('ROLE_USER');
        return $this->roles;
    }
    
    public function isEnabled()
    {
        return $this->isActive;
    }
        
    public function getIsRoleAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->getRoles());
    }
    
    /**
     * @return Collection|Organization[]
     */
    public function getOrganizations(): Collection
    {
        return $this->organizations;
    }

    public function belongsTo(?Organization $organization): bool
    {
        if ($organization === null) {
            return false;
        }
        if ($this->getIsRoleAdmin()) {
            return true;
        }
        $id = $organization->getId()->toString();
        foreach ($this->organizations as $own) {
            if ($own->getId()->toString() === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ids of the user's organizations, narrowed to $requestedId when the user belongs to it.
     * An id the user does not belong to is ignored rather than trusted.
     * Administrators may filter to any requested id; with no filter they keep membership ids
     * (callers that need every company must load all organizations separately).
     *
     * @return string[]
     */
    public function getOrganizationIdsFilteredBy(?string $requestedId): array
    {
        if ($this->getIsRoleAdmin() && $requestedId !== null && $requestedId !== '') {
            return [strtolower($requestedId)];
        }
        $ids = [];
        foreach ($this->organizations as $own) {
            $ids[] = $own->getId()->toString();
        }
        if ($requestedId !== null && in_array(strtolower($requestedId), $ids, true)) {
            return [strtolower($requestedId)];
        }

        return $ids;
    }
    

    public function getUserSettings(): ?UserSettings
    {
        return $this->userSettings;
    }
    
    public function getSignatureFilename(): ?string
    {
    	return $this->signatureFilename;
    }
    
    public function __toString(): string
    {
    	return $this->username.": ".$this->getFullname();
    }

    
    
    /*
     * ********************************************************************
     * Stuff needed by UserInterface
     * ********************************************************************
     */     
        
    public function eraseCredentials(): void
    {
    	return;
    }
    
    public function getUserIdentifier(): string
    {
        return $this->username;
    }
    
    public function getSalt()
    {
    	return;
    }
}
