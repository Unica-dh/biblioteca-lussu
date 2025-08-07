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

            $headers = fgetcsv($handle);
            if ($headers === false) {
                throw new RuntimeException('Il file sembra essere vuoto o non valido');
            }
            
            while (($data = fgetcsv($handle)) !== false) {
                try {
                    if (empty(array_filter($data))) {
                        continue;
                    }

                    $row = [
                        'ordine' => $data[0],
                        'id' => $data[1],
                        'image' => $data[1] . '.jpg',
                        'collocation' => [
                            $data[8],
                            $data[9],
                            $data[10]
                        ],
                        'author' => $data[11],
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

        $this->createMedia($item->getContent()->id(), $row['image']);

        return $item;
    }

    protected function createMedia($itemId, $imageFileName)
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
    
        $moduleManager = $services->get('Omeka\ModuleManager');
        $module = $moduleManager->getModule('CatalogImport');
        $moduleFilePath = $module->getModuleFilePath();
        $modulePath = dirname($moduleFilePath);
        $imagePath = $modulePath . '/images/' . $imageFileName;
    
        // Log percorso immagine originale
        $this->logger()->info("Percorso immagine originale: $imagePath");
    
        if (!file_exists($imagePath)) {
            $this->logger()->err("File immagine non trovato: $imagePath");
            return;
        }
    
        $tmpPath = sys_get_temp_dir() . '/' . $imageFileName;
    
        // Copia il file nella cartella temporanea
        if (!copy($imagePath, $tmpPath)) {
            $this->logger()->err("Impossibile copiare il file da $imagePath a $tmpPath");
            return;
        }
    
        // Controllo che il file temporaneo esista
        if (!file_exists($tmpPath)) {
            $this->logger()->err("File temporaneo non trovato dopo la copia: $tmpPath");
            return;
        }
    
        $fileSize = filesize($tmpPath);
        $mimeType = mime_content_type($tmpPath);
    
        $this->logger()->info("File temporaneo creato: $tmpPath (Size: $fileSize bytes, MimeType: $mimeType)");
    
        $file = new UploadedFile(
            $tmpPath,
            $fileSize,
            \UPLOAD_ERR_OK,
            $imageFileName,
            $mimeType,
            true
        );        
    
        // Controllo errori upload
        if ($file->getError() !== UPLOAD_ERR_OK) {
            $this->logger()->err("Errore nel file caricato: codice errore " . $file->getError());
            return;
        }
    
        /** @var \Omeka\Media\Ingester\Manager $ingesterManager */
        $ingesterManager = $services->get('Omeka\Media\Ingester\Manager');
    
        /** @var \Omeka\Media\Ingester\Upload $uploadIngester */
        $uploadIngester = $ingesterManager->get('upload');
    
        $media = new \Omeka\Entity\Media();
        $now = new \DateTime();
        $media->setCreated($now);
        $media->setModified($now);
        $media->setIngester('upload');
        $media->setSource($imageFileName);
    
        // Ottieni l'entità Item corretta
        $entityManager = $services->get('Omeka\EntityManager');
        $item = $entityManager->find(\Omeka\Entity\Item::class, $itemId);
        $media->setItem($item);
    
        $request = new Request('create', 'media', null, ['file' => $file]);
        $errorStore = new ErrorStore();
    
        try {
            $uploadIngester->ingest($media, $request, $errorStore);
        } catch (\Exception $e) {
            $this->logger()->err("Errore ingest media: " . $e->getMessage());
            return;
        }
    
        if ($errorStore->hasErrors()) {
            $this->logger()->err("Errore ingest media: " . json_encode($errorStore->getErrors()));
            return;
        }
    
        $entityManager->persist($media);
        $entityManager->flush();
    
        $this->logger()->info("Media creato con successo per item ID $itemId con file $imageFileName");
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