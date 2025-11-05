<?php
namespace CatalogImport\Service\ControllerPlugin;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use CatalogImport\Controller\Plugin\CatalogImport;

class CatalogImportFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, array $options = null)
    {
        $config = $services->get('Config');
        $settings = $services->get('Omeka\Settings');
        
        $plugin = new CatalogImport(
            $services->get('Omeka\ApiManager'),
            $services->get('Omeka\Logger'),
            $settings,
            $config
        );
        
        return $plugin;
    }
}
