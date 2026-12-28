<?php
/**
 * Continue a paused AI run when its wait is over. For a server cron job:
 *
 *   0 * * * * php /path/to/omeka-s/modules/ExpressAltText/data/scripts/resume.php
 *
 * Not needed when the Cron module runs the "Continue paused AI alt text" task.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

// --omeka=/path is needed only when the module folder is a symbolic link.
$options = getopt('', ['omeka:']);
$omeka = $options['omeka'] ?? dirname(__DIR__, 4);
require $omeka . '/bootstrap.php';

$application = Omeka\Mvc\Application::init(require OMEKA_PATH . '/application/config/application.config.php');
$services = $application->getServiceManager();
$batch = $services->get(ExpressAltText\Service\Batch::class);
// Works in this process, so it does not need Omeka's own PHP path setting.
$strategy = $services->get('Omeka\Job\DispatchStrategy\Synchronous');
echo $batch->resumeIfDue($strategy) ? "A run was continued.\n" : "Nothing to continue.\n";
