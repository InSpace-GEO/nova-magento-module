<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Examples extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Cms::page';

    public function __construct(Context $context, private CollectionFactory $pages, private JsonFactory $json)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->json->create();
        $query = $this->getRequest()->getParam('query');
        if (!is_string($query) || trim($query) === '' || mb_strlen($query) > 200) {
            return $result->setHttpResponseCode(422)->setData(['error'=>'Enter a page title or identifier (up to 200 characters).']);
        }
        $match = ['like'=>'%'.addcslashes(trim($query),"\\%_").'%'];
        $pages = $this->pages->create()->addFieldToSelect(['page_id','title','identifier','content_heading','is_active'])
            ->addFieldToFilter(['title','identifier'],[$match,$match])
            ->setOrder('is_active','DESC')->setOrder('title','ASC')->setOrder('page_id','ASC')->setPageSize(51);
        $items = [];
        foreach ($pages as $page) {
            if (count($items) === 50) { return $result->setData(['pages'=>$items,'more'=>true]); }
            $items[] = ['id'=>(int)$page->getId(),'title'=>$page->getTitle(),'identifier'=>$page->getIdentifier(),
                'privatePreview'=>$page->isActive() ? null : $this->getUrl('nova/mapping/preview',['page_id'=>$page->getId()]),
                'heading'=>(string)$page->getContentHeading(),'stores'=>array_map('intval',(array)$page->getStoreId())];
        }
        return $result->setData(['pages'=>$items,'more'=>false]);
    }
}
