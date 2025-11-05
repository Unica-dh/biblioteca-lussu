<?php
namespace CatalogImport\Controller\Plugin;

use Laminas\Mvc\Controller\Plugin\AbstractPlugin;
use Omeka\Api\Manager as ApiManager;
use Omeka\Settings\SettingsInterface;
use Laminas\Log\Logger;

class CatalogImport extends AbstractPlugin
{
    /**
     * @var ApiManager
     */
    protected $api;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var SettingsInterface
     */
    protected $settings;

    /**
     * @var array
     */
    protected $config;

    /**
     * @param ApiManager $api
     * @param Logger $logger
     * @param SettingsInterface $settings
     * @param array $config
     */
    public function __construct(
        ApiManager $api,
        Logger $logger,
        SettingsInterface $settings,
        array $config
    ) {
        $this->api = $api;
        $this->logger = $logger;
        $this->settings = $settings;
        $this->config = $config;
    }

    /**
     * Get the API manager
     *
     * @return ApiManager
     */
    public function getApi()
    {
        return $this->api;
    }

    /**
     * Get the logger
     *
     * @return Logger
     */
    public function getLogger()
    {
        return $this->logger;
    }

    /**
     * Get the settings
     *
     * @return SettingsInterface
     */
    public function getSettings()
    {
        return $this->settings;
    }

    /**
     * Get the config
     *
     * @return array
     */
    public function getConfig()
    {
        return $this->config;
    }

    /**
     * Log a message
     *
     * @param string $message
     * @param string $priority
     * @param array $extra
     */
    public function log($message, $priority = Logger::INFO, $extra = [])
    {
        $this->logger->log($priority, $message, $extra);
    }
}
