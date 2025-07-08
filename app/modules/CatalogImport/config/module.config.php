<?php
return [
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
                'label' => 'Importa Catalogo',
                'route' => 'admin/catalog-import',
                'resource' => 'CatalogImport\Controller\Index',
                'privilege' => 'index',
                'class' => 'o-icon-upload',
            ],
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
    ],
    'view_helpers' => [
        'invokables' => [
            'getMaxFileSize' => 'CatalogImport\View\Helper\GetMaxFileSize',
        ],
    ],
];
