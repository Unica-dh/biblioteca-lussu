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
        
        // try {
        //     $result = $this->processImportFile($fileData['tmp_name']);
            
        //     if ($result['success']) {
        //         $this->messenger()->addSuccess('Importazione completata con successo! ' . 
        //             $result['imported'] . ' elementi importati.');
        //     } else {
        //         $this->messenger()->addError('Si è verificato un errore durante l\'importazione: ' . $result['message']);
        //     }
            
        // } catch (\Exception $e) {
        //     $this->logger()->err('Errore durante l\'importazione: ' . $e->getMessage(), [
        //         'trace' => $e->getTraceAsString()
        //     ]);
        //     $this->messenger()->addError('Errore durante l\'importazione: ' . $e->getMessage());
        // }

        try {
            // Copia il file caricato in una directory temporanea accessibile dal job
            $tempPath = tempnam(sys_get_temp_dir(), 'catalog_import_');
            move_uploaded_file($fileData['tmp_name'], $tempPath);
        
            // Avvia il job asincrono
            $dispatcher = $this->jobDispatcher();
            $job = $dispatcher->dispatch(\CatalogImport\Job\ImportJob::class, [
                'filePath' => $tempPath,
            ]);
        
            $this->messenger()->addSuccess(sprintf(
                'Importazione avviata come job #%d. Puoi seguirne lo stato in "Amministrazione > Job".',
                $job->getId()
            ));
        
        } catch (\Exception $e) {
            $this->logger()->err('Errore durante l\'avvio del job: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            $this->messenger()->addError('Errore durante l\'avvio del job: ' . $e->getMessage());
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
}