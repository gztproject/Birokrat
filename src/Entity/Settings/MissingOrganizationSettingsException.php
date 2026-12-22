<?php

namespace App\Entity\Settings;

use App\Entity\Organization\Organization;

/**
 * A document cannot be booked because its organization has not chosen the
 * accounts (or the travel rate) the booking needs. This is something the user
 * can put right in the organization's settings, so it is reported to them as a
 * message rather than as a failure of the application.
 */
class MissingOrganizationSettingsException extends \LogicException
{
    public const KONTOS = 'kontos';
    public const TRAVEL_RATE = 'travel_rate';
    public const LUNCH_VALUE = 'lunch_value';

    private function __construct(
        private readonly Organization $organization,
        private readonly string $missing,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function kontos(Organization $organization): self
    {
        return new self($organization, self::KONTOS, 'The organization has no konto preferences for this booking.');
    }

    public static function travelRate(Organization $organization): self
    {
        return new self($organization, self::TRAVEL_RATE, 'The organization has no default travel expense rate.');
    }

    /** Meals are created automatically for travel days, but no meal allowance is set. */
    public static function lunchValue(Organization $organization): self
    {
        return new self($organization, self::LUNCH_VALUE, 'The organization creates meals automatically but has no meal allowance.');
    }

    public function getOrganization(): Organization
    {
        return $this->organization;
    }

    /** One of the class constants: which setting is missing. */
    public function getMissing(): string
    {
        return $this->missing;
    }

    public function getMessageKey(): string
    {
        return 'organization.settings_missing.'.$this->missing;
    }
}
