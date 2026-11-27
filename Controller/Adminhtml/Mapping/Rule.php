<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Controller\Result\JsonFactory;

class Rule extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Cms::save';

    public function __construct(Context $context, private PageRepositoryInterface $pages, private DirectoryList $directories, private JsonFactory $json, private \Magento\Framework\App\DeploymentConfig $config, private \InSpace\Nova\DraftWriter $writer)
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
        $labels = \InSpace\Nova\ContentFields::templateLabels($contentFields);
        $available = array_fill_keys(['title','content_heading','meta_title','meta_description'], true)
            + array_fill_keys(array_keys($contentFields), true);
        if (($input['operation'] ?? '') === 'read' && is_string($field) && !isset($available[$field])) {
            $field = array_key_first($available);
        }
        if (!$page->isActive() || !is_string($field) || !isset($available[$field])) {
            return $response->setHttpResponseCode(422)->setData(['error' => 'Select an active page and a supported field.']);
        }
        try {
            $stores = $this->writer->pageStores($page,$input['layout_store_id'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return $response->setHttpResponseCode(422)->setData(['error'=>$error->getMessage()]);
        }
        $directory = $this->directories->getPath(DirectoryList::VAR_DIR).'/nova-private';
        $key = (string)$this->config->get('crypt/key');
        $scope = [$stores, (int)$page->getId()];
        $pageLayout = \InSpace\Nova\DraftWriter::layoutIdentity($page);
        $lookupLayout = function (int $id) use ($page,$pageLayout): ?string {
            if ($id === (int)$page->getId()) { return $pageLayout; }
            try { return \InSpace\Nova\DraftWriter::layoutIdentity($this->pages->getById($id)); }
            catch (\Magento\Framework\Exception\NoSuchEntityException) { return null; }
        };
        try {
            $selectedStore = ($input['layout_store_id'] ?? '') === '' ? null : $stores[0];
            $route = $this->writer->pageRoute($page,$selectedStore);
            if (($input['operation'] ?? '') === 'sync') {
                if (!$this->_authorization->isAllowed('Magento_Config::config')) { return $response->setHttpResponseCode(403)->setData(['error'=>'Configuration access is required.']); }
                $projection = \InSpace\Nova\Connection::layout($directory,$key,$scope,$field,
                    ['operation'=>'project','name'=>$page->getTitle()]+$input,$available,$labels,$pageLayout,$lookupLayout);
                if ((string)$projection['revision'] !== ($input['revision'] ?? null)) { throw new \RuntimeException('Reload the newer saved layout.'); }
                $projection['example'] = \InSpace\Nova\DraftWriter::captureExample($page);
                if (isset($input['syncPrefix'])) {
                    if (!$route || $input['syncPrefix'] !== $route['path_prefix']) { throw new \RuntimeException('The CMS page path changed. Reload the layout before synchronizing.'); }
                    $projection['route'] = $route;
                }
                return $response->setData(\InSpace\Nova\Connection::syncLayout($directory,$key,$scope,$projection));
            }
            foreach ($labels as $handle=>$label) { $contentFields[$handle]['templateLabel'] = $label; }
            return $response->setData(\InSpace\Nova\Connection::layout($directory,$key,$scope,$field,$input,$available,$labels,$pageLayout,$lookupLayout) + ['contentFields'=>$contentFields,'pagePrefix'=>$route['path_prefix'] ?? null]);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            return $response->setHttpResponseCode(422)->setData(['error' => $error->getMessage()]);
        }
    }
}
