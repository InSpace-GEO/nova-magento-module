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
    public function __construct(Action\Context $context, private DirectoryList $dirs, private DeploymentConfig $config, private JsonFactory $json, private \Magento\User\Model\UserFactory $users)
    {
        parent::__construct($context);
    }
    public function execute()
    {
        $response = $this->json->create();
        try {
            $input = $this->getRequest()->getPostValue();
            unset($input['posting_user_id']);
            if (($input['operation'] ?? '') === 'save' && array_key_exists('posting_username',$input)) {
                if (!is_string($input['posting_username'])) { throw new \InvalidArgumentException('Enter a Magento admin username.'); }
                $username = trim($input['posting_username']);
                $actor = $username === '' ? null : $this->users->create()->loadByUsername($username);
                if ($actor && (!$actor->getId() || !$actor->getIsActive())) {
                    throw new \InvalidArgumentException('Choose an active Magento admin user.');
                }
                $input['posting_user_id'] = (string)$actor?->getId();
                $input['posting_username'] = (string)$actor?->getUserName();
            }
            $result = \InSpace\Nova\Connection::handle($this->dirs->getPath(DirectoryList::VAR_DIR).'/nova-private',
                (string)$this->config->get('crypt/key'), $input);
            if ($result['resume_discovery'] && !\InSpace\Nova\ReadyWake::runAfterResponse(BP,dirname(__DIR__,3).'/bin/inspect-deliveries.php')) {
                throw new \RuntimeException('Delivery check pending. Check the PHP CLI executable, worker script and web PHP process functions.');
            }
            return $response->setData($result);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $response->setHttpResponseCode(422)->setData(['error'=>$e->getMessage()]);
        }
    }
}
