<?php
namespace InSpace\Nova\Controller\Posting;

use InSpace\Nova\Connection;
use InSpace\Nova\ReadyWake;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Ready implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(private Http $request,private DirectoryList $dirs,private DeploymentConfig $config,private JsonFactory $json) {}

    public function validateForCsrf(RequestInterface $request): ?bool { return true; }
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException { return null; }

    public function execute()
    {
        $status = Connection::acceptReady($this->dirs->getPath(DirectoryList::VAR_DIR).'/nova-private',
            (string)$this->config->get('crypt/key'),$this->request->getContent(),
            (string)$this->request->getHeader('X-Nova-Timestamp'),(string)$this->request->getHeader('X-Nova-Signature'));
        if ($status === 202 && !ReadyWake::runAfterResponse(BP,dirname(__DIR__,2).'/bin/inspect-deliveries.php')) {
            $status = 503;
        }
        return $this->json->create()->setHttpResponseCode($status)->setHeader('Cache-Control','private, no-store',true)
            ->setData($status === 202 ? ['accepted'=>true,'wake_accepted'=>true] : ['accepted'=>false]);
    }
}
