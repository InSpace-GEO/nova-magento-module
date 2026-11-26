<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use InSpace\Nova\CategoryExamples;
use InSpace\Nova\Connection;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Controller\Result\JsonFactory;

class CategoryRule extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Catalog::categories';

    public function __construct(
        Action\Context $context,
        private CategoryExamples $examples,
        private DirectoryList $directories,
        private DeploymentConfig $config,
        private JsonFactory $json
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $response = $this->json->create();
        $input = $this->getRequest()->getPostValue();
        try {
            $store = filter_var($input['store_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $id = filter_var($input['category_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$store || !$id || !in_array($input['operation'] ?? null,['read','saveLayout','sync'],true)) {
                throw new \InvalidArgumentException('Select a category and store view.');
            }
            $example = $this->examples->describe($store,$id);
            $field = $input['field'] ?? '';
            $available = array_fill_keys(array_keys($example['values']),true);
            $nodes = \InSpace\Nova\ContentFields::discover($example['values']['description']);
            $available += array_fill_keys(array_keys($nodes),true);
            $available['name'] = false;
            if (!is_string($field) || !isset($available[$field])) { throw new \InvalidArgumentException('Select a category field.'); }
            $scope = ['catalog_category',$store,$example['page_layout'],$example['display_mode'],$example['landing_block_id'],$id];
            $directory = $this->directories->getPath(DirectoryList::VAR_DIR).'/nova-private';
            $key = (string)$this->config->get('crypt/key');
            $labels = ['name'=>'Category name','description'=>'Description','meta_title'=>'SEO title','meta_description'=>'Meta description'] + \InSpace\Nova\ContentFields::templateLabels($nodes);
            if ($input['operation'] === 'sync') {
                if (!$this->_authorization->isAllowed('Magento_Config::config')) {
                    return $response->setHttpResponseCode(403)->setData(['error'=>'Configuration access is required.']);
                }
                $projection = Connection::layout($directory,$key,$scope,$field,
                    ['operation'=>'project','name'=>$example['values']['name']]+$input,$available,$labels);
                if ((string)$projection['revision'] !== ($input['revision'] ?? null)) { throw new \RuntimeException('Reload the newer saved layout.'); }
                $projection['example'] = $example;
                return $response->setData(Connection::syncLayout($directory,$key,$scope,$projection));
            }
            $result = Connection::layout($directory,$key,$scope,$field,$input,$available,$labels);
            return $response->setData($result);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            return $response->setHttpResponseCode(422)->setData(['error'=>$error->getMessage()]);
        }
    }
}
