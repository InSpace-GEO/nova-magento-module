<?php
use InSpace\Nova\Block\Adminhtml\Mapping;
use InSpace\Nova\Controller\Adminhtml\Mapping\Examples;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\App\Response\Http;
use Magento\Store\Model\StoreManagerInterface;

require '/app/app/bootstrap.php';
$services = Bootstrap::create(BP,$_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$store = $services->get(StoreManagerInterface::class)->getDefaultStoreView();
if (rtrim($store->getBaseUrl('web',false),'/') !== 'http://127.0.0.1:18753') { throw new RuntimeException('Requires the local Magento fixture.'); }
$connection = $services->get(ResourceConnection::class)->getConnection();
$connection->beginTransaction();
try {
    $prefix = 'nova-search-'.bin2hex(random_bytes(6));
    $factory = $services->get(PageFactory::class);
    $repository = $services->get(PageRepositoryInterface::class);
    for ($i=1;$i<=102;$i++) {
        $identifier = $prefix.'-'.$i;
        $page = $factory->create()->setIdentifier($identifier)->setTitle($identifier)->setStores([$store->getId()])->setIsActive($i !== 102);
        $repository->save($page);
    }
    $initial = $services->create(Mapping::class)->getPages();
    if (count($initial) !== 100 || $initial->getItemByColumnValue('identifier',$prefix.'-101')) {
        throw new RuntimeException('Unexpected initial page selection.');
    }
    $controller = $services->create(Examples::class);
    $search = static function ($query) use ($controller,$services) {
        $controller->getRequest()->setParam('query',$query);
        $response = $services->create(Http::class);
        $controller->execute()->renderResult($response);
        return json_decode($response->getBody(),true,flags:JSON_THROW_ON_ERROR);
    };
    $many = $search($prefix);
    $one = $search($prefix.'-101');
    if (!$many['more'] || count($many['pages']) !== 50 || $one['more'] || array_column($one['pages'],'identifier') !== [$prefix.'-101']
        || $search($prefix.'-102')['pages'] !== []) { throw new RuntimeException('Search lost a page or included a disabled page.'); }
    echo "Retrieved page 101, capped broad matches and excluded the disabled page.\n";
} finally {
    $connection->rollBack();
}
