<?php

namespace App\EventSubscriber;

use App\Entity\Settings\MissingOrganizationSettingsException;
use App\Service\Organization\MissingOrganizationSettingsNotice;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Turns "this organization has no accounts set for the booking" into a message
 * instead of an error page.
 *
 * Forms catch the exception themselves so the entered data stays on screen; this
 * covers the actions run from a dialog (issue, pay, book), which get the message
 * as JSON, and anything else, which is sent to the settings with a notice.
 */
class MissingOrganizationSettingsSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly MissingOrganizationSettingsNotice $notice,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Ahead of the framework's error logging: an unset preference is not an application error.
        return [KernelEvents::EXCEPTION => ['onKernelException', 16]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        while ($exception !== null && !$exception instanceof MissingOrganizationSettingsException) {
            $exception = $exception->getPrevious();
        }
        if ($exception === null) {
            return;
        }

        $request = $event->getRequest();
        $view = $this->notice->view($exception);

        if ($request->isXmlHttpRequest() || $request->getPreferredFormat() === 'json') {
            $event->setResponse(new JsonResponse(
                ['error' => 'organization_settings_missing'] + $view,
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ));

            return;
        }

        if ($request->hasSession()) {
            $request->getSession()->getFlashBag()->add('warning', $view['message']);
        }
        $event->setResponse(new RedirectResponse($view['settingsUrl'] ?? $this->back($request), Response::HTTP_SEE_OTHER));
    }

    /** For a user who may not change the settings: back where they came from. */
    private function back(Request $request): string
    {
        $referer = (string) $request->headers->get('referer');
        if ($referer !== '' && parse_url($referer, PHP_URL_HOST) === $request->getHost()) {
            return $referer;
        }

        return $this->urls->generate('dashboard_index');
    }
}
