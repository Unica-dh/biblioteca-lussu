<?php

namespace CatalogImport\Job;

use Omeka\Job\AbstractJob;
use ZipArchive;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use Omeka\Api\Request;
use Omeka\Stdlib\ErrorStore;
use Omeka\Entity\Media;

class ImportImagesJob extends AbstractJob
{
    protected function api()
    {
        return $this->getServiceLocator()->get('Omeka\ApiManager');
    }

    protected function services()
    {
        return $this->getServiceLocator();
    }

    protected function logger()
    {
        return $this->getServiceLocator()->get('Omeka\Logger');
    }

    public function perform()
    {
        $zipPath = $this->getArg('zipPath');
        if (!$zipPath || !file_exists($zipPath)) {
            $this->logger()->err("File ZIP non trovato: $zipPath");
            return;
        }

        // Crea cartella temporanea
        $tempDir = sys_get_temp_dir() . '/catalog_import_images_' . uniqid();
        mkdir($tempDir, 0777, true);

        $zip = new ZipArchive();
        if ($zip->open($zipPath) === true) {
            $zip->extractTo($tempDir);
            $zip->close();
        } else {
            $this->logger()->err("Impossibile aprire lo ZIP $zipPath");
            return;
        }

        $imported = 0;
        $skipped = 0;

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tempDir));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !preg_match('/\.jpe?g$/i', $file->getFilename())) {
                continue;
            }

            // ignora file nascosti macOS
            if (strpos($file->getFilename(), '._') === 0) {
                continue;
            }

            // ---- IDENTIFICATIVO SECONDO REGOLE RICHIESTE ----
            $filenameNoExt = pathinfo($file->getFilename(), PATHINFO_FILENAME);

            // prendi solo la parte prima del primo "-"
            $identifier = explode('-', $filenameNoExt)[0];

            // mantieni solo numeri e lettere
            $identifier = preg_replace('/[^0-9A-Za-z]/', '', $identifier);

            if (!$identifier) {
                $this->logger()->warn("Nome file non valido: " . $file->getFilename());
                $skipped++;
                continue;
            }

            // cerca item con questo identifier
            $response = $this->api()->search('items', [
                'property' => [[
                    'property' => 'dcterms:identifier',
                    'type' => 'eq',
                    'text' => $identifier
                ]]
            ]);
            $items = $response->getContent();

            if (empty($items)) {
                $this->logger()->warn("Nessun item trovato per identifier $identifier");
                $skipped++;
                continue;
            }

            $item = $items[0];

            // ingest con la stessa logica di ImportJob::createMedia()
            try {
                $services = $this->services();
                $tempFileFactory = $services->get('Omeka\File\TempFileFactory');
                $entityManager = $services->get('Omeka\EntityManager');
                $errorStore = new ErrorStore();

                $tempFile = $tempFileFactory->build();
                $tempPath = tempnam(sys_get_temp_dir(), 'omeka_');
                copy($file->getPathname(), $tempPath);
                $tempFile->setTempPath($tempPath);
                $tempFile->setSourceName($file->getFilename());

                $request = new Request('create', 'media');
                $request->setContent([
                    'o:ingester' => 'upload',
                    'o:item' => ['o:id' => $item->id()],
                    'file_index' => 0,
                ]);

                $media = new Media();
                $media->setIngester('upload');
                $media->setRenderer('file');
                $media->setSource($file->getFilename());
                $media->setItem($entityManager->find('Omeka\Entity\Item', $item->id()));
                $now = new \DateTime();
                $media->setCreated($now);
                $media->setModified($now);

                // owner = utente corrente se presente
                $auth = $services->get('Omeka\AuthenticationService');
                if ($user = $auth->getIdentity()) {
                    $media->setOwner($user);
                }

                $entityManager->beginTransaction();
                $tempFile->mediaIngestFile($media, $request, $errorStore, true);
                $entityManager->persist($media);
                $entityManager->flush();
                $entityManager->commit();

                $imported++;
            } catch (\Exception $e) {
                $entityManager->rollback();
                $this->logger()->err("Errore importando {$file->getFilename()}: " . $e->getMessage());
                $skipped++;
            }
        }

        $this->logger()->info("Job completato: importate $imported immagini, saltate $skipped.");
    }
}
