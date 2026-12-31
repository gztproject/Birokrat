<?php

namespace App\Tests\Unit;

use App\Entity\Organization\Organization;
use App\Entity\Settings\CreateOrganizationSettingsCommand;
use App\Entity\Settings\Modules;
use App\Entity\Settings\OrganizationSettings;
use App\Entity\Settings\UpdateOrganizationSettingsCommand;
use App\Entity\User\User;
use App\Repository\Organization\OrganizationRepository;
use App\Security\OrganizationScope;
use App\Service\Settings\EnabledModules;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The modules an organization can switch on and off, and what a user who
 * works for several organizations gets to see.
 */
class OrganizationModulesTest extends TestCase
{
    public function testAnOrganizationThatNeverChoseHasWhatTheApplicationAlwaysHad(): void
    {
        $settings = $this->settings(null);

        $this->assertSame([Modules::incomingInvoices, Modules::travelExpenses, Modules::lunchExpenses], $settings->getEnabledModules());
        $this->assertFalse($settings->isModuleEnabled(Modules::equipment));
    }

    public function testModulesAreSwitchedOneByOne(): void
    {
        $settings = $this->settings([Modules::equipment, Modules::travelExpenses]);

        $this->assertSame([Modules::travelExpenses, Modules::equipment], $settings->getEnabledModules());
        $this->assertFalse($settings->isModuleEnabled(Modules::incomingInvoices));
        $this->assertFalse($settings->isModuleEnabled(Modules::lunchExpenses));

        // The form is filled with what is on, and what comes back is written down.
        $command = $settings->mapTo(new UpdateOrganizationSettingsCommand());
        $this->assertSame([Modules::travelExpenses, Modules::equipment], $command->enabledModules);
        $command->enabledModules = [];
        $settings->update($command, $this->createMock(User::class));
        $this->assertSame([], $settings->getEnabledModules());
    }

    public function testSettingsWrittenWithoutAWordAboutModulesLeaveThemAlone(): void
    {
        $settings = $this->settings([Modules::equipment]);

        $settings->update(new UpdateOrganizationSettingsCommand(), $this->createMock(User::class));

        $this->assertSame([Modules::equipment], $settings->getEnabledModules());
    }

    public function testWhatIsNotAModuleIsNeverOn(): void
    {
        $settings = $this->settings(['reports', Modules::equipment]);

        $this->assertFalse($settings->isModuleEnabled('reports'));
        $this->assertSame([Modules::equipment], $settings->getEnabledModules());
        $this->assertFalse(Modules::isKnown('reports'));
        $this->assertSame(array_keys(Modules::defaults), Modules::all());
    }

    public function testAnOrganizationWithoutSettingsFollowsTheDefaults(): void
    {
        $bare = $this->createMock(Organization::class);
        $bare->method('getOrganizationSettings')->willReturn(null);

        $this->assertTrue(EnabledModules::organizationHas($bare, Modules::incomingInvoices));
        $this->assertFalse(EnabledModules::organizationHas($bare, Modules::equipment));
        $this->assertFalse(EnabledModules::organizationHas($bare, 'reports'));
    }

    public function testAUserSeesAModuleThatAnyOfTheirOrganizationsHas(): void
    {
        $renter = $this->organization([Modules::equipment]);
        $freelancer = $this->organization([Modules::incomingInvoices]);

        $both = $this->modulesOf([$renter, $freelancer]);
        $this->assertTrue($both->has(Modules::equipment));
        $this->assertTrue($both->has(Modules::incomingInvoices));
        $this->assertFalse($both->has(Modules::travelExpenses));
        $this->assertFalse($both->has('reports'));

        $one = $this->modulesOf([$freelancer]);
        $this->assertFalse($one->has(Modules::equipment));
        $this->assertTrue($one->has(Modules::incomingInvoices));

        // Signed out, or working for nobody: nothing to show.
        $this->assertFalse($this->modulesOf([])->has(Modules::incomingInvoices));
        $this->assertFalse((new EnabledModules(new OrganizationScope($this->createMock(Security::class), $this->createMock(OrganizationRepository::class))))->has(Modules::incomingInvoices));
    }

    /**
     * @param Organization[] $organizations
     */
    private function modulesOf(array $organizations): EnabledModules
    {
        $user = $this->createMock(User::class);
        $user->method('getOrganizations')->willReturn(new ArrayCollection($organizations));
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturn(false);

        return new EnabledModules(new OrganizationScope($security, $this->createMock(OrganizationRepository::class)));
    }

    /**
     * @param string[]|null $enabled
     */
    private function organization(?array $enabled): Organization
    {
        $organization = $this->createMock(Organization::class);
        $organization->method('getOrganizationSettings')->willReturn($this->settings($enabled, $organization));

        return $organization;
    }

    /**
     * @param string[]|null $enabled
     */
    private function settings(?array $enabled, ?Organization $organization = null): OrganizationSettings
    {
        $command = new CreateOrganizationSettingsCommand();
        $command->enabledModules = $enabled;

        return new OrganizationSettings($command, $organization ?? $this->createMock(Organization::class), $this->createMock(User::class));
    }
}
