<?php

namespace App\Service\Organization;

use App\Entity\Settings\MissingOrganizationSettingsException;
use App\Security\OrganizationVoter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Words a MissingOrganizationSettingsException for the person who ran into it:
 * which organization, what is missing and where to set it.
 */
class MissingOrganizationSettingsNotice
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
    }

    public function message(MissingOrganizationSettingsException $exception): string
    {
        return $this->translator->trans($exception->getMessageKey(), [
            '%organization%' => (string) $exception->getOrganization()->getName(),
        ]);
    }

    /** The organization's settings page, or null when this user may not change it. */
    public function settingsUrl(MissingOrganizationSettingsException $exception): ?string
    {
        $organization = $exception->getOrganization();
        if (!$this->authorization->isGranted(OrganizationVoter::EDIT, $organization)) {
            return null;
        }

        return $this->urls->generate('organization_settings_edit', ['id' => $organization->getId()]);
    }

    /**
     * What a page or a dialog needs to show the notice.
     *
     * @return array{message: string, settingsUrl: ?string, settingsLabel: string}
     */
    public function view(MissingOrganizationSettingsException $exception): array
    {
        return [
            'message' => $this->message($exception),
            'settingsUrl' => $this->settingsUrl($exception),
            'settingsLabel' => $this->translator->trans('action.edit_settings'),
        ];
    }
}
