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
        $itemSets = []; // Cache per gli item set
        
        try {
            $handle = fopen($filePath, 'r');
            if (!$handle) {
                throw new RuntimeException('Impossibile aprire il file');
            }
            
            // Leggi l'header
            $headers = fgetcsv($handle);
            if ($headers === false) {
                throw new RuntimeException('Il file sembra essere vuoto o non valido');
            }
            
            while (($data = fgetcsv($handle)) !== false) {
                try {
                    // Salta righe vuote
                    if (empty(array_filter($data))) {
                        continue;
                    }
                    
                    // Gestisci gli snodi (classi Dewey)
                    if (strtolower(trim($data[0])) === 'snodo') {
                        // Aggiorna la gerarchia corrente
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
                        
                        // Crea solo l'item set per la classe Dewey
                        $this->getOrCreateItemSet(
                            $currentHierarchy['dewey']['class'],
                            $currentHierarchy['dewey']['name'],
                            $itemSets,
                            $currentHierarchy['dewey']['subclass'] ?? null
                        );
                        continue;
                    }
    
                    // Processa le righe normali (libri/sottoclassi)
                    $itemData = $this->processItemRow($data, $currentHierarchy, $itemSets);
    
                    // Aggiungi la gerarchia Dewey
                    // Per le righe normali, prendiamo sempre i valori dall'ultimo snodo incontrato
                    // e li combiniamo con i valori specifici della riga se presenti
                    $deweyClass = $this->parentClass['id'];
                    $deweySubclass = !empty($data[4]) ? $data[4] : ($currentHierarchy['dewey']['subclass'] ?? null);
                    $deweyDivision = !empty($data[5]) ? $data[5] : ($currentHierarchy['dewey']['division'] ?? null);
                    $deweyName = $currentHierarchy['dewey']['name'] ?? '';
                    
                    if ($itemData) {
                        $response = $this->api()->create('items', $itemData);
                        $item = $response->getContent();
                        $imported++;
                        
                        if ($deweyClass) {
                            // Log dettagliato dei valori correnti
                            $this->logger()->info('=== DEBUG GERARCHIA DEWEY ===');
                            $this->logger()->info(sprintf('Riga corrente: %s', json_encode($data)));
                            $this->logger()->info(sprintf('Current Hierarchy: %s', json_encode($currentHierarchy)));
                            $this->logger()->info(sprintf('Valori utilizzati - Classe: %s, Nome: %s, Sottoclasse: %s, Divisione: %s', 
                                $deweyClass, $deweyName, $deweySubclass ?? 'null', $deweyDivision ?? 'null'));
                            
                            // Per la gerarchia, usiamo lo stesso formato dei titoli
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
    
    /**
     * Process a single item row and return item data
     */
    protected function processItemRow(array $row, array $hierarchy, array &$itemSets)
    {
        // Mappatura dei campi CSV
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
    
        // Prepara i dati base dell'item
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

        // Aggiungi la classificazione Dewey
        if ($deweyClass) {
            // Crea una stringa di classificazione completa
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

            // Aggiungi i campi Dewey separati per la ricerca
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

        // Aggiungi l'immagine se presente
        if ($linkImmagine) {
            $itemData['dcterms:identifier'][] = [
                'type' => 'uri',
                'property_id' => $this->getPropertyId('dcterms:identifier'),
                '@id' => $linkImmagine,
                'o:label' => 'Immagine'
            ];
        }

        // Crea o recupera l'item set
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
        // Cerca la gerarchia esistente o crea una nuova
        $response = $this->api()->search('hierarchies', [
            'label' => 'Dewey Classification'
        ]);

        if (count($response->getContent()) > 0) {
            $hierarchy = $response->getContent()[0];
        } else {
            $hierarchyData = [
                'o:label' => 'Dewey Classification',
                'o:site_id' => $this->currentSite()->id()
            ];
            $response = $this->api()->create('hierarchies', $hierarchyData);
            $hierarchy = $response->getContent();
        }

        $hierarchyId = $hierarchy->id();
        $position = 0;

        // Trova o crea il nodo della classe
        $classNode = $this->findOrCreateHierarchyNode($hierarchyId, null, $class, $position++);

        if ($subclass) {
            $subclassNode = $this->findOrCreateHierarchyNode($hierarchyId, $classNode['id'], $subclass, $position++);

            if ($division) {
                $divisionNode = $this->findOrCreateHierarchyNode($hierarchyId, $subclassNode['id'], $division, $position++);
                $this->linkItemToHierarchyNode($divisionNode['id'], $itemId);
            } else {
                $this->linkItemToHierarchyNode($subclassNode['id'], $itemId);
            }
        } else {
            $this->linkItemToHierarchyNode($classNode['id'], $itemId);
        }
    }

    protected function findOrCreateHierarchyNode($hierarchyId, $parentId, $label, $position)
    {
        // Cerca il nodo esistente
        $response = $this->api()->search('hierarchy_nodes', [
            'hierarchy' => $hierarchyId,
            'parent_id' => $parentId,
            'label' => $label
        ]);

        if (count($response->getContent()) > 0) {
            return $response->getContent()[0];
        }

        // Crea un nuovo nodo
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
        // Crea una chiave univoca che includa anche la sottoclasse se presente
        $key = $deweyClass . ($deweySubclass ? '_' . $deweySubclass : '') . '_' . $deweyName;
        
        if (!isset($itemSets[$key])) {
            // Formatta il titolo in base al formato richiesto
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
                // Crea un nuovo item set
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
