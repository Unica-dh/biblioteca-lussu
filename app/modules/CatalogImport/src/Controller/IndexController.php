<?php
namespace CatalogImport\Controller;

use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Laminas\View\Model\JsonModel;
use Omeka\Mvc\Exception;
use Omeka\Mvc\Exception\RuntimeException;
use Laminas\Form\Form;
use Laminas\Form\Element;
use Laminas\Form\Fieldset;

class IndexController extends AbstractActionController
{
    /**
     * Mostra il form di importazione
     */
    public function indexAction()
    {
        $view = new ViewModel();
        
        // Crea il form di upload
        $form = $this->getImportForm();
        $form->setAttribute('action', $this->url()->fromRoute('admin/catalog-import', ['action' => 'import']));
        
        $view->setVariable('form', $form);
        return $view;
    }
    
    /**
     * Gestisce l'invio del form di importazione
     */
    public function importAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        $form = $this->getImportForm();
        $post = array_merge_recursive(
            $this->getRequest()->getPost()->toArray(),
            $this->getRequest()->getFiles()->toArray()
        );
        
        $form->setData($post);
        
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
            // Elabora il file caricato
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
    
    /**
     * Crea il form per l'upload del file
     */
    protected function getImportForm()
    {
        $form = new Form('catalog_import');
        
        // Campo per il caricamento del file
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
        
        // Pulsante di invio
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
    
    /**
     * Elabora il file di importazione
     * 
     * @param string $filePath Percorso del file temporaneo caricato
     * @return array Risultato dell'importazione
     */
    protected function processImportFile($filePath)
    {
        $imported = 0;
        $errors = [];
        $currentHierarchy = [
            'serie' => null,
            'sottoser' => null,
            'dewey' => [
                'class' => null,
                'subclass' => null,
                'division' => null,
                'name' => null
            ]
        ];
        $itemSets = []; // Cache for item sets to avoid duplicates
        
        try {
            // Open the file
            $handle = fopen($filePath, 'r');
            if (!$handle) {
                throw new RuntimeException('Impossibile aprire il file');
            }
            
            // Read headers
            $headers = fgetcsv($handle);
            if ($headers === false) {
                throw new RuntimeException('Il file sembra essere vuoto o non valido');
            }
            
            // Process each row
            while (($data = fgetcsv($handle)) !== false) {
                try {
                    // Skip empty rows
                    if (empty(array_filter($data))) {
                        continue;
                    }
                    
                    // Check if this is a hierarchy node
                    if (strtolower(trim($data[0])) === 'snodo') {
                        // Update current hierarchy
                        if (!empty($data[1])) $currentHierarchy['serie'] = $data[1];
                        if (!empty($data[2])) $currentHierarchy['sottoser'] = $data[2];
                        if (!empty($data[3])) $currentHierarchy['dewey']['class'] = $data[3];
                        if (!empty($data[6])) $currentHierarchy['dewey']['name'] = $data[6];
                        continue;
                    }
                    
                    // Process regular item row
                    $itemData = $this->processItemRow($data, $currentHierarchy, $itemSets);
                    if ($itemData) {
                        $response = $this->api()->create('items', $itemData);
                        if ($response) {
                            $imported++;
                        }
                    }
                    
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
    
    /**
     * Process a single item row and return item data
     */
    protected function processItemRow(array $row, array $hierarchy, array &$itemSets)
    {
        // Map CSV columns to variables
        $identificativo = $row[0] ?? '';
        $serie = $row[1] ?? $hierarchy['serie'] ?? '';
        $sottoser = $row[2] ?? $hierarchy['sottoser'] ?? '';
        $deweyClass = $row[3] ?? $hierarchy['dewey']['class'] ?? '';
        $deweySubclass = $row[4] ?? $hierarchy['dewey']['subclass'] ?? '';
        $deweyDivision = $row[5] ?? $hierarchy['dewey']['division'] ?? '';
        $deweyName = $row[6] ?? $hierarchy['dewey']['name'] ?? '';
        $edizione = $row[7] ?? '';
        $esemplare = $row[8] ?? '';
        $collocazione = $row[9] ?? '';
        $autore = $row[10] ?? '';
        $linkImmagine = $row[11] ?? '';
        
        // Create or get item set based on hierarchy and Dewey
        $itemSet = $this->getOrCreateItemSet(
            $serie, 
            $sottoser, 
            $deweyClass ?: null, 
            $deweyName ?: null,
            $itemSets
        );
        
        // Prepare item data
        $itemData = [
            'o:is_public' => true,
            'o:item_set' => [['o:id' => $itemSet['id']]],
            'dcterms:identifier' => [[
                'type' => 'literal',
                'property_id' => 10, // dcterms:identifier
                '@value' => $identificativo
            ]],
            'dcterms:title' => [[
                'type' => 'literal',
                'property_id' => 1, // dcterms:title
                '@value' => $edizione ?: ($deweyName ?: 'Senza titolo')
            ]],
            'dcterms:creator' => [[
                'type' => 'literal',
                'property_id' => 2, // dcterms:creator
                '@value' => $autore
            ]],
            'dcterms:description' => [[
                'type' => 'literal',
                'property_id' => 3, // dcterms:description
                '@value' => $esemplare
            ]],
            'dcterms:subject' => [
                [
                    'type' => 'literal',
                    'property_id' => 14, // dcterms:subject
                    '@value' => $deweyName
                ]
            ],
            'dcterms:coverage' => [[
                'type' => 'literal',
                'property_id' => 15, // dcterms:coverage
                '@value' => $collocazione
            ]],
            // Add Dewey classification as custom properties
            'bibo:class' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:class'),
                '@value' => $deweyClass
            ]],
            'bibo:subclass' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:subclass'),
                '@value' => $deweySubclass
            ]],
            'bibo:division' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:division'),
                '@value' => $deweyDivision
            ]]
        ];
        
