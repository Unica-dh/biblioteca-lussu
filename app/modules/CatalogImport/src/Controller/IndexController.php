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
        // Qui implementerai la logica di importazione personalizzata
        // Questo è solo un esempio di base
        
        $imported = 0;
        $errors = [];
        
        try {
            // Apri il file
            $handle = fopen($filePath, 'r');
            if (!$handle) {
                throw new RuntimeException('Impossibile aprire il file');
            }
            
            // Leggi l'header (prima riga con i nomi delle colonne)
            $headers = fgetcsv($handle);
            if ($headers === false) {
                throw new RuntimeException('Il file sembra essere vuoto o non valido');
            }
            
            // Leggi le righe del file
            while (($data = fgetcsv($handle)) !== false) {
                // Elabora ogni riga qui
                // $data è un array con i valori della riga corrente
                
                try {
                    // Esempio di creazione di un item
                    $itemData = [
                        'o:is_public' => true,
                        'o:item_set' => [
                            ['o:id' => 1] // ID del tuo itemset
                        ],
                        'dcterms:title' => [
                            [
                                'type' => 'literal',
                                'property_id' => 1, // ID della proprietà title
                                '@value' => $data[0], // Prima colonna come titolo
                            ],
                        ],
                        // Aggiungi qui altri campi
                    ];
                    
                    // Crea l'item
                    $response = $this->api()->create('items', $itemData);
                    
                    if ($response) {
                        $imported++;
                    }
                    
                } catch (\Exception $e) {
                    $errors[] = $e->getMessage();
                    $this->logger()->err('Errore durante l\'importazione di una riga: ' . $e->getMessage());
                }
            }
            
            fclose($handle);
            
            // Pulisci il file temporaneo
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
            
            // Pulisci il file temporaneo in caso di errore
            @unlink($filePath);
            
            return [
                'success' => false,
                'imported' => $imported,
                'errors' => [$e->getMessage()],
                'message' => $e->getMessage()
            ];
        }
    }
}
