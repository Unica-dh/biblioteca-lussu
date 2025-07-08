<?php
namespace CatalogImport\Controller;

use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Laminas\View\Model\JsonModel;
use Omeka\Mvc\Exception;
use Omeka\Mvc\Exception\RuntimeException;

class IndexController extends AbstractActionController
{
    public function indexAction()
    {
        $view = new ViewModel();
        
        // Get the CSV Import service
        $csvImport = $this->csvImport();
        
        // Create a form for the import
        $form = $this->getForm(\CSVImport\Form\ImportForm::class);
        $form->setAttribute('action', $this->url()->fromRoute('admin/catalog-import', ['action' => 'import']));
        
        $view->setVariable('form', $form);
        return $view;
    }
    
    public function importAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        $post = array_merge_recursive(
            $this->getRequest()->getPost()->toArray(),
            $this->getRequest()->getFiles()->toArray()
        );
        
        $form = $this->getForm(\CSVImport\Form\ImportForm::class);
        $form->setData($post);
        
        if (!$form->isValid()) {
            $this->messenger()->addError('Invalid form data');
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        $fileData = $form->getData()['csv_import']['file'];
        
        if (!isset($fileData['tmp_name'])) {
            $this->messenger()->addError('No file was uploaded');
            return $this->redirect()->toRoute('admin/catalog-import');
        }
        
        // Create a new import
        $import = $this->api()->create('csvimport_imports', [
            'o:job' => null,
            'comment' => 'Catalog import ' . date('Y-m-d H:i:s'),
            'resource_type' => 'items',
            'has_err' => false,
            'stats' => [],
            'mapping' => [],
            'file' => [
                'filename' => $fileData['name'],
                'type' => $fileData['type'],
                'size' => $fileData['size'],
                'tmp_name' => $fileData['tmp_name'],
            ],
            'params' => [
                'import_type' => 'catalog',
            ],
        ]);
        
        // Redirect to the import status page
        $this->messenger()->addSuccess('Import started');
        return $this->redirect()->toRoute('admin/csv-import/id', ['action' => 'show', 'id' => $import->id()]);
    }
    
    /**
     * Get the CSV Import service
     *
     * @return \CSVImport\Service\CSVImport
     * @throws RuntimeException
     */
    protected function csvImport()
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        if (!$services->has('CSVImport\Service\CSVImport')) {
            throw new RuntimeException('CSV Import service not found');
        }
        return $services->get('CSVImport\Service\CSVImport');
    }
}
