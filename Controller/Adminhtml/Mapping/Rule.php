<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use InSpace\Nova\LayoutRules;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Controller\Result\JsonFactory;

class Rule extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Cms::save';

    public function __construct(Context $context, private PageRepositoryInterface $pages, private DirectoryList $directories, private JsonFactory $json)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $response = $this->json->create();
        $input = $this->getRequest()->getPostValue();
        $page = $this->pages->getById((int)($input['page_id'] ?? 0));
        $field = $input['field'] ?? null;
        $contentFields = \InSpace\Nova\ContentFields::discover((string)$page->getContent());
        $available = array_fill_keys(['title','content_heading','meta_title','meta_description'], true)
            + array_fill_keys(array_keys($contentFields), true);
        if (!$page->isActive() || !is_string($field) || !isset($available[$field])) {
            return $response->setHttpResponseCode(422)->setData(['error' => 'Select an active page and a supported field.']);
        }
        $stores = array_map('intval', (array)$page->getStoreId());
        sort($stores);
        try {
            return $response->setData(LayoutRules::handle($this->directories->getPath(DirectoryList::VAR_DIR) . '/nova-layouts',
                [$stores, (int)$page->getId()], $field, $input, $available) + ['contentFields'=>$contentFields]);
        } catch (\InvalidArgumentException $error) {
            return $response->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
        }
    }
}
