<?php

namespace CatalogImport\Job;

use Omeka\Job\AbstractJob;
use RuntimeException;

class ImportJob extends AbstractJob
{
    protected $deletedItemsCount = 0;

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
        $filePath = $this->getArg('filePath');

        // Apri il file per leggere la prima riga di dati (dopo header)
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            $this->logger()->err('Impossibile aprire il file per lettura della sezione');
            return;
        }

        // Salta gli header
        $headers = fgetcsv($handle);
        if ($headers === false) {
            $this->logger()->err('File vuoto o non valido');
            fclose($handle);
            return;
        }

        // Leggi la prima riga dati utile
        while (($data = fgetcsv($handle)) !== false) {
            if (!empty(array_filter($data))) {
                break;
            }
        }
        fclose($handle);

        if (empty($data) || !isset($data[2])) {
            $this->logger()->err('Impossibile recuperare la sezione dalla prima riga');
            return;
        }

        // Elimina la sezione recuperata
        $sectionToClear = $data[2];
        $this->deletedItemsCount = 0;

        // Elimina la sezione
        $this->clearSectionWithDb($sectionToClear);

        // Continua con l'importazione
        $result = $this->processImportFile($filePath);

        if ($result['success']) {
            $this->logger()->info(sprintf(
                'Job completato: eliminati %d record e importati %d record.',
                $this->deletedItemsCount,
                $result['imported']
            ));
        } else {
            $this->logger()->err(sprintf(
                'Job fallito: %s',
                $result['message']
            ));
        }
    }

    protected function clearSectionWithDb(string $sectionLabel)
    {
        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $hierarchyId = $connection->fetchOne('SELECT id FROM hierarchy WHERE label = ?', ['Dewey Classification']);

        if (!$hierarchyId) {
            $this->logger()->err("Gerarchia 'Dewey Classification' non trovata");
            return;
        }

        $groupings = $connection->fetchAll(
            'SELECT id, item_set_id, label FROM hierarchy_grouping
             WHERE hierarchy_id = ?
               AND label = ?
               AND (parent_grouping IS NULL OR parent_grouping = 0)',
            [$hierarchyId, $sectionLabel]
        );

        foreach ($groupings as $grouping) {
            $this->deleteGroupingRecursiveDb((int) $grouping['id']);
        }
    }

    protected function deleteGroupingRecursiveDb(int $groupingId)
    {
        $connection = $this->getServiceLocator()->get('Omeka\Connection');

        // Ricorsione figli
        $children = $connection->fetchAll(
            'SELECT id FROM hierarchy_grouping WHERE parent_grouping = ?',
            [$groupingId]
        );
        foreach ($children as $child) {
            $this->deleteGroupingRecursiveDb((int) $child['id']);
        }

        // Recupera item_set_id associato
        $itemSetId = $connection->fetchOne(
            'SELECT item_set_id FROM hierarchy_grouping WHERE id = ?',
            [$groupingId]
        );

        if ($itemSetId) {
            // Trova gli item ids collegati
            $itemIds = $connection->fetchAll(
                'SELECT item_id FROM item_item_set WHERE item_set_id = ?',
                [$itemSetId]
            );
            if ($itemIds) {
                $idsList = implode(',', array_map(fn($r) => (int)$r['item_id'], $itemIds));

                // 1. Cancella media collegati agli items
                $connection->executeStatement("DELETE FROM media WHERE item_id IN ($idsList)");

                // 2. Cancella items
                $connection->executeStatement("DELETE FROM item WHERE id IN ($idsList)");

                // Aggiorna il counter
                $this->deletedItemsCount += count($itemIds);

                // 3. Cancella pivot item_item_set
                $connection->executeStatement("DELETE FROM item_item_set WHERE item_set_id = ?", [$itemSetId]);
            }

            // Cancella item_set
            $connection->delete('item_set', ['id' => $itemSetId]);
        }

        // Cancella grouping
        $connection->delete('hierarchy_grouping', ['id' => $groupingId]);
    }

    protected function processImportFile($filePath)
    {
        $imported = 0;
        $errors = [];
        $itemSets = [];

        try {
            $handle = fopen($filePath, 'r');
            if (!$handle) {
                throw new RuntimeException('Impossibile aprire il file');
            }

            // $headers = fgetcsv($handle, 0, ';');
            $headers = fgetcsv($handle);
            if ($headers === false) {
                throw new RuntimeException('Il file sembra essere vuoto o non valido');
            }

            // while (($data = fgetcsv($handle, 0, ';')) !== false) {
            while (($data = fgetcsv($handle)) !== false) {
                try {
                    if (empty(array_filter($data))) {
                        continue;
                    }

                    // 🔹 Ripulisci ogni cella da spazi e caratteri invisibili
                    $data = array_map(function ($value) {
                        return is_string($value) ? trim($value) : $value;
                    }, $data);

                    $row = [
                        'ordine' => $data[0],
                        'id' => !empty($data[1]) ? $data[1] : 'N/A',
                        'image' => !empty($data[1]) ? $data[1] : 'N/A',
                        'collocation' => [
                            $data[8],
                            $data[9],
                            $data[10]
                        ],
                        'author' => $data[12],
                        'alternative' => !empty($data[11]) ? $data[11] : '',
                        'title' => $data[13],
                        'esemplare' => $data[14],
                        'old_collocation' => $data[15],
                        'dewey_index' => $data[16],
                        'dewey_name' => $data[17],
                        'date' => $data[18],
                        'inventory' => $data[19],
                        'section' => $data[2]
                    ];

                    $letter = !empty($data[12])
                        ? mb_substr($data[12], 0, 1, 'UTF-8')
                        : (!empty($data[11]) ? mb_substr($data[11], 0, 1, 'UTF-8') : 'A');

                    if ($letter) {
                        $letter = transliterator_transliterate('Any-Latin; Latin-ASCII; Upper()', $letter);
                    }

                    if (empty($letter) || !ctype_alpha($letter)) {
                        $letter = 'A';
                    }

                    $alphaItemSetId = $this->getOrCreateAlphabeticGrouping($letter); // Crea la classificazione alfabetica

                    $classGrouping = [
                        $data[2],
                        $data[3],
                        $data[4],
                        $data[5],
                        $data[6],
                        $data[7],
                    ];

                    $lastClass = null;
                    $itemSetId = null;
                    $fullGrouping = '';
                    foreach ($classGrouping as $class) {
                        if ($class && $class !== '') {
                            [$lastClass, $itemSetId] = $this->getOrCreateClassification($class, $lastClass, $fullGrouping);
                            $fullGrouping .= $class . ', ';
                        }
                    }

                    $this->createItem($row, $itemSetId, $alphaItemSetId);
                    $imported++;
                } catch (\Exception $e) {
                    $errors[] = 'Riga ' . ($imported + 1) . ': ' . $e->getMessage();
                    $this->logger()->err('Errore durante l\'elaborazione di una riga: ' . $e->getMessage() . 'con dati: ' . json_encode($row));
                }
            }

            fclose($handle);
            @unlink($filePath);

            return [
                'success' => true,
                'imported' => $imported,
                'errors' => $errors,
                'message' => sprintf('Importati %d elementi con %d errori', $imported, count($errors))
            ];
        } catch (\Exception $e) {
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            @unlink($filePath);

            return [
                'success' => false,
                'imported' => $imported,
                'errors' => [$e->getMessage()],
                'message' => $e->getMessage()
            ];
        }
    }

    protected function getOrCreateClassification($class, $parentClass = null, $fullGrouping = null)
    {
        $resourceTemplateId = $this->getResourceTemplateId('Classificazione');

        $response = $this->api()->search('item_sets', [
            'o:resource_template' => ["o:id" => $resourceTemplateId],
            'property' => [
                [
                    'property' => 'dcterms:title',
                    'type' => 'eq',
                    'text' => $class
                ],
                [
                    'property' => 'dcterms:description',
                    'type' => 'eq',
                    'text' => $fullGrouping
                ]
            ]
        ]);

        // Recupera/Crea l'item set
        if (count($response->getContent()) > 0) {
            $itemSet = $response->getContent()[0];
        } else {
            $itemSetData = [
                'o:is_public' => true,
                'dcterms:title' => [[
                    'type' => 'literal',
                    'property_id' => $this->getPropertyId('dcterms:title'),
                    '@value' => $class
                ]],
                'dcterms:description' => [[
                    'type' => 'literal',
                    'property_id' => $this->getPropertyId('dcterms:description'),
                    '@value' => $fullGrouping
                ]],
                "o:resource_template" => ["o:id" => $resourceTemplateId]
            ];

            $response = $this->api()->create('item_sets', $itemSetData);
            $itemSet = $response->getContent();
        }

        // Crea la classificazione
        $hierarchyId = $this->getOrCreateHierarchy();

        $searchParams = [
            'hierarchy' => $hierarchyId,
            'label' => $class,
        ];

        if ($parentClass !== null) {
            $searchParams['parent_grouping'] = $parentClass;
        }

        $grouping = $this->api()->search('hierarchy_grouping', $searchParams)->getContent();

        if (count($grouping) > 0) {
            $obj = $grouping[0];
            $groupingId = is_object($obj) ? $obj->id() : $obj['id'];
        } else {
            $data = [
                'hierarchy' => $hierarchyId,
                'item_set' => $itemSet->id(),
                'label' => $class,
                // 'position' => 1
            ];

            if ($parentClass !== null) {
                $data['parent_grouping'] = $parentClass;
            }

            $response = $this->api()->create('hierarchy_grouping', $data);
            $grouping = $response->getContent();

            $groupingId = is_object($grouping) ? $grouping->id() : $grouping['id'];
        }

        return [$groupingId, $itemSet->id()];
    }

    protected function getOrCreateHierarchyByLabel(string $label): int
    {
        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $sql = 'SELECT id FROM hierarchy WHERE label = :label LIMIT 1';
        $id = $connection->fetchOne($sql, ['label' => $label]);

        if ($id) {
            return (int) $id;
        }

        $connection->insert('hierarchy', [
            'label' => $label,
            'position' => 0,
        ]);
        $id = (int) $connection->lastInsertId();

        return $id;
    }

    protected function getOrCreateHierarchy()
    {
        return $this->getOrCreateHierarchyByLabel('Dewey Classification');
    }

    protected function getOrCreateAlphabeticHierarchy()
    {
        return $this->getOrCreateHierarchyByLabel('Alphabetic Classification');
    }

    protected function getOrCreateAlphabeticGrouping($class)
    {
        $itemSetId = $this->getOrCreateAlphabeticItemSet($class);
        $hierarchyId = $this->getOrCreateAlphabeticHierarchy();

        $searchParams = [
            'hierarchy' => $hierarchyId,
            'item_set' => $itemSetId,
            'label' => $class,
        ];

        $grouping = $this->api()->search('hierarchy_grouping', $searchParams)->getContent();
        if (!count($grouping) > 0) {
            $data = [
                'hierarchy' => $hierarchyId,
                'item_set' => $itemSetId,
                'label' => $class,
            ];

            $this->api()->create('hierarchy_grouping', $data);
        }

        return $itemSetId;
    }

    protected function getOrCreateAlphabeticItemSet($class)
    {
        $resourceTemplateId = $this->getResourceTemplateId('Ordine Alfabetico');

        $response = $this->api()->search('item_sets', [
            'o:resource_template' => ["o:id" => $resourceTemplateId],
            'property' => [[
                'property' => 'dcterms:title',
                'type' => 'eq',
                'text' => $class
            ]]
        ]);

        // Recupera/Crea l'item set
        if (count($response->getContent()) > 0) {
            $itemSet = $response->getContent()[0];
        } else {
            $itemSetData = [
                'o:is_public' => true,
                'dcterms:title' => [[
                    'type' => 'literal',
                    'property_id' => $this->getPropertyId('dcterms:title'),
                    '@value' => $class
                ]],
                "o:resource_template" => ["o:id" => $resourceTemplateId]
            ];

            $response = $this->api()->create('item_sets', $itemSetData);
            $itemSet = $response->getContent();
        }

        return $itemSet->id();
    }

    protected function createItem($row, $grouping, $alphaItemSetId)
    {
        $itemData = [
            'o:is_public' => true,
            'bibo:number' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:number'),
                '@value' => $row['ordine']
            ]],
            'dcterms:identifier' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:identifier'),
                '@value' => $row['id']
            ]],
            'dcterms:bibliographicCitation' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:bibliographicCitation'),
                '@value' => $row['title']
            ]],
            'dcterms:creator' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:creator'),
                '@value' => $row['author']
            ]],
            'dcterms:abstract' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:abstract'),
                '@value' => $row['esemplare']
            ]],
            'bibo:shortDescription' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:shortDescription'),
                '@value' => $row['old_collocation']
            ]],
            'dcterms:subject' => [
                [
                    'type' => 'literal',
                    'property_id' => $this->getPropertyId('dcterms:subject'),
                    '@value' => $row['dewey_index']
                ],
                [
                    'type' => 'literal',
                    'property_id' => $this->getPropertyId('dcterms:subject'),
                    '@value' => $row['dewey_name']
                ]
            ],
            'dcterms:date' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:date'),
                '@value' => $row['date']
            ]],
            'dcterms:source' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:source'),
                '@value' => $row['inventory']
            ]],
            'bibo:section' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:section'),
                '@value' => $row['section']
            ]]
        ];

        foreach ($row['collocation'] as $collocation) {
            $itemData['dcterms:description'][] = [
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:description'),
                '@value' => $collocation
            ];
        }

        $itemData['o:item_set'] = [
            ['o:id' => $grouping],
            ['o:id' => $alphaItemSetId]
        ];
        $itemData['o:resource_template'] = ["o:id" => $this->getResourceTemplateId('Record')];

        $item = $this->api()->create('items', $itemData);

        if ($item) {
            $this->createMedia($item->getContent()->id(), $row['image']);
        } else {
            $this->logger()->err("Item non creato: " . json_encode($itemData));
        }

        return $item;
    }

    protected function createMedia($itemId, $imageID)
    {
        $services = $this->services();
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule('CatalogImport');
        $modulePath = dirname($module->getModuleFilePath());
        $imagePath = $modulePath . '/images/' . $imageID;
        $imagepaths = [
            $imagePath . '.jpg',
            $imagePath . 'a.jpg',
            $imagePath . 'b.jpg',
            $imagePath . 'c.jpg',
            $imagePath . 'd.jpg',
            $imagePath . 'e.jpg',
            $imagePath . 'f.jpg',
            $imagePath . 'g.jpg',
            $imagePath . 'h.jpg',
            $imagePath . 'i.jpg',
            $imagePath . 'j.jpg',
            $imagePath . 'k.jpg',
            $imagePath . 'l.jpg',
            $imagePath . 'm.jpg',
            $imagePath . 'n.jpg',
            $imagePath . 'o.jpg',
            $imagePath . 'p.jpg',
            $imagePath . 'q.jpg',
            $imagePath . 'r.jpg',
            $imagePath . 's.jpg',
            $imagePath . 't.jpg',
            $imagePath . 'u.jpg',
            $imagePath . 'v.jpg',
            $imagePath . 'w.jpg',
            $imagePath . 'x.jpg',
            $imagePath . 'y.jpg',
            $imagePath . 'z.jpg',
        ];

        $existing_images = [];
        foreach ($imagepaths as $imagePath) {
            if (file_exists($imagePath)) {
                $existing_images[] = $imagePath;
            }
        }

        if (empty($existing_images)) {
            // $this->logger()->err("File immagine per ID $imageID non trovati");
            return null;
        }

        try {
            foreach ($existing_images as $imagePath) {
                $imageFileName = basename($imagePath);
                $tempFileFactory = $services->get('Omeka\File\TempFileFactory');
                $entityManager = $services->get('Omeka\EntityManager');
                $errorStore = new \Omeka\Stdlib\ErrorStore();

                // Crea un file temporaneo
                $tempFile = $tempFileFactory->build();
                $tempPath = tempnam(sys_get_temp_dir(), 'omeka_');
                copy($imagePath, $tempPath);
                $tempFile->setTempPath($tempPath);
                $tempFile->setSourceName(basename($imagePath));

                // Crea la richiesta API corretta
                $request = new \Omeka\Api\Request('create', 'media');
                $request->setContent([
                    'o:ingester' => 'upload',
                    'o:item' => ['o:id' => $itemId],
                    'file_index' => 0
                ]);

                // Crea il media
                $media = new \Omeka\Entity\Media();
                $media->setIngester('upload');
                $media->setRenderer('file');
                $media->setSource($imageFileName);

                // Imposta la data di creazione
                $now = new \DateTime();
                $media->setCreated($now);
                $media->setModified($now);

                // Imposta l'owner (utente corrente o amministratore)
                $auth = $services->get('Omeka\AuthenticationService');
                $user = $auth->getIdentity();
                if ($user) {
                    $media->setOwner($user);
                } else {
                    // Se non c'è utente autenticato, cerca l'utente admin
                    $user = $entityManager->getRepository('Omeka\Entity\User')->findOneBy(['email' => 'admin@example.com']);
                    if ($user) {
                        $media->setOwner($user);
                    }
                }

                // Imposta l'item
                $item = $entityManager->find('Omeka\Entity\Item', $itemId);
                if (!$item) {
                    throw new \Exception("Item con ID $itemId non trovato");
                }
                $media->setItem($item);

                // Inizia una transazione
                $entityManager->beginTransaction();

                try {
                    $tempFile->mediaIngestFile($media, $request, $errorStore, true);
                    $entityManager->persist($media);
                    $entityManager->flush();
                    $entityManager->commit();

                    // $this->logger()->info(sprintf(
                    //     'Media creato con successo (ID: %d) per l\'item %d',
                    //     $media->getId(),
                    //     $itemId
                    // ));

                } catch (\Exception $e) {
                    $entityManager->rollback();
                    throw $e;
                }
            }
        } catch (\Exception $e) {
            $this->logger()->err(sprintf(
                'Errore durante la creazione del media: %s',
                $e->getMessage()
            ));
            $this->logger()->err("Stack trace: " . $e->getTraceAsString());

            // Ricrea l'EntityManager se è stato chiuso
            if (
                $e instanceof \Doctrine\ORM\ORMException &&
                strpos($e->getMessage(), 'closed') !== false
            ) {
                $services->get('Omeka\EntityManager')->getConnection()->connect();
            }
        }

        return null;
    }

    protected function getPropertyId($term)
    {
        static $properties = [];

        if (!isset($properties[$term])) {
            $response = $this->api()->search('properties', ['term' => $term]);
            $content = $response->getContent();
            if (count($content) > 0) {
                $properties[$term] = $content[0]->id();
            } else {
                $properties[$term] = 1;
            }
        }

        return $properties[$term];
    }

    protected function getResourceTemplateId($templateLabel)
    {
        $response = $this->api()->search('resource_templates', [
            'label' => $templateLabel
        ]);

        if (count($response->getContent()) > 0) {
            return $response->getContent()[0]->id();
        }

        throw new \Exception("Resource Template '$templateLabel' non trovato.");
    }
}
