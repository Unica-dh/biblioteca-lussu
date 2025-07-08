<?php
return [
    'service_manager' => [
        'factories' => [
            'CatalogImport\Service\Importer\CatalogImporter' => 'CatalogImport\Service\Importer\CatalogImporterFactory',
        ],
    ],
    'controllers' => [
        'invokables' => [
            'CatalogImport\Controller\Index' => 'CatalogImport\Controller\IndexController',
        ],
    ],
    'router' => [
        'routes' => [
            'admin' => [
                'child_routes' => [
                    'catalog-import' => [
                        'type' => 'Segment',
                        'options' => [
                            'route' => '/catalog-import[/:action]',
                            'constraints' => [
                                'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                            ],
                            'defaults' => [
                                '__NAMESPACE__' => 'CatalogImport\Controller',
                                'controller' => 'Index',
                                'action' => 'index',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            [
                'label' => 'Catalog Import',
                'route' => 'admin/catalog-import',
                'resource' => 'CatalogImport\Controller\Index',
                'privilege' => 'index',
                'class' => 'o-icon-upload',
            ],
        ],
    ],
    'csv_import_importers' => [
        'factories' => [
            'catalog' => 'CatalogImport\Service\Importer\CatalogImporterFactory',
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
    ],
];
