<?php
namespace CatalogImport;

use Omeka\Module\AbstractModule;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\MvcEvent;
use Omeka\Module\Exception\ModuleCannotInstallException;

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function install(\Laminas\ServiceManager\ServiceLocatorInterface $serviceLocator)
    {
        parent::install($serviceLocator);
        
        $moduleManager = $serviceLocator->get('Omeka\ModuleManager');
        if (!$moduleManager->getModule('CSVImport')) {
            throw new ModuleCannotInstallException(
                'The CSV Import module must be installed first.'
            );
        }
        
        $this->installResources();
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.add.after',
            [$this, 'addAdminAssets']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.edit.after',
            [$this, 'addAdminAssets']
        );
    }

    public function addAdminAssets(Event $event)
    {
        $view = $event->getTarget();
        $assetUrl = $view->plugin('assetUrl');
        $view->headLink()->appendStylesheet($assetUrl('css/catalog-import.css', 'CatalogImport'));
        $view->headScript()->appendFile($assetUrl('js/catalog-import.js', 'CatalogImport'), 'text/javascript');
    }

    protected function installResources()
    {
        try {
            $services = $this->getServiceLocator();
            if (!$services) {
                return;
            }
            
            $controllerPluginManager = $services->get('ControllerPluginManager');
            if (!$controllerPluginManager) {
                return;
            }
            
            $api = $controllerPluginManager->get('api');
            if (!$api) {
                return;
            }
            
            // Add any resource templates or custom vocabs here
            
        } catch (\Exception $e) {
            // Log error but don't fail installation
            if (isset($services)) {
                try {
                    $logger = $services->get('Omeka\Logger');
                    $logger->err(sprintf('Error installing resources: %s', $e->getMessage()));
                } catch (\Exception $loggerException) {
                    // If we can't log, there's not much we can do
                }
            }
        }
    }
}
