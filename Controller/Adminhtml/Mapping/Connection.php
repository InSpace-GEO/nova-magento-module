<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Controller\Result\JsonFactory;

class Connection extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Config::config';
    public function __construct(Action\Context $context, private DirectoryList $dirs, private DeploymentConfig $config, private JsonFactory $json)
    {
        parent::__construct($context);
    }
    public function execute()
    {
        $response = $this->json->create();
        try {
            return $response->setData(\InSpace\Nova\Connection::handle($this->dirs->getPath(DirectoryList::VAR_DIR).'/nova-private',
                (string)$this->config->get('crypt/key'), $this->getRequest()->getPostValue()));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $response->setHttpResponseCode(422)->setData(['error'=>$e->getMessage()]);
        }
    }
}
