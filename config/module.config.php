<?php
namespace ExpressAltText;

use ExpressAltText\Ai\Client;
use ExpressAltText\Controller\AdminController;
use ExpressAltText\Controller\AiController;
use ExpressAltText\Service\AiSettings;
use ExpressAltText\Service\Batch;

return [
    // To keep API keys out of the database, set them in Omeka's
    // config/local.config.php instead of on the AI settings page:
    // 'express_alt_text' => ['api_keys' => ['anthropic' => '...']],
    'express_alt_text' => [
        'api_keys' => [
            'openai' => null,
            'anthropic' => null,
            'gemini' => null,
            'local' => null,
        ],
    ],
    'service_manager' => [
        'factories' => [
            AiSettings::class => function ($container) {
                return new AiSettings(
                    $container->get('Omeka\Settings'),
                    $container->get('Config')['express_alt_text']['api_keys'] ?? []
                );
            },
            Batch::class => function ($container) {
                return new Batch($container->get('Omeka\Connection'), $container->get('Omeka\Job\Dispatcher'));
            },
            Client::class => function ($container) {
                return new Client(function () use ($container) {
                    return $container->get('Omeka\HttpClient');
                });
            },
        ],
    ],
    // Used by the optional Cron module.
    'cron_tasks' => [
        'express_alt_text_resume' => [
            'label' => 'Continue paused AI alt text', // @translate
            'module' => 'ExpressAltText',
            'frequencies' => ['hourly', 'daily'],
            'default_frequency' => 'hourly',
        ],
    ],
    'controllers' => [
        'factories' => [
            AdminController::class => function ($container) {
                return new AdminController(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\EntityManager'),
                    $container->get('Omeka\Acl'),
                    $container->get('Omeka\AuthenticationService'),
                    $container->get('Omeka\Settings')
                );
            },
            AiController::class => function ($container) {
                return new AiController(
                    $container->get('Omeka\ApiManager'),
                    $container->get('Omeka\EntityManager'),
                    $container->get('Omeka\Acl'),
                    $container->get('Omeka\Settings'),
                    $container->get(AiSettings::class),
                    $container->get(Batch::class),
                    $container->get(Client::class)
                );
            },
        ],
    ],
    'router' => [
        'routes' => [
            // A dedicated, absolute route avoids relying on the admin child-route merge.
            'express-alt-text-dashboard' => [
                'type' => 'Literal',
                'priority' => 1000,
                'options' => [
                    'route' => '/admin/express-alt-text',
                    'defaults' => [
                        'controller' => AdminController::class,
                        'action' => 'index',
                    ],
                ],
            ],
            'express-alt-text-ai' => [
                'type' => 'Segment',
                'priority' => 1000,
                'options' => [
                    'route' => '/admin/express-alt-text/ai[/:action]',
                    'constraints' => [
                        'action' => 'index|status|start|control|review|review-all|settings',
                    ],
                    'defaults' => [
                        'controller' => AiController::class,
                        'action' => 'index',
                    ],
                ],
            ],
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            [
                'label' => 'Express Alt Text',
                'route' => 'express-alt-text-dashboard',
                'resource' => AdminController::class,
                'privilege' => 'index',
            ],
        ],
    ],
    'view_manager' => [
        'template_map' => [
            'express-alt-text/ai/index' => __DIR__ . '/../view/express-alt-text/ai/index.phtml',
            'express-alt-text/ai/settings' => __DIR__ . '/../view/express-alt-text/ai/settings.phtml',
            'express-alt-text/controller/admin/index' => __DIR__ . '/../view/express-alt-text/admin/index.phtml',
            'express-alt-text/admin/index' => __DIR__ . '/../view/express-alt-text/admin/index.phtml',
        ],
        'template_path_stack' => [__DIR__ . '/../view'],
        'strategies' => ['ViewJsonStrategy'],
    ],
];
