<?php
namespace CatalogImport;

use Omeka\Module\AbstractModule;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\MvcEvent;

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }
    
    public function install(\Laminas\ServiceManager\ServiceLocatorInterface $serviceLocator)
    {
        parent::install($serviceLocator);
        $this->installResources($serviceLocator);
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        // Aggiungi qui eventuali listener per eventi
    }
    
    public function getServiceConfig()
    {
        return [
            'factories' => [
                'CatalogImport\Controller\Index' => function ($services) {
                    $controller = new \CatalogImport\Controller\IndexController();
                    $controller->setServiceLocator($services);
                    return $controller;
                },
            ],
        ];
    }

    protected function installResources(\Laminas\ServiceManager\ServiceLocatorInterface $serviceLocator = null)
    {
        if (!$serviceLocator) {
            $serviceLocator = $this->getServiceLocator();
        }
        
        if (!$serviceLocator) {
            return;
        }
        
        try {
            // Qui puoi aggiungere eventuali risorse da installare
            // come template personalizzati, vocabolari, ecc.
            
        } catch (\Exception $e) {
            // Log dell'errore senza interrompere l'installazione
            try {
                $logger = $serviceLocator->get('Omeka\\Logger');
                $logger->err(sprintf('Errore durante l\'installazione delle risorse: %s', $e->getMessage()));
            } catch (\Exception $loggerException) {
                // Se non possiamo fare il log, non possiamo fare molto
            }
        }
    }
}