        // Add image if URL is provided
        if ($linkImmagine) {
            $itemData['dcterms:identifier'][] = [
                'type' => 'uri',
                'property_id' => 10, // dcterms:identifier
                '@id' => $linkImmagine,
                'o:label' => 'Immagine'
            ];
        }
        
        return $itemData;
    }
    
    protected function getOrCreateItemSet($serie, $sottoser, $deweyClass = null, $deweyName = null, array &$itemSets)
    {
        $key = $serie . '_' . $sottoser . '_' . $deweyClass;
        
        if (!isset($itemSets[$key])) {
            $title = "Serie $serie";
            if ($sottoser) {
                $title .= ".$sottoser";
            }
            
            $parentId = null;
            $classTitle = '';
            
            // If we have Dewey class, create parent item set if it doesn't exist
            if ($deweyClass) {
                $classTitle = $deweyName ? "$deweyClass - $deweyName" : $deweyClass;
                $title = "$title - $classTitle";
                
                // Create parent item set for the main class if it doesn't exist
                $parentKey = 'dewey_' . $deweyClass;
                if (!isset($itemSets[$parentKey])) {
                    $parentResponse = $this->api()->search('item_sets', [
                        'property' => [
                            [
                                'property' => 1, // dcterms:title
                                'type' => 'eq',
                                'text' => $classTitle
                            ]
                        ]
                    ]);
                    
                    if (count($parentResponse->getContent()) === 0) {
                        $parentResponse = $this->api()->create('item_sets', [
                            'o:is_public' => true,
                            'dcterms:title' => [[
                                'type' => 'literal',
                                'property_id' => 1,
                                '@value' => $classTitle
                            ]],
                            'dcterms:type' => [[
                                'type' => 'literal',
                                'property_id' => 8, // dcterms:type
                                '@value' => 'Dewey Class'
                            ]]
                        ]);
                        $parentSet = $parentResponse->getContent();
                    } else {
                        $parentSet = $parentResponse->getContent()[0];
                    }
                    
                    $itemSets[$parentKey] = [
                        'id' => $parentSet->id(),
                        'title' => $classTitle
                    ];
                }
                
                $parentId = $itemSets[$parentKey]['id'];
            }
            
            // Create the actual item set
            $response = $this->api()->search('item_sets', [
                'property' => [
                    [
                        'property' => 1, // dcterms:title
                        'type' => 'eq',
                        'text' => $title
                    ]
                ]
            ]);
            
            $content = $response->getContent();
            if (count($content) > 0) {
                $itemSet = $content[0];
                $itemSets[$key] = [
                    'id' => $itemSet->id(),
                    'title' => $title
                ];
            } else {
                $itemSetData = [
                    'o:is_public' => true,
                    'dcterms:title' => [[
                        'type' => 'literal',
                        'property_id' => 1,
                        '@value' => $title
                    ]]
                ];
                
                // Add parent if this is a Dewey subclass
                if ($parentId) {
                    $itemSetData['dcterms:isPartOf'] = [[
                        'value_annotation' => $parentId
                    ]];
                    
                    // Add Dewey class information
                    $itemSetData['dcterms:subject'] = [[
                        'type' => 'literal',
                        'property_id' => 14, // dcterms:subject
                        '@value' => $classTitle
                    ]];
                }
                
                $response = $this->api()->create('item_sets', $itemSetData);
                $itemSet = $response->getContent();
                $itemSets[$key] = [
                    'id' => $itemSet->id(),
                    'title' => $title
                ];
            }
        }
        
        return $itemSets[$key];
    }
    
    /**
     * Get property ID by term
     */
    protected function getPropertyId($term)
    {
        static $properties = [];
        
        if (!isset($properties[$term])) {
            $response = $this->api()->search('properties', ['term' => $term]);
            $content = $response->getContent();
            if (count($content) > 0) {
                $properties[$term] = $content[0]->id();
            } else {
                // Fallback to a default property if not found
                $properties[$term] = 1; // dcterms:title as fallback
            }
        }
        
        return $properties[$term];
    }
}
