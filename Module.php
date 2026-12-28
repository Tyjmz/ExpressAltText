<?php
namespace ExpressAltText;

use ExpressAltText\Controller\AdminController;
use ExpressAltText\Controller\AiController;
use ExpressAltText\Service\AiSettings;
use ExpressAltText\Service\Batch;
use Laminas\EventManager\EventInterface;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Module\AbstractModule;

// Omeka S does not autoload a module's classes while it is being installed,
// upgraded or, when inactive, uninstalled.
require_once __DIR__ . '/src/Service/AiSettings.php';
require_once __DIR__ . '/src/Service/Batch.php';

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function install(ServiceLocatorInterface $services)
    {
        Batch::createTables($services->get('Omeka\Connection'));
    }

    public function upgrade($oldVersion, $newVersion, ServiceLocatorInterface $services)
    {
        // The first version with AI drafts. Existing reviews are not touched.
        if (version_compare($oldVersion, '1.2.0', '<')) {
            Batch::createTables($services->get('Omeka\Connection'));
        }
    }

    public function uninstall(ServiceLocatorInterface $services)
    {
        Batch::dropTables($services->get('Omeka\Connection'));
        // Removes the saved API keys. Human reviews stay, as before.
        $services->get('Omeka\Settings')->delete(AiSettings::KEY);
    }

    /** Let the optional Cron module continue paused AI runs. */
    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        $sharedEventManager->attach('Cron\Job\CronTasks', 'cron.execute', function (EventInterface $event) {
            if ($event->getParam('task_id') !== 'express_alt_text_resume') {
                return;
            }
            $this->getServiceLocator()->get(Batch::class)->resumeIfDue();
            $event->setParam('handled', true);
        });
    }

    public function onBootstrap(MvcEvent $event)
    {
        parent::onBootstrap($event);

        $services = $this->getServiceLocator();
        $acl = $services->get('Omeka\Acl');
        // Omeka's dispatch authorization checks controller ACL permissions.
        // Grant access only to global administrators; all other roles remain denied.
        $acl->allow('global_admin', AdminController::class, 'index');
        $acl->allow('global_admin', AiController::class);

        // Run before Omeka's controller authorization listener. A restricted
        // request to this module receives a real HTTP 403 instead of an
        // uncaught PermissionDeniedException rendered as HTTP 500.
        $event->getApplication()->getEventManager()->attach(
            MvcEvent::EVENT_DISPATCH,
            function (MvcEvent $dispatchEvent) use ($services) {
                $routeMatch = $dispatchEvent->getRouteMatch();
                if (!$routeMatch || !in_array($routeMatch->getMatchedRouteName(),
                    ['express-alt-text-dashboard', 'express-alt-text-ai'], true)) {
                    return;
                }

                $identity = $services->get('Omeka\AuthenticationService')->getIdentity();
                if ($identity && method_exists($identity, 'getRole')
                    && $identity->getRole() === 'global_admin') {
                    return;
                }

                $response = $dispatchEvent->getResponse();
                $response->setStatusCode(403);
                $response->getHeaders()->addHeaderLine('Content-Type', 'text/html; charset=utf-8');
                $response->getHeaders()->addHeaderLine('Cache-Control', 'no-store');
                $response->setContent('<!doctype html><html lang="en"><head><meta charset="utf-8">'
                    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                    . '<title>Access denied — ExpressAltText</title></head><body><main>'
                    . '<h1>Access denied</h1><p>Your account does not have permission to use '
                    . 'ExpressAltText. Please contact a site administrator if you need access.</p>'
                    . '</main></body></html>');
                $dispatchEvent->setResponse($response);
                $dispatchEvent->stopPropagation(true);
                return $response;
            },
            2000
        );
    }
}
