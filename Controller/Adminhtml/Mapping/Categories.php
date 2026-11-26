<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use InSpace\Nova\CategoryExamples;
use InvalidArgumentException;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Categories extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Catalog::categories';

    public function __construct(Action\Context $context, private CategoryExamples $examples, private JsonFactory $json)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->json->create();
        $request = $this->getRequest();
        try {
            $store = filter_var($request->getParam('store_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$store) { throw new InvalidArgumentException('Choose a storefront store view.'); }
            $id = $request->getParam('category_id');
            if ($id !== null) {
                $id = filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$id) { throw new InvalidArgumentException('Choose a category.'); }
                $example = $this->examples->describe($store,$id);
                $fields = \InSpace\Nova\ContentFields::discover($example['values']['description']);
                return $result->setData($example + ['contentFields'=>$fields,'labels'=>\InSpace\Nova\ContentFields::templateLabels($fields)]);
            }
            $query = $request->getParam('query','');
            if (!is_string($query)) { throw new InvalidArgumentException('Enter a category name or URL key.'); }
            return $result->setData($this->examples->search($store,$query));
        } catch (InvalidArgumentException $e) {
            return $result->setHttpResponseCode(422)->setData(['error'=>$e->getMessage()]);
        }
    }
}
