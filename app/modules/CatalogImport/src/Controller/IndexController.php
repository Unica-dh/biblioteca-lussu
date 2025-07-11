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
                    if (strtolower(trim($data[0])) === 'snodo') {
                        if (!empty($data[1])) $currentHierarchy['serie'] = $data[1];
                        if (!empty($data[2])) $currentHierarchy['sottoser'] = $data[2];
                        if (!empty($data[3])) $currentHierarchy['dewey']['class'] = $data[3];
                        if (!empty($data[4])) $currentHierarchy['dewey']['subclass'] = $data[4];
                        if (!empty($data[5])) $currentHierarchy['dewey']['division'] = $data[5];
                        if (!empty($data[6])) $currentHierarchy['dewey']['name'] = $data[6];

                        $this->parentClass = [
                            'name' => $currentHierarchy['dewey']['name'],
                            'id' => $currentHierarchy['dewey']['class']
                        ];
                        
                        $this->getOrCreateItemSet(
                            $currentHierarchy['dewey']['class'],
                            $currentHierarchy['dewey']['name'],
                            $itemSets,
                            $currentHierarchy['dewey']['subclass'] ?? null
                        );
                        continue;
                    }
    
                    $itemData = $this->processItemRow($data, $currentHierarchy, $itemSets);

                    $deweyClass = $this->parentClass['id'];
                    $deweySubclass = !empty($data[4]) ? $data[4] : ($currentHierarchy['dewey']['subclass'] ?? null);
                    $deweyDivision = !empty($data[5]) ? $data[5] : ($currentHierarchy['dewey']['division'] ?? null);
                    $deweyName = $currentHierarchy['dewey']['name'] ?? '';
                    
                    if ($itemData) {
                        $response = $this->api()->create('items', $itemData);
                        $item = $response->getContent();
                        $imported++;
                        
                        if ($deweyClass) {
                            $this->logger()->info('=== DEBUG GERARCHIA DEWEY ===');
                            $this->logger()->info(sprintf('Riga corrente: %s', json_encode($data)));
                            $this->logger()->info(sprintf('Current Hierarchy: %s', json_encode($currentHierarchy)));
                            $this->logger()->info(sprintf('Valori utilizzati - Classe: %s, Nome: %s, Sottoclasse: %s, Divisione: %s', 
                                $deweyClass, $deweyName, $deweySubclass ?? 'null', $deweyDivision ?? 'null'));

                            $classTitle = $deweyClass . ' | ' . $deweyName;
                            $subclassTitle = $deweySubclass ? $deweyClass . ' - ' . $deweySubclass . ' | ' . $deweyName : null;
                            
                            $this->logger()->info(sprintf('Titoli generati - Classe: %s, Sottoclasse: %s', 
                                $classTitle, $subclassTitle ?? 'null'));
                            
                            $result = $this->addToDeweyHierarchy(
                                $classTitle,
                                $subclassTitle,
                                $deweyDivision,
                                $item->id()
                            );
                            
                            if ($result) {
                                $this->logger()->info('Gerarchia creata con successo');
                            } else {
                                $this->logger()->err('Errore nella creazione della gerarchia');
                                $this->logger()->err('Ultimo errore: ' . (error_get_last()['message'] ?? 'Nessun errore'));
                            }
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

    protected function processItemRow(array $row, array $hierarchy, array &$itemSets)
    {
        $identificativo = $row[0] ?? '';
        $serie = $row[1] ?? $hierarchy['serie'] ?? '';
        $sottoser = $row[2] ?? $hierarchy['sottoser'] ?? '';
        $deweyClass = $this->parentClass['id'];
        $deweySubclass = $row[4] ?? $hierarchy['dewey']['subclass'] ?? '';
        $deweyDivision = $row[5] ?? $hierarchy['dewey']['division'] ?? '';
        $deweyName = $row[6] ?? $hierarchy['dewey']['name'] ?? '';
        $edizione = $row[7] ?? '';
        $esemplare = $row[8] ?? '';
        $collocazione = $row[9] ?? '';
        $autore = $row[10] ?? '';
        $linkImmagine = $row[11] ?? '';

        $itemData = [
            'o:is_public' => true,
            'dcterms:identifier' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:identifier'),
                '@value' => $identificativo
            ]],
            'dcterms:title' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:title'),
                '@value' => $edizione ?: ($deweyName ?: 'Senza titolo')
            ]],
            'dcterms:creator' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:creator'),
                '@value' => $autore
            ]],
            'dcterms:description' => [[
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:description'),
                '@value' => $esemplare
            ]]
        ];

        if ($deweyClass) {
            $classificazione = $deweyClass;
            $classificazioneTesto = $deweyName;

            if ($deweySubclass) {
                $classificazione .= " | " . $deweySubclass;
                $classificazioneTesto .= " > " . $deweySubclass;

                if ($deweyDivision) {
                    $classificazione .= " | " . $deweyDivision;
                    $classificazioneTesto .= " > " . $deweyDivision;
                }
            }

            $itemData['dcterms:subject'][] = [
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:subject'),
                '@value' => $classificazioneTesto
            ];

            $itemData['dcterms:coverage'][] = [
                'type' => 'literal',
                'property_id' => $this->getPropertyId('dcterms:coverage'),
                '@value' => $collocazione
            ];

            $itemData['bibo:class'][] = [
                'type' => 'literal',
                'property_id' => $this->getPropertyId('bibo:class'),
                '@value' => $deweyClass
            ];

            if ($deweySubclass) {
                $itemData['bibo:subclass'][] = [
                    'type' => 'literal',
                    'property_id' => $this->getPropertyId('bibo:subclass'),
                    '@value' => $deweySubclass
                ];
            }
        }

        if ($linkImmagine) {
            $itemData['dcterms:identifier'][] = [
                'type' => 'uri',
                'property_id' => $this->getPropertyId('dcterms:identifier'),
                '@id' => $linkImmagine,
                'o:label' => 'Immagine'
            ];
        }

        $itemSet = $this->getOrCreateItemSet(
            $deweyClass,
            $deweyName,
            $itemSets,
            $deweySubclass ?? null
        );
        $itemData['o:item_set'] = [['o:id' => $itemSet['id']]];

        return $itemData;
    }

    protected function addToDeweyHierarchy($class, $subclass = null, $division = null, $itemId)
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
    
            $classGroupingId = $this->findOrCreateHierarchyGrouping($hierarchyId, null, $class, $position++);
            
            $currentGroupingId = $classGroupingId;
            if ($subclass) {
                $currentGroupingId = $this->findOrCreateHierarchyGrouping($hierarchyId, $classGroupingId, $subclass, $position++);
                
                if ($division) {
                    $currentGroupingId = $this->findOrCreateHierarchyGrouping($hierarchyId, $currentGroupingId, $division, $position++);
                }
            }

            var_dump($itemId, $currentGroupingId);
            die();
    
            $this->linkItemToGrouping($currentGroupingId, $itemId);
            
        } catch (\Exception $e) {
            $this->logger()->err('Errore durante l\'aggiunta alla gerarchia Dewey: ' . $e->getMessage());
        }
    }

    protected function findOrCreateHierarchyGrouping($hierarchyId, $parentGroupingId, $label, $position)
    {
        $hierarchyId = (int)$hierarchyId;
        $parentGroupingId = $parentGroupingId ? (int)$parentGroupingId : null;
        $position = (int)$position;
        $label = trim((string)$label);
    
        $criteria = [
            'hierarchy' => $hierarchyId,
            'label' => $label
        ];
        
        if ($parentGroupingId) {
            $criteria['parent_grouping'] = $parentGroupingId;
        }
    
        $response = $this->api()->search('hierarchy_grouping', $criteria);
        $content = $response->getContent();
        
        if (count($content) > 0) {
            $grouping = $content[0];
            return is_object($grouping) ? $grouping->id() : $grouping['id'];
        }
    
        $data = [
            'o:hierarchy' => ['o:id' => $hierarchyId],
            'o:label' => $label,
            'o:position' => $position
        ];
        
        if ($parentGroupingId) {
            $data['o:parent_grouping'] = ['o:id' => $parentGroupingId];
        }
    
        try {
            $response = $this->api()->create('hierarchy_grouping', $data);
            $grouping = $response->getContent();

            return is_object($grouping) ? $grouping->id() : $grouping['id'];
        } catch (\Exception $e) {
            throw $e;
        }
    }

    protected function linkItemToGrouping($groupingId, $itemId)
    {
        $criteria = [
            'item' => $itemId,
            'hierarchy_grouping' => $groupingId
        ];
        $response = $this->api()->search('hierarchy_grouping', $criteria);
        if (count($response->getContent()) > 0) {
            return $response->getContent()[0];
        }
        $data = [
            'o:item' => $itemId,
            'o:hierarchy_grouping' => $groupingId
        ];
        $response = $this->api()->create('hierarchy_grouping', $data);
        $link = $response->getContent();
        if (!$link) {
            $this->logger()->err('Collegamento item->grouping fallito: ' . json_encode($response));
            throw new \RuntimeException('Impossibile collegare l\'item al grouping della gerarchia');
        }
        return $link;
    }

    protected function findOrCreateHierarchyNode($hierarchyId, $parentId, $label, $position)
    {
        $response = $this->api()->search('hierarchy_nodes', [
            'hierarchy' => $hierarchyId,
            'parent_id' => $parentId,
            'label' => $label
        ]);

        if (count($response->getContent()) > 0) {
            return $response->getContent()[0];
        }

        $data = [
            'o:hierarchy' => $hierarchyId,
            'o:parent' => $parentId,
            'o:label' => $label,
            'o:position' => $position
        ];

        $response = $this->api()->create('hierarchy_nodes', $data);
        return $response->getContent();
    }

    protected function linkItemToHierarchyNode($nodeId, $itemId)
    {
        $data = [
            'o:item' => $itemId,
            'o:hierarchy_node' => $nodeId
        ];

        return $this->api()->create('hierarchy_node_items', $data);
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