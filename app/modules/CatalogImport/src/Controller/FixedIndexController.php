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
    public $parentClass;
    
    public function __construct()
    {
        $this->parentClass = [
            'name' => '',
            'id' => ''
        ];
    }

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

                    $data = [
                        'indentificativo' => $data[0],
                        'serie' => $data[1],
                        'sottoser' => $data[2],
                        'dewey_class' => $data[3],
                        'dewey_subclass' => $data[4],
                        'dewey_division' => $data[5],
                        'dewey_name' => $data[6],
                        'edizione' => $data[7],
                        'esemplare' => $data[8],
                        'collocazione' => $data[9],
                        'autore' => $data[10],
                        'link_immagine' => $data[11]
                    ];

                    if (strtolower(trim($data['indentificativo'])) === 'snodo') {
                        $this->parentClass = [
                            'name' => $data['dewey_name'],
                            'id' => $data['dewey_class']
                        ];
                        
                        $itemSet = $this->getOrCreateItemSet(
                            $data['dewey_class'],
                            $data['dewey_name'],
                            $itemSets,
                            null
                        );

                        $this->addToDeweyHierarchy(
                            $data['dewey_class'],
                            null,
                            $data['dewey_division'] ?? null,
                            $itemSet['id']
                        );

                        continue;
                    }

                    $itemSet = $this->getOrCreateItemSet(
                        $this->parentClass['id'],
                        $data['dewey_name'],
                        $itemSets,
                        $data['dewey_subclass']
                    );

                    $this->addToDeweyHierarchy(
                        $this->parentClass['id'],
                        $this->parentClass['name'],
                        $data['dewey_subclass'],
                        $data['dewey_division'] ?? null,
                        $itemSet['id']
                    );

                    $this->createItem($data, $itemSet['id']);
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

    protected function createItem(array $row, int $itemSetId)
    {
        $itemData = [
            'o:is_public' => true,
            'dcterms:identifier' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:identifier'),
                '@value' => $row['indentificativo']
            ]],
            'dcterms:title' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:title'),
                '@value' => $row['edizione'] ?: ($row['deweyName'] ?: 'Senza titolo')
            ]],
            'dcterms:creator' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:creator'),
                '@value' => $row['autore']
            ]],
            'dcterms:description' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:description'),
                '@value' => $row['esemplare']
            ]]
        ];

        $itemData['dcterms:coverage'][] = [
            'type' => 'literal',
            'property_id' => $this->getPropertyId('dcterms:coverage'),
            '@value' => $row['collocazione']
        ];

        $itemData['bibo:class'][] = [
            'type' => 'literal',
            'property_id' => $this->getPropertyId('bibo:class'),
            '@value' => $this->parentClass['id']
        ];

        if ($row['dewey_subclass']) {
            $itemData['bibo:subclass'][] = [
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:subclass'),
                '@value' => $row['dewey_subclass']
            ];
        }

        if ($row['link_immagine']) {
            $itemData['dcterms:identifier'][] = [
                'type' => 'uri',
                'property_id' => $this->getPropertyId('dcterms:identifier'),
                '@id' => $row['link_immagine'],
                'o:label' => 'Immagine'
            ];
        }

        $itemData['o:item_set'] = [['o:id' => $itemSetId]];
        
        $this->api()->create('items', $itemData);

        return $itemData;
    }

    protected function addToDeweyHierarchy($class, $subclass = null, $division = null, $itemSetId)
    {
        try {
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
            $position = 1;
    
            $classGroupingId = $this->findOrCreateHierarchyGrouping($hierarchyId, $itemSetId, null, $class, $position++);
            
            if ($subclass) {
                $this->findOrCreateHierarchyGrouping($hierarchyId, $itemSetId, $classGroupingId, $subclass, $position++);
            }
            
            return true;
            
        } catch (\Exception $e) {
            $this->logger()->err('Errore durante l\'aggiunta alla gerarchia Dewey: ' . $e->getMessage());
            $this->logger()->err('Stack trace: ' . $e->getTraceAsString());
            return false;
        }
    }

    protected function findOrCreateHierarchyGrouping($hierarchyId, $itemSetId, $parentGroupingId, $label, $position)
    {
        $hierarchyId = (int) $hierarchyId;
        $parentGroupingId = $parentGroupingId !== null && $parentGroupingId !== '' ? (int) $parentGroupingId : null;

        $criteria = [
            'o:hierarchy' => ['o:id' => $hierarchyId],
            'label' => $label
        ];
        if ($parentGroupingId !== null) {
            $criteria['o:parent_grouping'] = ['o:id' => $parentGroupingId];
        }

        $response = $this->api()->search('hierarchy_grouping', $criteria);
        $content = $response->getContent();
        $count = count($content);
        $firstId = null;
        if ($count > 0) {
            $obj = $content[0];
            if (is_object($obj)) {
                if (method_exists($obj, 'getId')) {
                    $firstId = $obj->getId();
                } elseif (method_exists($obj, 'id')) {
                    $firstId = $obj->id();
                }
            } elseif (is_array($obj) && isset($obj['id'])) {
                $firstId = $obj['id'];
            }
        }

        if ($firstId) {
            return $firstId;
        }

        $data = [
            'hierarchy' => $hierarchyId,
            'label' => $label,
            'position' => $position,
            'item_set' => $itemSetId
        ];
        
        if ($parentGroupingId !== null) {
            $data['parent_grouping'] = $parentGroupingId;
        }

        try {
            $response = $this->api()->create('hierarchy_grouping', $data);
            // NON serializzare l'intero oggetto response, logga solo il tipo o l'id se disponibile
            $grouping = $response->getContent();
            $groupingId = null;
            if (is_object($grouping)) {
                if (method_exists($grouping, 'getId')) {
                    $groupingId = $grouping->getId();
                } elseif (method_exists($grouping, 'id')) {
                    $groupingId = $grouping->id();
                }
            } elseif (is_array($grouping) && isset($grouping['id'])) {
                $groupingId = $grouping['id'];
            }
            $this->logger()->info('[DeweyHierarchy][TRACE] Creation response grouping ID: ' . print_r($groupingId, true) . (isset($grouping) ? ', type=' . gettype($grouping) . (is_object($grouping) ? ' (' . get_class($grouping) . ')' : '') : ''));
            if (!$groupingId) {
                $this->logger()->err('Creazione grouping fallita, nessun ID.');
                throw new \RuntimeException('Impossibile creare il grouping della gerarchia');
            }
            return $groupingId;
        } catch (\Throwable $e) {
            $this->logger()->err('Eccezione durante la creazione grouping: ' . $e->getMessage());
            // Prova a recuperare il grouping appena creato tramite search
            $criteria = [
                'o:hierarchy' => ['o:id' => $hierarchyId],
                'label' => $label
            ];
            if ($parentGroupingId !== null) {
                $criteria['o:parent_grouping'] = ['o:id' => $parentGroupingId];
            }
            $response = $this->api()->search('hierarchy_grouping', $criteria);
            $content = $response->getContent();
            if (count($content) > 0) {
                return $content[0];
            }
            throw new \RuntimeException('Impossibile recuperare il grouping della gerarchia dopo la creazione');
        }
    }

    protected function getOrCreateItemSet($deweyClass, $deweyName, array &$itemSets, $deweySubclass = null)
    {
        $key = $deweyClass . ($deweySubclass ? '_' . $deweySubclass : '') . '_' . $deweyName;
        
        if (!isset($itemSets[$key])) {
            if ($deweySubclass) {
                // Formato per sottoclassi: "{ID classe} - {ID sottoclasse} | {Nome sottoclasse}"
                $title = $deweyClass . ' - ' . $deweySubclass . ' | ' . $deweyName;
            } else {
                // Formato per classi principali: "Classe Dewey: {ID classe} | {Nome classe}"
                $title = $deweyClass . ' | ' . $deweyName;
            }
            
            $response = $this->api()->search('item_sets', [
                'property' => [
                    [
                        'property' => 'dcterms:title',
                        'type' => 'eq',
                        'text' => $title
                    ]
                ]
            ]);
            
            if (count($response->getContent()) > 0) {
                $itemSet = $response->getContent()[0];
                $itemSets[$key] = [
                    'id' => $itemSet->id(),
                    'title' => $title
                ];
            } else {
                $itemSetData = [
                    'o:is_public' => true,
                    'dcterms:title' => [[
                        'type' => 'literal',
                        'property_id' => $this->getPropertyId('dcterms:title'),
                        '@value' => $title
                    ]],
                    'dcterms:description' => [[
                        'type' => 'literal',
                        'property_id' => $this->getPropertyId('dcterms:description'),
                        '@value' => $deweyClass . ($deweyName ? ' - ' . $deweyName : '')
                    ]]
                ];
                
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
}