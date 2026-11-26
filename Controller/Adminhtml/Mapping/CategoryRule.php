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
            if (!$store || !$id || !in_array($input['operation'] ?? null,['read','saveLayout'],true)) {
                throw new \InvalidArgumentException('Select a category and store view.');
            }
            $example = $this->examples->describe($store,$id);
            $field = $input['field'] ?? '';
            $available = array_fill_keys(array_keys($example['values']),true);
            $available['name'] = false;
            if (!is_string($field) || !isset($available[$field])) { throw new \InvalidArgumentException('Select a category field.'); }
            $scope = ['catalog_category',$store,$example['page_layout'],$example['display_mode'],$example['landing_block_id'],$id];
            $result = Connection::layout($this->directories->getPath(DirectoryList::VAR_DIR).'/nova-private',
                (string)$this->config->get('crypt/key'),$scope,$field,$input,$available,
                ['name'=>'Category name','description'=>'Description','meta_title'=>'SEO title','meta_description'=>'Meta description']);
            return $response->setData($result);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            return $response->setHttpResponseCode(422)->setData(['error'=>$error->getMessage()]);
        }
    }
}
