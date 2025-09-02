<?php
namespace CatalogImport\Controller;

use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Omeka\Mvc\Exception;
use Omeka\Mvc\Exception\RuntimeException;
use Laminas\Form\Form;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\StreamFactory;
use Omeka\Api\Request;
use Omeka\Stdlib\ErrorStore;
use Omeka\Api\Representation\MediaRepresentation;


class IndexController extends AbstractActionController
{
    public function indexAction()
    {
        $view = new ViewModel();

        $form = $this->getImportForm();
        $form->setAttribute('action', $this->url()->fromRoute('admin/catalog-import', ['action' => 'import']));
        
        $view->setVariable('form', $form);
        return $view;
    }

    public function importAction()
    {
        $request = $this->getRequest();
        
        if (!$request->isPost()) {
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        $form = $this->getImportForm();
        $post = $request->getPost()->toArray();
        $files = $request->getFiles()->toArray();
        
        $form->setData(array_merge_recursive($post, $files));
        
        if (!$form->isValid()) {
            $this->messenger()->addError('Dati del form non validi');
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        $fileData = $form->getData()['import_file'];
        
        if (!isset($fileData['tmp_name']) || !is_uploaded_file($fileData['tmp_name'])) {
            $this->messenger()->addError('Nessun file valido caricato');
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        try {
            $result = $this->processImportFile($fileData['tmp_name']);
            
            if ($result['success']) {
                $this->messenger()->addSuccess('Importazione completata con successo! ' . 
                    $result['imported'] . ' elementi importati.');
            } else {
                $this->messenger()->addError('Si è verificato un errore durante l\'importazione: ' . $result['message']);
            }
            
        } catch (\Exception $e) {
            $this->logger()->err('Errore durante l\'importazione: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            $this->messenger()->addError('Errore durante l\'importazione: ' . $e->getMessage());
        }
        
        return $this->redirect()->toRoute('admin/catalog-import');
    }

    protected function getImportForm()
    {
        $form = new Form('catalog_import');

        $form->add([
            'name' => 'import_file',
            'type' => 'file',
            'options' => [
                'label' => 'File da importare',
                'info' => 'Seleziona il file CSV o Excel da importare',
            ],
            'attributes' => [
                'id' => 'import-file',
                'required' => true,
                'accept' => '.csv,.xlsx,.xls',
            ],
        ]);

        $form->add([
            'name' => 'submit',
            'type' => 'submit',
            'attributes' => [
                'value' => 'Importa',
                'class' => 'btn btn-primary',
            ],
        ]);
        
        return $form;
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

                    $row = [
                        'ordine' => $data[0],
                        'id' => $data[1],
                        'image' => $data[1],
                        'collocation' => [
                            $data[8],
                            $data[9],
                            $data[10]
                        ],
                        'author' => !empty($data[11]) ? $data[11] : 'Anonimo',
                        'title' => $data[12],
                        'esemplare' => $data[13],
                        'old_collocation' => $data[14],
                        'dewey_index' => $data[15],
                        'dewey_name' => $data[16],
                        'date' => $data[17],
                        'inventory' => $data[18]
                    ];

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
                    foreach ($classGrouping as $class) {
                        if ($class && $class !== '') {
                            [$lastClass, $itemSetId] = $this->getOrCreateClassification($class, $lastClass);
                        }
                    }

                    $this->createItem($row, $itemSetId);
                    $imported++;
    
                } catch (\Exception $e) {
                    $errors[] = 'Riga ' . ($imported + 1) . ': ' . $e->getMessage();
                    $this->logger()->err('Errore durante l\'elaborazione di una riga: ' . $e->getMessage());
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

    protected function getOrCreateClassification($class, $parentClass = null)
    {
        $resourceTemplateId = $this->getResourceTemplateId('Classificazione');

        $response = $this->api()->search('item_sets', [
            'o:resource_template' => ["o:id" => $resourceTemplateId],
            'property' => [
                [
                    'property' => 'dcterms:title',
                    'type' => 'eq',
                    'text' => $class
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
                "o:resource_template" => ["o:id" => $resourceTemplateId]
            ];
            
            $response = $this->api()->create('item_sets', $itemSetData);
            $itemSet = $response->getContent();
        }

        // Crea la classificazione
        $hierarchyId = $this->getOrCreateHierarchy();

        $grouping = $this->api()->search('hierarchy_grouping', [
            'hierarchy' => $hierarchyId,
            'label' => $class
        ])->getContent();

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

    protected function getOrCreateHierarchy()
    {
        $response = $this->api()->search('hierarchy', ['label' => 'Dewey Classification']);
        $hierarchy = $response->getContent();
        
        if (empty($hierarchy)) {
            $response = $this->api()->create('hierarchy', [
                'o:label' => 'Dewey Classification'
            ]);
            $hierarchy = $response->getContent();
        } else {
            $hierarchy = $hierarchy[0];
        }
        
        $hierarchyId = is_object($hierarchy) ? $hierarchy->id() : $hierarchy['id'];
        return $hierarchyId;
    }

    protected function createItem($row, $grouping)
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
            'dcterms:title' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:title'),
                '@value' => $row['title']
            ]],
            'bibo:authorList' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:authorList'),
                '@value' => $row['author']
            ]],
            'dcterms:abstract' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:abstract'),
                '@value' => $row['esemplare']
            ]],
            'bibo:abstract' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:abstract'),
                '@value' => $row['old_collocation']
            ]],
            'bibo:coden' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:coden'),
                '@value' => $row['dewey_index']
            ]],
            'bibo:identifier' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:identifier'),
                '@value' => $row['dewey_name']
            ]],
            'dcterms:date' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:date'),
                '@value' => $row['date']
            ]],
            'bibo:numPages' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:numPages'),
                '@value' => $row['inventory']
            ]]
        ];

        foreach ($row['collocation'] as $collocation) {
            $itemData['dcterms:description'][] = [
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:description'),
                '@value' => $collocation
            ];
        }

        $itemData['o:item_set'] = [['o:id' => $grouping]];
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
        $services = $this->getEvent()->getApplication()->getServiceManager();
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
            if ($e instanceof \Doctrine\ORM\ORMException && 
                strpos($e->getMessage(), 'closed') !== false) {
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