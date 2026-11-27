<?php

namespace InSpace\Nova\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

class Mapping extends Template
{
    public function __construct(Template\Context $context, private CollectionFactory $pages, private StoreManagerInterface $stores, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function canPreviewCategories(): bool
    {
        return $this->_authorization->isAllowed('Magento_Catalog::categories');
    }

    public function getPages()
    {
        return $this->pages->create()->addFieldToSelect(['page_id','title','identifier','content_heading','is_active'])
            ->setOrder('is_active','DESC')->setOrder('page_id','ASC')->setPageSize(100);
    }

    public function readyUrl(): string
    {
        $store = $this->stores->getDefaultStoreView();
        return $store ? rtrim($store->getBaseUrl(),'/').'/novaposting/posting/ready' : '';
    }

    public function previewStores(): array
    {
        $views = [];
        $defaultId = (int)$this->stores->getDefaultStoreView()?->getId();
        foreach ($this->stores->getStores() as $store) {
            if (!$store->isActive()) { continue; }
            $views[(int)$store->getId()] = ['name'=>$store->getName(),'code'=>$store->getCode(),'base'=>rtrim($store->getBaseUrl(),'/').'/',
                'default'=>(int)$store->getId() === $defaultId];
        }
        return $views;
    }

    public function previewUrl($page): string
    {
        $ids = array_map('intval', (array)$page->getStoreId());
        if (count($ids) !== 1) {
            return '';
        }
        $store = $ids[0] === 0 ? $this->stores->getDefaultStoreView() : $this->stores->getStore($ids[0]);
        return $store ? $store->getBaseUrl() . ltrim($page->getIdentifier(), '/') : '';
    }
}
