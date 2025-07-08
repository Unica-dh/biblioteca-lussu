<?php
namespace CatalogImport\View\Helper;

use Laminas\View\Helper\AbstractHelper;

class GetMaxFileSize extends AbstractHelper
{
    /**
     * Restituisce la dimensione massima del file caricabile in formato leggibile
     *
     * @return string
     */
    public function __invoke()
    {
        $maxUpload = $this->getMaxUploadSize();
        $maxPost = $this->getPostMaxSize();
        
        // Il limite effettivo è il minore tra i due
        $maxSize = min($maxUpload, $maxPost);
        
        return $this->formatBytes($maxSize);
    }
    
    /**
     * Ottiene la dimensione massima per l'upload dal php.ini
     *
     * @return int Dimensione in byte
     */
    protected function getMaxUploadSize()
    {
        $maxUpload = ini_get('upload_max_filesize');
        return $this->convertToBytes($maxUpload);
    }
    
    /**
     * Ottiene la dimensione massima per i dati POST dal php.ini
     *
     * @return int Dimensione in byte
     */
    protected function getPostMaxSize()
    {
        $maxPost = ini_get('post_max_size');
        return $this->convertToBytes($maxPost);
    }
    
    /**
     * Converte una stringa di dimensione (es. '2M') in byte
     *
     * @param string $size La dimensione da convertire
     * @return int Dimensione in byte
     */
    protected function convertToBytes($size)
    {
        $size = trim($size);
        $last = strtoupper($size[strlen($size) - 1]);
        $size = (int) $size;
        
        switch ($last) {
            case 'G':
                $size *= 1024;
                // no break
            case 'M':
                $size *= 1024;
                // no break
            case 'K':
                $size *= 1024;
        }
        
        return $size;
    }
    
    /**
     * Formatta i byte in una stringa leggibile
     *
     * @param int $bytes Dimensione in byte
     * @param int $precision Numero di decimali
     * @return string Dimensione formattata
     */
    protected function formatBytes($bytes, $precision = 2)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
